<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

use App\Traits\HasUuid;

class Order extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    // Канал продажи (колонка channel)
    public const CHANNEL_ONLINE       = 'online';
    public const CHANNEL_POS          = 'pos';
    public const CHANNEL_SELF_SERVICE = 'self_service';
    public const CHANNELS             = [self::CHANNEL_ONLINE, self::CHANNEL_POS, self::CHANNEL_SELF_SERVICE];

    protected $fillable = [
        'uuid',
        'order_number',
        'user_id',
        'shipping_address_id',
        'billing_address_id',
        'status',
        'payment_status',
        'payment_method',
        'channel',
        'terminal_id',
        'subtotal',
        'total_amount',
        'tax',
        'shipping_cost',
        'discount',
        'manual_discount',
        'items_discount',
        'coupon_id',
        'total',
        'currency',
        'notes',
        'is_financed',
        'cash_received',
        'transfer_received',
        'change_amount',
        'is_debt',
        'debt_due_date',
        'staff_id',
        'pos_shift_id',
        'shipped_at',
        'delivered_at',
    ];

    protected $casts = [
        'subtotal'      => 'decimal:2',
        'tax'           => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'discount'        => 'decimal:2',
        'manual_discount' => 'decimal:2',
        'items_discount'  => 'decimal:2',
        'total'           => 'decimal:2',
        'is_debt'         => 'boolean',
        'debt_due_date'   => 'date:Y-m-d',
        'shipped_at'    => 'datetime',
        'delivered_at'  => 'datetime',
    ];

    
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($order) {
            if (empty($order->order_number)) {
                $order->order_number = 'ORD-' . strtoupper(Str::random(10));
            }
            if (empty($order->channel)) {
                $order->channel = self::CHANNEL_ONLINE;
            }
        });

        // Push покупателю о смене статуса онлайн-заказа (касса и
        // самообслуживание — покупка на месте, уведомлять не о чем). Шлём
        // после ответа сервера: доставка в FCM не тормозит и не ломает запрос.
        static::updated(function ($order) {
            if (! $order->wasChanged('status') || ! $order->user_id || $order->channel !== self::CHANNEL_ONLINE) {
                return;
            }
            $push = app(\App\Services\Push\PushNotificationService::class);
            if (! $push->isEnabled()) {
                return;
            }
            $orderId = $order->id;
            app()->terminating(function () use ($push, $orderId) {
                if ($fresh = self::find($orderId)) {
                    $push->notifyOrderStatus($fresh);
                }
            });
        });
    }

    public function resolveRouteBinding($value, $field = null)
    {
        if (is_numeric($value)) {
            return $this->where('id', $value)->first();
        }
        return $this->where('uuid', $value)->first();
    }

    
    public function user()
    {
        // withTrashed: исторический заказ не должен терять ссылку на клиента,
        // если тот был впоследствии (soft-)удалён — как уже сделано для OrderItem::product().
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'staff_id')->withTrashed();
    }

    public function shippingAddress()
    {
        return $this->belongsTo(Address::class, 'shipping_address_id')->withTrashed();
    }

    public function billingAddress()
    {
        return $this->belongsTo(Address::class, 'billing_address_id')->withTrashed();
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    // Оплаты самого заказа. QR-погашения долга по заказу сюда не входят: они
    // не должны влиять на статус оплаты заказа, отмену его QR и т.п.
    public function payments()
    {
        return $this->hasMany(Payment::class)->whereNull('customer_debt_id');
    }

    // Способы оплаты, которые ставит только банк (QR GoPay), не сотрудник
    public const BANK_PAYMENT_METHODS = ['mbank', 'qr', 'mixed'];

    // Оплату подтвердил банк (QR GoPay): деньги пришли на счёт, поэтому
    // статус и способ оплаты вручную не меняются — иначе учёт разойдётся с
    // выпиской. Отмена/возврат по-прежнему возможны (деньги — наличными).
    public function isPaidByBank(): bool
    {
        return self::whereBankConfirmed($this->payments())->exists();
    }

    // Подтверждённый банком QR-платёж (ручной платёж сотрудника — не банк)
    public static function whereBankConfirmed($paymentsQuery)
    {
        return $paymentsQuery->where('status', 'completed')->whereIn('payment_method', Payment::BANK_METHODS);
    }

    // Долг по заказу (продажа в долг): сколько внесено и сколько осталось
    public function debt()
    {
        return $this->hasOne(CustomerDebt::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Пересчитывает payment_status по агрегату ВСЕХ платежей заказа (не по
     * одному последнему изменённому) — иначе откат одного платежа на
     * pending/failed мог оставить заказ формально "paid".
     */
    /**
     * Есть ли по заказу неполностью погашенный долг. Пока есть, заказ нельзя
     * оплатить «как обычно» (QR, ручной платёж): клиент заплатил бы его
     * целиком второй раз — долг при этом остался бы открытым.
     */
    public function hasOpenDebt(): bool
    {
        return CustomerDebt::where('order_id', $this->id)
            ->whereIn('status', ['active', 'partial'])
            ->exists();
    }

    public function syncPaymentStatus(): void
    {
        $this->refresh();

        $completedTotal = (float) $this->payments()->where('status', 'completed')->sum('amount');
        $hasRefunded     = $this->payments()->where('status', 'refunded')->exists();
        $hasFailedOnly   = ! $hasRefunded && $completedTotal <= 0 && $this->payments()->where('status', 'failed')->exists();

        // Сначала «оплачен»: возврат лишнего (двойного) QR-платежа помечает
        // этот платёж refunded, но заказ при этом остаётся оплаченным
        if ($completedTotal > 0 && $completedTotal >= (float) $this->total) {
            $status = 'paid';
        } elseif ($hasRefunded) {
            $status = 'refunded';
        } elseif ($hasFailedOnly) {
            $status = 'failed';
        } else {
            $status = 'pending';
        }

        // Заказ, закрытый выплатами по долгу, не «разоплачивается»: эти деньги
        // записаны на DebtPayment, а не на платежи заказа, и здесь их не видно
        if (in_array($status, ['pending', 'failed', 'partial'], true)
            && CustomerDebt::where('order_id', $this->id)->where('status', 'paid')->exists()) {
            $status = 'paid';
        } elseif (in_array($status, ['pending', 'failed'], true)
            && CustomerDebt::where('order_id', $this->id)->where('status', 'partial')->exists()) {
            $status = 'partial';
        }

        if ($this->payment_status !== $status) {
            $this->update(['payment_status' => $status]);
        }
    }
}
