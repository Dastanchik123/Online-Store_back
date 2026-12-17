<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// ShouldBroadcastNow — см. комментарий в NewOrderPlaced: без этого рассылка
// шла через очередь (queue.default=database без воркера) и не доходила.
class OrderStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public Order $order;

    // null — вызывающий не знает, менялся ли статус: тогда смотрим
    // wasChanged('status') у модели (верно, если после смены статуса
    // заказ больше не сохраняли)
    private ?bool $statusChanged;

    public function __construct(Order $order, ?bool $statusChanged = null)
    {
        $this->order         = $order;
        $this->statusChanged = $statusChanged;
    }

    public function statusChanged(): bool
    {
        return $this->statusChanged ?? $this->order->wasChanged('status');
    }

    public function broadcastOn(): array
    {
        return [
            // Покупатель на странице отслеживания заказа. По uuid, а не по
            // номеру: номера чеков идут подряд, и на канал «order.P-15»
            // можно было подписаться, перебирая номера, не делая ни одного
            // запроса к API (uuid выдаёт только троттлируемый trackByNumber)
            new Channel('order.' . $this->order->uuid),
            // Админка/касса/закупщик — живое обновление списка заказов
            new PrivateChannel('admin.orders'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'OrderStatusUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'id'             => $this->order->id,
            'order_number'   => $this->order->order_number,
            'status'         => $this->order->status,
            'payment_status' => $this->order->payment_status,
            'shipped_at'     => $this->order->shipped_at,
            'delivered_at'   => $this->order->delivered_at,
        ];
    }
}
