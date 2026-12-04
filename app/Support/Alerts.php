<?php

namespace App\Support;

use App\Models\SystemAlert;
use App\Services\Push\PushNotificationService;
use Illuminate\Support\Facades\Log;

/**
 * Уведомления персоналу о ситуациях, которые требуют ручного действия
 * (страница «Алерты» в админке, право alerts.manage). Пишутся в той же
 * транзакции, что и операция: откатилась операция — не остаётся и алерта.
 */
class Alerts
{
    // Деньги по QR получены, но товар по ним не отдаётся (двойная оплата,
    // оплата уже отменённого заказа) — вернуть покупателю наличными
    public const PAYMENT_NEEDS_REFUND = 'payment_needs_refund';

    // Сумма в уведомлении GoPay не совпала с суммой платежа
    public const PAYMENT_AMOUNT_MISMATCH = 'payment_amount_mismatch';

    // Уведомление об оплате по платежу, которого у нас нет
    public const PAYMENT_UNKNOWN = 'payment_unknown';

    // Остаток товара ушёл в минус (продан товар, которого нет по учёту)
    public const NEGATIVE_STOCK = 'negative_stock';

    // Покупатель внёс деньги по долгу (наличными или по QR)
    public const DEBT_PAID = 'debt_paid';

    public static function raise(string $type, string $message, array $data = [], string $priority = 'medium'): SystemAlert
    {
        $alert = SystemAlert::create([
            'type'     => $type,
            'message'  => $message,
            'data'     => $data,
            'priority' => $priority,
            'is_read'  => false,
        ]);

        self::pushToStaff($alert);

        return $alert;
    }

    // Push на телефоны персонала. После ответа сервера: FCM не тормозит кассу
    // и вебхук банка. К этому моменту транзакция завершена — если она
    // откатилась, записи уже нет и отправлять нечего.
    // Алерты создаются из HTTP-запросов и artisan-команд. Из задачи очереди так
    // отправлять нельзя: воркер вызывает terminate не после каждой задачи.
    private static function pushToStaff(SystemAlert $alert): void
    {
        $push = app(PushNotificationService::class);
        if (! $push->isEnabled()) {
            return;
        }

        $id = $alert->id;
        app()->terminating(function () use ($push, $id) {
            // Оплата или продажа уже проведены: никакая ошибка отправки не должна
            // дойти до ответа и помешать остальным отложенным уведомлениям
            try {
                if ($fresh = SystemAlert::find($id)) {
                    $push->notifyStaffAlert($fresh);
                }
            } catch (\Throwable $e) {
                Log::warning('Push: уведомление персоналу не отправлено — ' . $e->getMessage(), ['alert_id' => $id]);
            }
        });
    }
}
