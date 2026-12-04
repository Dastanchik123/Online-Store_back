<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class FinancialTransactionController extends Controller
{

    public function index(Request $request)
    {
        $query = FinancialTransaction::with('user')->latest()->orderByDesc('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('payment_method')) {
            // «Безнал» — всё, что не наличные: bank, qr, mbank (так же считает
            // баланс счёта в аналитике)
            if ($request->payment_method === 'bank') {
                $query->where('payment_method', '!=', 'cash');
            } else {
                $query->where('payment_method', $request->payment_method);
            }
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        // Итоги по всему отфильтрованному списку, а не только по странице
        $totals = (clone $query)->reorder()->toBase()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        // Удалённые показываем только по явной просьбе. В итоги они не входят.
        if ($request->boolean('include_deleted')) {
            $query->withTrashed();
        }

        $perPage = min(max((int) $request->get('limit', 20), 1), 200);

        return $query->paginate($perPage)->toArray() + [
            'totals' => [
                'income'  => round((float) ($totals['income'] ?? 0), 2),
                'expense' => round((float) ($totals['expense'] ?? 0), 2),
            ],
        ];
    }


    public function store(Request $request)
    {
        $validated = $this->validateManual($request);

        $transaction          = new FinancialTransaction(Arr::except($validated, 'created_at'));
        $transaction->user_id = auth()->id();

        // Из формы приходит только дата — время берём текущее, иначе в списке
        // у всех ручных операций стояло бы 00:00
        if (! empty($validated['created_at'])) {
            $transaction->created_at = $this->withTime($validated['created_at'], now());
        }
        $transaction->save();

        return response()->json($transaction, 201);
    }


    public function show(FinancialTransaction $finance)
    {
        return $finance;
    }


    public function update(Request $request, FinancialTransaction $finance)
    {
        // Системные записи — копия документа (оплата долга, продажа, закупка).
        // Правка здесь не меняет сам документ и разводит кассу, долги и отчёты
        if ($finance->isAutomatic()) {
            return response()->json([
                'message' => 'Эта операция создана автоматически (продажа, оплата долга или закупка) — изменить её нельзя. Исправьте связанный документ.',
            ], 409);
        }

        $validated = $this->validateManual($request);
        $finance->auditReason = $this->validateReason($request);

        $finance->fill(Arr::except($validated, 'created_at'));

        // Дату меняем только если выбрали другой день; время операции сохраняем
        if (! empty($validated['created_at'])) {
            $date = $this->withTime($validated['created_at'], $finance->created_at ?? now());
            if (! $finance->created_at || ! $date->isSameDay($finance->created_at)) {
                $finance->created_at = $date;
            }
        }
        $finance->save();

        return $finance;
    }


    public function destroy(Request $request, FinancialTransaction $finance)
    {
        // Системные записи (созданные автоматически другим модулем — закупкой,
        // оплатой долга, продажей и т.д.) нельзя стирать напрямую: это никак
        // не сверяется с источником (paid_amount закупки, статус долга/заказа)
        // и молча искажает финансовые отчёты. Удалять такие можно только через
        // reversal-логику владельца (например DELETE /purchases/{id}).
        // Вручную занесённые записи (trackable_id = null) удалять можно.
        if ($finance->isAutomatic()) {
            return response()->json([
                'message' => 'Нельзя удалить транзакцию, созданную автоматически (привязана к закупке/долгу/заказу). Отмените или удалите связанный документ вместо этого.',
            ], 409);
        }

        // Удаление мягкое: запись остаётся в базе и попадает в журнал вместе с причиной
        $finance->auditReason = $this->validateReason($request);
        $finance->delete();
        return response()->noContent();
    }

    // Журнал правок и удалений одной операции — видно, кто, когда и что менял
    public function history(int $id)
    {
        FinancialTransaction::withTrashed()->findOrFail($id);

        return AuditLog::with('user:id,name')
            ->where('auditable_type', FinancialTransaction::class)
            ->where('auditable_id', $id)
            ->latest('id')
            ->get(['id', 'user_id', 'action', 'old_values', 'new_values', 'created_at']);
    }

    // Остатки кассы и банка — та же формула, что в AnalyticsController::getSummaryData.
    // Отдельный эндпоинт нужен, чтобы страница финансов не тянула аналитику продаж
    // (она закрыта для админа) и доступна по праву finances.view.
    public function balances()
    {
        $income  = FinancialTransaction::where('type', 'income');
        $expense = FinancialTransaction::where('type', 'expense');

        $cash = (float) ((clone $income)->where('payment_method', 'cash')->sum('amount')
            - (clone $expense)->where('payment_method', 'cash')->sum('amount'));
        $bank = (float) ((clone $income)->where('payment_method', '!=', 'cash')->sum('amount')
            - (clone $expense)->where('payment_method', '!=', 'cash')->sum('amount'));

        return response()->json([
            'cash_balance' => $cash,
            'bank_balance' => $bank,
        ]);
    }

    // Причина обязательна при правке и удалении ручной операции
    private function validateReason(Request $request): string
    {
        return $request->validate([
            'reason' => 'required|string|min:3|max:500',
        ], [
            'reason.required' => 'Укажите причину изменения.',
            'reason.min'      => 'Причина должна быть не короче 3 символов.',
        ])['reason'];
    }

    // Поля ручной операции — общие для создания и изменения
    private function validateManual(Request $request): array
    {
        return $request->validate([
            'type'           => 'required|in:income,expense',
            'amount'         => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|in:cash,bank',
            // Ручная запись не может выдавать себя за продажу или оплату долга
            'category'       => ['required', 'string', Rule::notIn(FinancialTransaction::SYSTEM_CATEGORIES)],
            'description'    => 'nullable|string',
            'created_at'     => 'nullable|date',
        ], [
            'amount.min'      => 'Сумма должна быть больше 0.',
            'category.not_in' => 'Эта категория заполняется системой автоматически — выберите другую.',
        ]);
    }

    // «2026-12-01» без времени дополняется временем из $time
    private function withTime(string $value, Carbon $time): Carbon
    {
        $date = Carbon::parse($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $date->setTimeFrom($time) : $date;
    }
}
