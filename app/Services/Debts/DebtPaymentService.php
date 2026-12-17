<?php

namespace App\Services\Debts;

use App\Contracts\PaymentProviderInterface;
use App\Exceptions\DebtPaymentException;
use App\Models\CustomerDebt;
use App\Models\DebtPayment;
use App\Models\FinancialTransaction;
use App\Models\Payment;
use App\Services\Payments\PaymentSettlementService;
use App\Support\Alerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Погашение долга: наличными — сразу, безналом — QR GoPay. QR-выплата
 * записывается в долг только после подтверждения банка
 * (PaymentSettlementService → settleQrPayment), как и QR на кассе.
 */
class DebtPaymentService
{
    public const METHOD_CASH = 'cash';
    public const METHOD_QR   = 'qr';

    public function __construct(private PaymentProviderInterface $paymentProvider)
    {
    }

    /**
     * Принять наличные по долгу.
     *
     * @throws DebtPaymentException
     */
    public function payCash(CustomerDebt $debt, float $amount, ?int $userId): CustomerDebt
    {
        $amount = round($amount, 2);

        return DB::transaction(function () use ($debt, $amount, $userId) {
            // Блокировка: двойное нажатие «Принять» не запишет платёж дважды —
            // второй запрос увидит уже уменьшенный остаток
            $debt = CustomerDebt::whereKey($debt->id)->lockForUpdate()->firstOrFail();
            $this->ensurePayable($debt, $amount);
            $operation = (string) Str::uuid();
            $payment = $this->apply($debt, $amount, self::METHOD_CASH, $userId, $operation);
            $this->rememberClientRemaining($operation, $debt->user_id);
            // По этому номеру касса берёт квитанцию
            $debt->setAttribute('receipt_payment_id', $payment->id);

            return $debt;
        });
    }

    /**
     * Принять наличные от клиента одной суммой на все его долги. Сумма идёт
     * на самые старые долги первыми (по дате создания): полностью закрывает
     * один за другим, остаток уходит в частичную оплату следующего.
     *
     * Распределение считается здесь, по остаткам под блокировкой, — а не по
     * тому, что показал интерфейс. Каждому затронутому долгу — своя выплата и
     * свой приход в кассу, поэтому удаление, возвраты и отчёты работают как
     * раньше. Персоналу уходит одно уведомление на всю оплату.
     *
     * @return array{allocations: array<int, array{debt_id:int, order_id:int|null, amount:float, remaining:float, status:string}>, paid: float, remaining_total: float}
     * @throws DebtPaymentException
     */
    public function payClientCash(int $clientId, float $amount, ?int $userId): array
    {
        $amount = round($amount, 2);

        return DB::transaction(function () use ($clientId, $amount, $userId) {
            // Блокировка в порядке id — тот же порядок у оплаты одного долга,
            // поэтому две кассы одновременно не зайдут друг другу в тупик
            $debts = CustomerDebt::where('user_id', $clientId)
                ->whereIn('status', ['active', 'partial'])
                ->where('remaining_amount', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($debts->isEmpty()) {
                throw new DebtPaymentException('У клиента нет открытых долгов.', 409);
            }
            if ($amount <= 0) {
                throw new DebtPaymentException('Сумма должна быть больше 0.');
            }

            // Сравнение в тыйынах, как при оплате одного долга
            $totalCents = (int) $debts->sum(fn ($d) => (int) round((float) $d->remaining_amount * 100));
            $leftCents  = (int) round($amount * 100);
            if ($leftCents > $totalCents) {
                $total = number_format($totalCents / 100, 2, '.', '');
                throw new DebtPaymentException("Сумма больше общего долга клиента ({$total} сом).");
            }

            // Пока по долгу ждут оплату по QR, наличные могли бы закрыть его
            // раньше банка — и деньги банка пришлось бы возвращать
            $qrWaiting = Payment::whereIn('customer_debt_id', $debts->pluck('id'))
                ->whereIn('status', ['pending', 'processing'])
                ->exists();
            if ($qrWaiting) {
                throw new DebtPaymentException('По долгам клиента ждут оплату по QR. Дождитесь её или отмените QR в окне долга.', 409);
            }

            $operation = (string) Str::uuid();
            $allocations = $this->allocateFifo($debts, $leftCents, self::METHOD_CASH, $userId, $operation);
            $this->rememberClientRemaining($operation, $clientId);

            $remainingTotal = round(($totalCents - (int) round($amount * 100)) / 100, 2);
            $this->notifyClientPayment($debts->first(), $amount, count($allocations), $remainingTotal);

            return [
                'allocations'        => $allocations,
                'paid'               => $amount,
                'remaining_total'    => $remainingTotal,
                'receipt_payment_id' => DebtPayment::where('operation_id', $operation)->min('id'),
            ];
        });
    }

    // Сумма на долги по очереди (старые первыми); долги уже заблокированы
    private function allocateFifo($debts, int $leftCents, string $method, ?int $userId, string $operation): array
    {
        $allocations = [];
        foreach ($debts as $debt) {
            if ($leftCents <= 0) {
                break;
            }
            $take = min($leftCents, (int) round((float) $debt->remaining_amount * 100));
            $this->apply($debt, $take / 100, $method, $userId, $operation, notify: false);
            $leftCents -= $take;

            $allocations[] = [
                'debt_id'   => $debt->id,
                'order_id'  => $debt->order_id,
                'amount'    => $take / 100,
                'remaining' => (float) $debt->remaining_amount,
                'status'    => $debt->status,
            ];
        }

        return $allocations;
    }

    /**
     * QR на общую сумму клиента. Платёж привязан к самому старому открытому
     * долгу по заказу (на него выпускается QR у банка), а после подтверждения
     * банка сумма распределяется на все долги клиента, старые первыми
     * (settleQrPayment). Вызывать вне транзакции: внешний HTTP-запрос.
     *
     * @throws DebtPaymentException
     * @throws \App\Exceptions\PaymentProviderUnavailableException
     */
    public function createClientQr(int $clientId, float $amount): Payment
    {
        $amount = round($amount, 2);

        $open = fn () => CustomerDebt::where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->orderBy('id');

        // Прежние неоплаченные QR клиента гасятся, чтобы не заплатили дважды
        foreach ($open()->get() as $debt) {
            if ($this->cancelPendingQr($debt)) {
                throw new DebtPaymentException('Прежний QR уже оплачен — оплата зачтена. Обновите список и проверьте остаток.', 409);
            }
        }

        $payment = DB::transaction(function () use ($open, $clientId, $amount) {
            $debts = $open()->lockForUpdate()->get();
            if ($debts->isEmpty()) {
                throw new DebtPaymentException('У клиента нет открытых долгов.', 409);
            }
            if ($amount <= 0) {
                throw new DebtPaymentException('Сумма должна быть больше 0.');
            }
            $totalCents = (int) $debts->sum(fn ($d) => (int) round((float) $d->remaining_amount * 100));
            if ((int) round($amount * 100) > $totalCents) {
                $total = number_format($totalCents / 100, 2, '.', '');
                throw new DebtPaymentException("Сумма больше общего долга клиента ({$total} сом).");
            }
            $carrier = $debts->first(fn ($d) => $d->order_id);
            if (! $carrier) {
                throw new DebtPaymentException('Оплата по QR доступна только для долга по заказу. Примите наличные.');
            }

            return Payment::create([
                'order_id'         => $carrier->order_id,
                'customer_debt_id' => $carrier->id,
                'debt_client_id'   => $clientId,
                'payment_method'   => self::METHOD_QR,
                'status'           => 'pending',
                'amount'           => $amount,
                'currency'         => 'SOM',
            ]);
        });

        try {
            $payload = $this->paymentProvider->createPayment($payment->order, $payment);
        } catch (\Throwable $e) {
            $payment->update(['status' => 'failed']);
            throw new DebtPaymentException('QR-оплата сейчас недоступна. Примите оплату наличными.', 503);
        }

        $payment->update([
            'transaction_id'  => $payload['payment_id'],
            'payment_details' => json_encode($payload),
        ]);

        return $payment->fresh();
    }

    /**
     * Выпустить QR на погашение долга. Прежний неоплаченный QR этого долга
     * гасится у провайдера, чтобы по нему нельзя было заплатить второй раз.
     *
     * Вызывать вне транзакции: обращение к провайдеру — внешний HTTP-запрос.
     *
     * С $stopIfPaid новый QR не выпускается, если прежний оказался уже
     * оплачен: покупатель мог не знать об этом и заплатить дважды.
     *
     * @throws DebtPaymentException
     * @throws \App\Exceptions\PaymentProviderUnavailableException
     */
    public function createQr(CustomerDebt $debt, float $amount, bool $stopIfPaid = false): Payment
    {
        $amount = round($amount, 2);

        if (! $debt->order_id) {
            throw new DebtPaymentException('Оплата по QR доступна только для долга по заказу. Примите наличные.');
        }

        if ($this->cancelPendingQr($debt) && $stopIfPaid) {
            throw new DebtPaymentException('Прежний QR уже оплачен — оплата зачтена. Проверьте остаток долга.', 409);
        }

        $payment = DB::transaction(function () use ($debt, $amount) {
            $debt = CustomerDebt::whereKey($debt->id)->lockForUpdate()->firstOrFail();
            $this->ensurePayable($debt, $amount);

            return Payment::create([
                'order_id'         => $debt->order_id,
                'customer_debt_id' => $debt->id,
                'payment_method'   => self::METHOD_QR,
                'status'           => 'pending',
                'amount'           => $amount,
                'currency'         => 'SOM',
            ]);
        });

        try {
            $payload = $this->paymentProvider->createPayment($debt->order, $payment);
        } catch (\Throwable $e) {
            $payment->update(['status' => 'failed']);
            throw new DebtPaymentException('QR-оплата сейчас недоступна. Примите оплату наличными.', 503);
        }

        $payment->update([
            'transaction_id'  => $payload['payment_id'],
            'payment_details' => json_encode($payload),
        ]);

        return $payment->fresh();
    }

    /**
     * Состояние QR-погашения для окна ожидания. С $askProvider — спросить
     * провайдера (если вебхук задерживается).
     */
    public function qrStatus(Payment $payment, bool $askProvider = false): Payment
    {
        if ($askProvider && in_array($payment->status, ['pending', 'processing'], true)) {
            $remote = $this->paymentProvider->fetchStatus($payment);

            if ($remote === PaymentProviderInterface::STATUS_PAID) {
                app(PaymentSettlementService::class)->settleCommitted($payment->transaction_id);
            } elseif (in_array($remote, [PaymentProviderInterface::STATUS_CLOSED, PaymentProviderInterface::STATUS_DECLINED], true)) {
                // Банк закрыл QR (истёк, отменён, сбой) — иначе окно ждало бы вечно.
                // Только если вебхук не успел провести этот платёж
                Payment::whereKey($payment->id)
                    ->whereIn('status', ['pending', 'processing'])
                    ->update(['status' => 'failed']);
            }
        }

        return $payment->fresh();
    }

    /**
     * Отменить QR-погашение (покупатель передумал, QR истёк). Если банк уже
     * принял оплату — она проводится, и вызывающий увидит status completed.
     *
     * @throws \App\Exceptions\PaymentProviderUnavailableException
     */
    public function cancelQr(Payment $payment): Payment
    {
        if (in_array($payment->status, ['pending', 'processing'], true)) {
            $this->cancelProviderPayment($payment);
        }

        return $payment->fresh();
    }

    /**
     * Банк подтвердил QR-погашение. Вызывается из PaymentSettlementService
     * внутри транзакции с заблокированным платежом. Возвращает false, если
     * долг к этому моменту закрыт/отменён или сумма больше остатка — тогда
     * деньги нужно вернуть покупателю.
     */
    public function settleQrPayment(Payment $payment): bool
    {
        if ($payment->debt_client_id) {
            return $this->settleClientQr($payment);
        }

        $debt = CustomerDebt::whereKey($payment->customer_debt_id)->lockForUpdate()->first();

        try {
            if (! $debt) {
                throw new DebtPaymentException('Долг не найден.');
            }
            $this->ensurePayable($debt, (float) $payment->amount);
        } catch (DebtPaymentException $e) {
            return false;
        }

        $operation = self::qrOperation($payment);
        $this->apply($debt, (float) $payment->amount, self::METHOD_QR, null, $operation);
        $this->rememberClientRemaining($operation, $debt->user_id);

        return true;
    }

    // QR на общую сумму клиента: распределение по долгам, старые первыми
    private function settleClientQr(Payment $payment): bool
    {
        $debts = CustomerDebt::where('user_id', $payment->debt_client_id)
            ->whereIn('status', ['active', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $totalCents = (int) $debts->sum(fn ($d) => (int) round((float) $d->remaining_amount * 100));
        $amountCents = (int) round((float) $payment->amount * 100);

        // Долги к этому моменту закрыли или стали меньше суммы — деньги вернуть
        if ($debts->isEmpty() || $amountCents > $totalCents) {
            return false;
        }

        $operation = self::qrOperation($payment);
        $allocations = $this->allocateFifo($debts, $amountCents, self::METHOD_QR, null, $operation);
        $this->rememberClientRemaining($operation, $payment->debt_client_id);
        $this->notifyClientPayment(
            $debts->first(),
            $amountCents / 100,
            count($allocations),
            round(($totalCents - $amountCents) / 100, 2),
            self::METHOD_QR,
        );

        return true;
    }

    // ---------------------------------------------------------------

    /** Метка выплат, проведённых по одному QR: по ней касса находит квитанцию. */
    public static function qrOperation(Payment $payment): string
    {
        return "qr-{$payment->id}";
    }

    // Общий долг клиента сразу после оплаты — для квитанции
    private function rememberClientRemaining(string $operation, int $clientId): void
    {
        $left = CustomerDebt::where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->sum('remaining_amount');

        DebtPayment::where('operation_id', $operation)->update(['client_remaining_after' => round((float) $left, 2)]);
    }

    private function ensurePayable(CustomerDebt $debt, float $amount): void
    {
        if (! in_array($debt->status, ['active', 'partial'], true)) {
            throw new DebtPaymentException('Долг уже закрыт или отменён — принимать оплату не по чему.', 409);
        }
        if ($amount <= 0) {
            throw new DebtPaymentException('Сумма должна быть больше 0.');
        }
        // Сравнение в тыйынах, как на кассе
        if (round($amount * 100) > round((float) $debt->remaining_amount * 100)) {
            throw new DebtPaymentException("Сумма больше остатка долга ({$debt->remaining_amount} сом).");
        }
    }

    // Выплата по заблокированному долгу: запись выплаты, остаток, статус
    // заказа и приход в кассу
    private function apply(CustomerDebt $debt, float $amount, string $method, ?int $userId, string $operation, bool $notify = true): DebtPayment
    {
        $payment = DebtPayment::create([
            'customer_debt_id' => $debt->id,
            'amount'           => $amount,
            'payment_method'   => $method,
            // Кто принял наличные; по QR деньги получает банк
            'received_by'      => $method === self::METHOD_QR ? null : $userId,
            'operation_id'     => $operation,
        ]);

        $debt->paid_amount      = round((float) $debt->paid_amount + $amount, 2);
        $debt->remaining_amount = round((float) $debt->remaining_amount - $amount, 2);

        if ($debt->remaining_amount <= 0) {
            $debt->status           = 'paid';
            $debt->remaining_amount = 0;

            if ($debt->order_id) {
                $debt->order()->update(['payment_status' => 'paid']);
            }
        } else {
            $debt->status = 'partial';

            // Частичная оплата долга — заказ «оплачен частично»
            if ($debt->order_id) {
                $debt->order()->update(['payment_status' => 'partial']);
            }
        }
        $debt->save();

        $payment->update([
            'debt_total'      => $debt->total_amount,
            'remaining_after' => $debt->remaining_amount,
        ]);

        // В «Финансах» показываем имя клиента, а не его ID
        $customer = $debt->user->name ?? "клиент #{$debt->user_id}";

        FinancialTransaction::create([
            'user_id'        => $userId,
            'type'           => 'income',
            'amount'         => $amount,
            'category'       => 'debt_payment',
            'trackable_type' => DebtPayment::class,
            'trackable_id'   => $payment->id,
            'description'    => $method === self::METHOD_QR
                ? "Оплата долга по QR (GoPay) от {$customer}"
                : "Оплата долга от {$customer}",
            'payment_method' => $method,
        ]);

        if ($notify) {
            $this->notifyStaff($debt, $amount, $method);
        }

        return $payment;
    }

    // Уведомление персоналу о каждой выплате по долгу (в той же транзакции)
    private function notifyStaff(CustomerDebt $debt, float $amount, string $method): void
    {
        $customer = $debt->user->name ?? "клиент #{$debt->user_id}";
        $orderNumber = $debt->order->order_number ?? null;
        $sum = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');

        $message = "{$customer}: оплата долга {$sum($amount)} сом "
            . ($method === self::METHOD_QR ? 'по QR' : 'наличными')
            . ($orderNumber ? " (заказ {$orderNumber})" : '') . '. '
            . ($debt->status === 'paid'
                ? 'Долг погашен полностью.'
                : "Остаток {$sum((float) $debt->remaining_amount)} сом.");

        Alerts::raise(Alerts::DEBT_PAID, $message, [
            'debt_id'      => $debt->id,
            'order_number' => $orderNumber,
            'amount'       => $amount,
            'method'       => $method,
        ], 'low');
    }

    // Одно уведомление на оплату клиента сразу по нескольким долгам
    private function notifyClientPayment(CustomerDebt $debt, float $amount, int $debtsCount, float $remainingTotal, string $method = self::METHOD_CASH): void
    {
        $customer = $debt->user->name ?? "клиент #{$debt->user_id}";
        $sum = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');

        $message = "{$customer}: оплата долга {$sum($amount)} сом " . ($method === self::METHOD_QR ? 'по QR' : 'наличными')
            . ($debtsCount > 1 ? " (распределена на {$debtsCount} заказа)" : '') . '. '
            . ($remainingTotal <= 0
                ? 'Долг погашен полностью.'
                : "Общий остаток {$sum($remainingTotal)} сом.");

        Alerts::raise(Alerts::DEBT_PAID, $message, [
            'user_id' => $debt->user_id,
            'amount'  => $amount,
            'method'  => $method,
            'debts'   => $debtsCount,
        ], 'low');
    }

    // true — какой-то из прежних QR уже оплачен (оплата проведена)
    private function cancelPendingQr(CustomerDebt $debt): bool
    {
        $pending = Payment::where('customer_debt_id', $debt->id)
            ->whereIn('status', ['pending', 'processing'])
            ->get();

        $paid = false;
        foreach ($pending as $payment) {
            $paid = $this->cancelProviderPayment($payment) || $paid;
        }

        return $paid;
    }

    private function cancelProviderPayment(Payment $payment): bool
    {
        if (! $payment->transaction_id) {
            $payment->update(['status' => 'failed']);

            return false;
        }

        if ($this->paymentProvider->cancelPayment($payment) === PaymentProviderInterface::CANCEL_ALREADY_PAID) {
            // Уже оплачен — проводим, новый QR выпустится на меньший остаток
            app(PaymentSettlementService::class)->settleCommitted($payment->transaction_id);

            return true;
        }

        // Только если вебхук не успел провести этот платёж
        Payment::whereKey($payment->id)
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'failed']);

        return false;
    }
}
