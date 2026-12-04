<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Действие кассира, после которого товар «уходит» из чека или откладывается.
 * Записи только добавляются: ни изменить, ни удалить их через API нельзя.
 */
class PosEvent extends Model
{
    public const TYPES = [
        'line_removed',      // позицию убрали из чека
        'quantity_reduced',  // уменьшили количество
        'cart_cleared',      // очистили весь чек
        'receipt_cancelled', // отменили чек
        'qr_cancelled',      // отменили продажу, ждавшую оплаты по QR
        'receipt_held',      // чек отложен
        'receipt_restored',  // отложенный чек вернули в кассу
        'held_deleted',      // отложенный чек удалили
    ];

    protected $fillable = [
        'uuid', 'user_id', 'sent_by', 'type', 'register', 'receipt_uid',
        'receipt_number', 'amount', 'items', 'occurred_at', 'ip',
    ];

    protected $casts = [
        'items'          => 'array',
        'amount'         => 'float',
        'receipt_number' => 'integer',
        'occurred_at'    => 'datetime',
    ];

    public function user()
    {
        // Уволенный (удалённый) сотрудник остаётся в журнале под своим именем
        return $this->belongsTo(User::class)->withTrashed();
    }
}
