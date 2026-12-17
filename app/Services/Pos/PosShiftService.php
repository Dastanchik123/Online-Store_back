<?php

namespace App\Services\Pos;

use App\Exceptions\PosShiftException;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PosCashOperation;
use App\Models\PosShift;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Кассовые смены. Смена принадлежит денежному ящику (кассе), а не кассиру:
 * на кассе со входом бейджем кассиры меняются, а смена и деньги остаются.
 *
 * Касса сообщает свою смену заголовком X-Pos-Shift. По нему продажи и
 * наличные операции (оплата долга, возврат) привязываются к смене — так
 * X/Z-отчёт видит всё, что прошло через ящик.
 */
class PosShiftService
{
    public const HEADER = 'X-Pos-Shift';

    /** @return array{key: string, terminal_id: ?int} */
    public function registerFor(User $user, Request $request): array
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken && preg_match('/^pos-badge:(\d+)$/', (string) $token->name, $m)) {
            return ['key' => 'terminal:' . $m[1], 'terminal_id' => (int) $m[1]];
        }

        return ['key' => 'user:' . $user->id, 'terminal_id' => null];
    }

    public function current(User $user, Request $request): ?PosShift
    {
        return PosShift::open()->where('register_key', $this->registerFor($user, $request)['key'])->first();
    }

    /** Сколько оставили в ящике на прошлой смене — подсказка при открытии. */
    public function suggestedOpeningCash(User $user, Request $request): ?float
    {
        $last = PosShift::where('register_key', $this->registerFor($user, $request)['key'])
            ->whereNotNull('closed_at')
            ->latest('closed_at')
            ->first();

        if (! $last || $last->counted_cash === null) {
            return null;
        }

        return $last->counted_cash;
    }

    /**
     * Смена из заголовка X-Pos-Shift, если она открыта и принадлежит ящику
     * этого входа. Нет заголовка — null.
     *
     * @throws PosShiftException заголовок есть, но смена закрыта или чужая
     */
    public function fromRequest(Request $request): ?PosShift
    {
        $id = $request->header(self::HEADER);
        if ($id === null || $id === '') {
            return null;
        }

        $user  = $request->user();
        $shift = ctype_digit((string) $id) ? PosShift::find((int) $id) : null;
        if (! $user || ! $shift || ! $shift->isOpen() || $shift->register_key !== $this->registerFor($user, $request)['key']) {
            throw new PosShiftException('Смена уже закрыта. Откройте новую смену и повторите.', 409, 'shift_closed');
        }

        return $shift;
    }

    /** То же без ошибки — для привязки наличных операций учёта к смене. */
    public function fromCurrentRequestQuietly(): ?PosShift
    {
        if (! app()->bound('request')) {
            return null;
        }

        try {
            return $this->fromRequest(request());
        } catch (PosShiftException) {
            return null;
        }
    }

    /**
     * Открыть смену. Если на этом ящике смена уже открыта — вернуть её
     * (повторный запрос после обрыва связи не создаёт вторую).
     *
     * @return array{shift: PosShift, existing: bool}
     */
    public function open(User $user, Request $request, float $openingCash, string $register): array
    {
        if ($openingCash < 0) {
            throw new PosShiftException('Сумма не может быть отрицательной.');
        }

        $reg = $this->registerFor($user, $request);
        if ($existing = PosShift::open()->where('register_key', $reg['key'])->first()) {
            return ['shift' => $existing, 'existing' => true];
        }

        try {
            $shift = PosShift::create([
                'register_key'      => $reg['key'],
                'open_register_key' => $reg['key'],
                'register'          => $register,
                'terminal_id'       => $reg['terminal_id'],
                'opened_by'         => $user->id,
                'opened_at'         => now(),
                'opening_cash'      => round($openingCash, 2),
            ]);
        } catch (QueryException $e) {
            // Две вкладки открыли смену одновременно — побеждает первая
            if ($existing = PosShift::open()->where('register_key', $reg['key'])->first()) {
                return ['shift' => $existing, 'existing' => true];
            }
            throw $e;
        }

        return ['shift' => $shift, 'existing' => false];
    }

    public function addCashOperation(PosShift $shift, User $user, string $type, float $amount, ?string $comment): PosCashOperation
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new PosShiftException('Сумма должна быть больше 0.');
        }

        return DB::transaction(function () use ($shift, $user, $type, $amount, $comment) {
            $shift = PosShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $shift->isOpen()) {
                throw new PosShiftException('Смена уже закрыта.', 409, 'shift_closed');
            }

            if ($type === PosCashOperation::WITHDRAWAL) {
                $inDrawer = $this->report($shift)['cash']['expected'];
                if (round($amount * 100) > round($inDrawer * 100)) {
                    throw new PosShiftException('В ящике столько нет: по учёту ' . self::money($inDrawer) . ' сом.');
                }
            }

            return PosCashOperation::create([
                'pos_shift_id' => $shift->id,
                'user_id'      => $user->id,
                'type'         => $type,
                'amount'       => $amount,
                'comment'      => $comment !== null && trim($comment) !== '' ? trim($comment) : null,
            ]);
        });
    }

    /**
     * Закрыть смену: пересчитанная кассиром сумма против учётной, Z-отчёт
     * сохраняется в смене и дальше не меняется.
     */
    public function close(PosShift $shift, User $user, float $countedCash, ?string $adminReason = null): PosShift
    {
        if ($countedCash < 0) {
            throw new PosShiftException('Сумма не может быть отрицательной.');
        }

        return DB::transaction(function () use ($shift, $user, $countedCash, $adminReason) {
            $shift = PosShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();
            if (! $shift->isOpen()) {
                throw new PosShiftException('Смена уже закрыта.', 409, 'shift_closed');
            }

            $pending = Order::where('pos_shift_id', $shift->id)->where('status', 'pending')->count();
            if ($pending > 0) {
                throw new PosShiftException("Есть неоплаченные QR-чеки ({$pending}). Дождитесь оплаты или отмените их, потом закройте смену.", 409);
            }

            $counted  = round($countedCash, 2);
            $closedAt = now();
            $report   = $this->report($shift, $closedAt);
            $expected = $report['cash']['expected'];
            $report['cash']['counted']    = $counted;
            $report['cash']['difference'] = round($counted - $expected, 2);
            $report['closed_at']          = $closedAt->toIso8601String();
            $report['closed_by']          = $user->name;
            if ($adminReason !== null) {
                // Закрыта администратором с админки, а не кассиром на кассе
                $report['admin_close'] = ['by' => $user->name, 'reason' => $adminReason];
            }

            $shift->update([
                'closed_at'         => $closedAt,
                'closed_by'         => $user->id,
                'open_register_key' => null,
                'expected_cash'     => $expected,
                'counted_cash'      => $counted,
                'cash_difference'   => round($counted - $expected, 2),
                'z_report'          => $report,
            ]);

            return $shift->fresh(['openedBy:id,name', 'closedBy:id,name', 'terminal:id,name']);
        });
    }

    /**
     * Отчёт по смене на текущий момент (X). У закрытой смены — сохранённый Z.
     */
    public function report(PosShift $shift, $asOf = null): array
    {
        if (! $shift->isOpen() && $shift->z_report) {
            return $shift->z_report;
        }

        $orders = Order::where('pos_shift_id', $shift->id);
        $sold   = (clone $orders)->whereNotIn('status', ['pending', 'cancelled']);

        $sales = (clone $sold)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total), 0) as total, COALESCE(SUM(discount), 0) as discount')
            ->first();
        $debt = (clone $sold)->where('is_debt', true)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total - cash_received - transfer_received), 0) as amount')
            ->first();

        $ft = fn () => FinancialTransaction::where('pos_shift_id', $shift->id);
        $sum = fn ($q) => round((float) $q->sum('amount'), 2);

        $cashSales    = $sum($ft()->where('type', 'income')->where('payment_method', 'cash')->where('category', PosSaleService::CATEGORY_CASH));
        $qrSales      = $sum($ft()->where('type', 'income')->where('category', PosSaleService::CATEGORY_QR));
        $debtCash     = $sum($ft()->where('type', 'income')->where('payment_method', 'cash')->where('category', 'debt_payment'));
        $otherIncome  = $sum($ft()->where('type', 'income')->where('payment_method', 'cash')->whereNotIn('category', [PosSaleService::CATEGORY_CASH, 'debt_payment']));
        $refunds      = $sum($ft()->where('type', 'expense')->where('payment_method', 'cash')->where('category', 'refund'));
        $otherExpense = $sum($ft()->where('type', 'expense')->where('payment_method', 'cash')->where('category', '!=', 'refund'));

        $ops = PosCashOperation::where('pos_shift_id', $shift->id)->with('user:id,name')->orderBy('created_at')->orderBy('id')->get();
        $deposits    = round((float) $ops->where('type', PosCashOperation::DEPOSIT)->sum('amount'), 2);
        $withdrawals = round((float) $ops->where('type', PosCashOperation::WITHDRAWAL)->sum('amount'), 2);

        $expected = round(
            $shift->opening_cash + $cashSales + $debtCash + $otherIncome - $refunds - $otherExpense + $deposits - $withdrawals,
            2
        );

        $byCashier = (clone $sold)
            ->selectRaw('staff_id, COUNT(*) as cnt, COALESCE(SUM(total), 0) as total')
            ->groupBy('staff_id')
            ->get();
        $names = User::withTrashed()->whereIn('id', $byCashier->pluck('staff_id')->filter())->pluck('name', 'id');

        $shift->loadMissing(['openedBy:id,name', 'terminal:id,name']);

        return [
            'shift_id'    => $shift->id,
            'register'    => $shift->register,
            'terminal'    => $shift->terminal?->name,
            'opened_at'   => $shift->opened_at->toIso8601String(),
            'opened_by'   => $shift->openedBy?->name,
            'as_of'       => ($asOf ?? now())->toIso8601String(),
            'sales' => [
                'count'      => (int) $sales->cnt,
                'total'      => round((float) $sales->total, 2),
                'discount'   => round((float) $sales->discount, 2),
                'cash'       => $cashSales,
                'qr'         => $qrSales,
                'received'   => round($cashSales + $qrSales, 2),
                'debt_count' => (int) $debt->cnt,
                'debt'       => round((float) $debt->amount, 2),
                'cancelled'  => (clone $orders)->where('status', 'cancelled')->count(),
                'pending_qr' => (clone $orders)->where('status', 'pending')->count(),
            ],
            'cash' => [
                'opening'       => round($shift->opening_cash, 2),
                'sales'         => $cashSales,
                'debt_payments' => $debtCash,
                'other_income'  => $otherIncome,
                'refunds'       => $refunds,
                'other_expense' => $otherExpense,
                'deposits'      => $deposits,
                'withdrawals'   => $withdrawals,
                'expected'      => $expected,
            ],
            'cashiers' => $byCashier->map(fn ($row) => [
                'user_id' => $row->staff_id,
                'name'    => $names[$row->staff_id] ?? 'Неизвестно',
                'count'   => (int) $row->cnt,
                'total'   => round((float) $row->total, 2),
            ])->values()->all(),
            'operations' => $ops->map(fn (PosCashOperation $op) => [
                'id'         => $op->id,
                'type'       => $op->type,
                'amount'     => $op->amount,
                'comment'    => $op->comment,
                'user'       => $op->user?->name,
                'created_at' => $op->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    public static function money(float $value): string
    {
        return number_format($value, 2, '.', ' ');
    }
}
