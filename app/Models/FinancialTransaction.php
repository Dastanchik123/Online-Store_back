<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

use App\Traits\HasUuid;
class FinancialTransaction extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    // Категории, которые пишет только система — в ручной операции запрещены
    public const SYSTEM_CATEGORIES = [
        'sale',
        'debt_payment',
        'purchase',
        'purchase_payment',
    ];

    protected $fillable = [
        'uuid',
        'user_id',
        'type',
        'amount',
        'payment_method',
        'category',
        'trackable_type',
        'trackable_id',
        'description',
        'pos_shift_id',
    ];

    protected static function booted()
    {
        // Наличные, прошедшие через ящик кассы (оплата долга, возврат), —
        // в смену, которую касса прислала заголовком X-Pos-Shift
        static::creating(function (FinancialTransaction $transaction) {
            if ($transaction->pos_shift_id || $transaction->payment_method !== 'cash') {
                return;
            }
            $shift = app(\App\Services\Pos\PosShiftService::class)->fromCurrentRequestQuietly();
            if ($shift) {
                $transaction->pos_shift_id = $shift->id;
            }
        });
    }

    // Причина правки/удаления — не колонка, а пометка для журнала (AppServiceProvider)
    public ?string $auditReason = null;

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function trackable()
    {
        return $this->morphTo();
    }

    // Создана автоматически и привязана к документу (заказ, долг, закупка)
    public function isAutomatic(): bool
    {
        return $this->trackable_id !== null;
    }
}
