<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosShiftException;
use App\Http\Controllers\Controller;
use App\Models\PosCashOperation;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Services\Pos\PosShiftService;
use Illuminate\Http\Request;

class PosShiftController extends Controller
{
    public function __construct(private PosShiftService $shifts)
    {
    }

    // ================= Касса =================

    /** Открытая смена этого ящика (или null) и подсказка суммы для открытия. */
    public function current(Request $request)
    {
        $user  = $request->user();
        $shift = $this->shifts->current($user, $request);

        return response()->json([
            'shift'                 => $shift ? $this->present($shift) : null,
            'suggested_opening_cash' => $shift ? null : $this->shifts->suggestedOpeningCash($user, $request),
        ]);
    }

    public function open(Request $request)
    {
        $validated = $request->validate([
            'opening_cash' => 'required|numeric|min:0|max:99999999',
            'register'     => 'nullable|in:wpf,web',
        ]);

        $result = $this->shifts->open($request->user(), $request, (float) $validated['opening_cash'], $validated['register'] ?? 'wpf');

        return response()->json(['shift' => $this->present($result['shift']), 'existing' => $result['existing']], $result['existing'] ? 200 : 201);
    }

    public function cashOperation(Request $request)
    {
        $validated = $request->validate([
            'type'    => 'required|in:deposit,withdrawal',
            'amount'  => 'required|numeric|min:0.01|max:99999999',
            'comment' => 'nullable|string|max:255',
        ]);

        $shift = $this->requireCurrent($request);
        $op    = $this->shifts->addCashOperation($shift, $request->user(), $validated['type'], (float) $validated['amount'], $validated['comment'] ?? null);

        return response()->json(['operation' => $op, 'shift' => $this->present($shift->fresh())], 201);
    }

    /** X-отчёт: состояние открытой смены без её закрытия. */
    public function xReport(Request $request)
    {
        return response()->json($this->shifts->report($this->requireCurrent($request)));
    }

    /** Z-отчёт: закрытие смены с пересчитанной суммой. */
    public function close(Request $request)
    {
        $validated = $request->validate([
            'counted_cash' => 'required|numeric|min:0|max:99999999',
        ]);

        $shift = $this->shifts->close($this->requireCurrent($request), $request->user(), (float) $validated['counted_cash']);

        return response()->json(['shift' => $this->present($shift), 'report' => $shift->z_report]);
    }

    /**
     * Отчёт для печати на ленте: X — по открытой смене, Z — по закрытой.
     * Кассир печатает только смены своего ящика, администратор — любые.
     */
    public function reportHtml(Request $request, PosShift $shift)
    {
        $user = $request->user();
        if (! $user->hasPermission('shifts.view') && $shift->register_key !== $this->shifts->registerFor($user, $request)['key']) {
            abort(403);
        }

        $report = $this->shifts->report($shift);

        return view('pdf.shift_report', [
            'report'   => $report,
            'isZ'      => ! $shift->isOpen(),
            'shopName' => \App\Models\Setting::where('key', 'receipt_header')->value('value')
                ?? \App\Models\Setting::where('key', 'site_name')->value('value')
                ?? 'Магазин',
        ]);
    }

    // ================= Администратор =================

    public function index(Request $request)
    {
        $request->validate([
            'date_from'   => 'nullable|date',
            'date_to'     => 'nullable|date',
            'user_id'     => 'nullable|integer',
            'terminal_id' => 'nullable|integer',
            'status'      => 'nullable|in:open,closed',
            'difference'  => 'nullable|in:any,shortage,surplus,none',
        ]);

        $query = PosShift::query()
            ->with(['openedBy:id,name', 'closedBy:id,name', 'terminal:id,name'])
            ->when($request->date_from, fn ($q, $d) => $q->whereDate('opened_at', '>=', $d))
            ->when($request->date_to, fn ($q, $d) => $q->whereDate('opened_at', '<=', $d))
            ->when($request->user_id, fn ($q, $id) => $q->where(fn ($w) => $w->where('opened_by', $id)->orWhere('closed_by', $id)))
            ->when($request->terminal_id, fn ($q, $id) => $q->where('terminal_id', $id))
            ->when($request->status === 'open', fn ($q) => $q->whereNull('closed_at'))
            ->when($request->status === 'closed', fn ($q) => $q->whereNotNull('closed_at'))
            ->when($request->difference === 'any', fn ($q) => $q->where('cash_difference', '!=', 0))
            ->when($request->difference === 'shortage', fn ($q) => $q->where('cash_difference', '<', 0))
            ->when($request->difference === 'surplus', fn ($q) => $q->where('cash_difference', '>', 0))
            ->when($request->difference === 'none', fn ($q) => $q->where('cash_difference', 0));

        $totals = (clone $query)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(CASE WHEN cash_difference < 0 THEN cash_difference ELSE 0 END), 0) as shortage, COALESCE(SUM(CASE WHEN cash_difference > 0 THEN cash_difference ELSE 0 END), 0) as surplus')
            ->first();

        $shifts = $query->orderByDesc('opened_at')->orderByDesc('id')
            ->paginate(min(max((int) $request->get('per_page', 30), 1), 100));

        // Итоги продаж для строк страницы: у закрытых — из Z, у открытых — на сейчас
        $shifts->getCollection()->transform(function (PosShift $shift) {
            $report = $this->shifts->report($shift);
            return array_merge($this->present($shift), [
                'sales_count' => $report['sales']['count'],
                'sales_total' => $report['sales']['total'],
                'cash'        => $report['sales']['cash'],
                'qr'          => $report['sales']['qr'],
                'deposits'    => $report['cash']['deposits'],
                'withdrawals' => $report['cash']['withdrawals'],
                'expected_now' => $report['cash']['expected'],
            ]);
        });

        return response()->json([
            'shifts' => $shifts,
            'totals' => [
                'count'    => (int) $totals->cnt,
                'shortage' => round((float) $totals->shortage, 2),
                'surplus'  => round((float) $totals->surplus, 2),
            ],
            'filters' => $this->filterOptions(),
        ]);
    }

    public function show(PosShift $shift)
    {
        $shift->load(['openedBy:id,name', 'closedBy:id,name', 'terminal:id,name']);

        return response()->json([
            'shift'  => $this->present($shift),
            'report' => $this->shifts->report($shift),
        ]);
    }

    /** Все внесения и изъятия с фильтрами. */
    public function cashOperations(Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
            'user_id'   => 'nullable|integer',
            'type'      => 'nullable|in:deposit,withdrawal',
            'shift_id'  => 'nullable|integer',
        ]);

        $query = PosCashOperation::query()
            ->with(['user:id,name', 'shift:id,terminal_id,register', 'shift.terminal:id,name'])
            ->when($request->date_from, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->date_to, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->when($request->user_id, fn ($q, $id) => $q->where('user_id', $id))
            ->when($request->type, fn ($q, $t) => $q->where('type', $t))
            ->when($request->shift_id, fn ($q, $id) => $q->where('pos_shift_id', $id));

        $sums = (clone $query)->selectRaw('type, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')->groupBy('type')->get()->keyBy('type');

        return response()->json([
            'operations' => $query->orderByDesc('created_at')->orderByDesc('id')
                ->paginate(min(max((int) $request->get('per_page', 50), 1), 200)),
            'totals' => [
                'deposit'    => ['count' => (int) ($sums['deposit']->cnt ?? 0), 'amount' => round((float) ($sums['deposit']->total ?? 0), 2)],
                'withdrawal' => ['count' => (int) ($sums['withdrawal']->cnt ?? 0), 'amount' => round((float) ($sums['withdrawal']->total ?? 0), 2)],
            ],
            'filters' => $this->filterOptions(),
        ]);
    }

    /**
     * Принудительное закрытие чужой открытой смены администратором (право shifts.close).
     * Без counted_cash смена закрывается «по учёту» — без расхождения.
     */
    public function adminClose(Request $request, PosShift $shift)
    {
        $validated = $request->validate([
            'counted_cash' => 'nullable|numeric|min:0|max:99999999',
            'reason'       => 'required|string|min:3|max:255',
        ]);

        if (! $shift->isOpen()) {
            throw new PosShiftException('Смена уже закрыта.', 409, 'shift_closed');
        }

        $counted = isset($validated['counted_cash']) && $validated['counted_cash'] !== ''
            ? (float) $validated['counted_cash']
            : (float) $this->shifts->report($shift)['cash']['expected'];

        $closed = $this->shifts->close($shift, $request->user(), $counted, trim($validated['reason']));

        return response()->json(['shift' => $this->present($closed), 'report' => $closed->z_report]);
    }

    // ---------------------------------------------------------------

    private function requireCurrent(Request $request): PosShift
    {
        return $this->shifts->current($request->user(), $request)
            ?? throw new PosShiftException('Смена не открыта.', 409, 'shift_closed');
    }

    private function present(PosShift $shift): array
    {
        $shift->loadMissing(['openedBy:id,name', 'closedBy:id,name', 'terminal:id,name']);

        return [
            'id'              => $shift->id,
            'number'          => $shift->id,
            'register'        => $shift->register,
            'terminal'        => $shift->terminal ? ['id' => $shift->terminal->id, 'name' => $shift->terminal->name] : null,
            'opened_by'       => $shift->openedBy ? ['id' => $shift->openedBy->id, 'name' => $shift->openedBy->name] : null,
            'closed_by'       => $shift->closedBy ? ['id' => $shift->closedBy->id, 'name' => $shift->closedBy->name] : null,
            'opened_at'       => $shift->opened_at?->toIso8601String(),
            'closed_at'       => $shift->closed_at?->toIso8601String(),
            'is_open'         => $shift->isOpen(),
            'opening_cash'    => $shift->opening_cash,
            'expected_cash'   => $shift->expected_cash,
            'counted_cash'    => $shift->counted_cash,
            'cash_difference' => $shift->cash_difference,
            'admin_close'     => $shift->z_report['admin_close'] ?? null,
        ];
    }

    private function filterOptions(): array
    {
        $ids = PosShift::query()->pluck('opened_by')
            ->merge(PosShift::query()->whereNotNull('closed_by')->pluck('closed_by'))
            ->merge(PosCashOperation::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))
            ->filter()->unique();

        return [
            'cashiers'  => User::withTrashed()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']),
            'terminals' => PosTerminal::orderBy('name')->get(['id', 'name']),
        ];
    }
}
