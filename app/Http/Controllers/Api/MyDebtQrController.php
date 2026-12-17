<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DebtPaymentException;
use App\Exceptions\PaymentProviderUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\CustomerDebt;
use App\Models\Payment;
use App\Services\Debts\DebtPaymentService;
use Illuminate\Http\Request;

/**
 * Покупатель гасит свой долг по QR из профиля. Тот же DebtPaymentService, что
 * и у сотрудника на странице «Долги»: долг уменьшается только после
 * подтверждения банка (вебхук GoPay или проверка статуса у провайдера).
 *
 * Чужой долг и чужой платёж отвечают 404 — существование не раскрываем.
 */
class MyDebtQrController extends Controller
{
    public function __construct(private DebtPaymentService $debtPayments)
    {
    }

    public function store(Request $request, CustomerDebt $debt)
    {
        // Раньше любых действий: createQr гасит прежний QR этого долга, и без
        // проверки посторонний отменял бы чужую оплату
        $this->ensureOwn($request, $debt);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);
        $amount = round((float) $validated['amount'], 2);

        if (! $debt->order_id) {
            throw new DebtPaymentException('Этот долг можно погасить только в магазине.');
        }
        // Тоже до createQr: из-за неверной суммы действующий QR не отменяется
        if (round($amount * 100) > round((float) $debt->remaining_amount * 100)) {
            throw new DebtPaymentException("Сумма больше остатка долга ({$debt->remaining_amount} сом).");
        }

        try {
            $payment = $this->debtPayments->createQr($debt, $amount, true);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (DebtPaymentException $e) {
            // Текст сервиса про «примите наличные» — для сотрудника
            if ($e->status() === 503) {
                throw new DebtPaymentException('QR-оплата сейчас недоступна. Попробуйте позже или оплатите в магазине.', 503);
            }
            throw $e;
        }

        return response()->json($this->present($payment), 201);
    }

    // QR на любую сумму в пределах всего долга покупателя: после подтверждения
    // банка сумма сама распределяется на заказы, старые первыми
    public function storeAll(Request $request)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
        ]);

        try {
            $payment = $this->debtPayments->createClientQr((int) $request->user()->id, (float) $validated['amount']);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (DebtPaymentException $e) {
            // Текст сервиса про «примите наличные» — для сотрудника
            if ($e->status() === 503) {
                throw new DebtPaymentException('QR-оплата сейчас недоступна. Попробуйте позже или оплатите в магазине.', 503);
            }
            if ($e->status() === 422 && str_contains($e->getMessage(), 'только для долга по заказу')) {
                throw new DebtPaymentException('Этот долг можно погасить только в магазине.');
            }
            throw $e;
        }

        return response()->json($this->present($payment), 201);
    }

    // Опрос окна ожидания: только то, что уже известно системе
    public function show(Request $request, Payment $payment)
    {
        $this->ensureOwnPayment($request, $payment);

        return response()->json($this->present($payment));
    }

    // «Проверить оплату»: спросить банк, если уведомление задерживается
    public function check(Request $request, Payment $payment)
    {
        $this->ensureOwnPayment($request, $payment);

        return response()->json($this->present($this->debtPayments->qrStatus($payment, true)));
    }

    public function cancel(Request $request, Payment $payment)
    {
        $this->ensureOwnPayment($request, $payment);

        try {
            $payment = $this->debtPayments->cancelQr($payment);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($this->present($payment));
    }

    private function ensureOwn(Request $request, ?CustomerDebt $debt): void
    {
        abort_unless($debt && (int) $debt->user_id === (int) $request->user()->id, 404);
    }

    private function ensureOwnPayment(Request $request, Payment $payment): void
    {
        abort_unless($payment->customer_debt_id, 404);
        $this->ensureOwn($request, $payment->debt);
    }

    private function present(Payment $payment): array
    {
        $details = json_decode((string) $payment->payment_details, true) ?: [];
        $debt    = CustomerDebt::find($payment->customer_debt_id);

        return [
            'id'           => $payment->id,
            'status'       => $payment->status,
            'amount'       => (float) $payment->amount,
            'qr_value'     => $details['qr_value'] ?? null,
            'checkout_url' => $details['checkout_url'] ?? null,
            'expires_at'   => $details['expires_at'] ?? null,
            'debt'         => $debt?->only(['id', 'status', 'total_amount', 'paid_amount', 'remaining_amount']),
        ];
    }
}
