<?php

namespace App\Listeners;

use App\Contracts\SmsSender;
use App\Events\OrderStatusUpdated;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * SMS покупателю, когда персонал собрал онлайн-заказ (статус shipped).
 * Нужна тем, кто вошёл по SMS и не указал почту. Ошибка шлюза не должна
 * ломать смену статуса — только пишется в лог.
 */
class SendOrderReadySms
{
    public function __construct(private SmsSender $sms)
    {
    }

    public function handle(OrderStatusUpdated $event): void
    {
        $order = $event->order;

        if (! $order->wasChanged('status')
            || $order->status !== 'shipped'
            || $order->channel !== Order::CHANNEL_ONLINE) {
            return;
        }

        $phone = $order->user?->phone;
        if (! $phone) {
            return;
        }

        try {
            $this->sms->send($phone, "Заказ {$order->order_number} собран и готов к выдаче. Спасибо за покупку!");
        } catch (\Throwable $e) {
            Log::warning("SMS о готовности заказа {$order->order_number} не отправлено: " . $e->getMessage());
        }
    }
}
