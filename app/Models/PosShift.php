<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Кассовая смена: от открытия ящика до Z-отчёта. Деньги смены — заказы
 * кассы (orders.pos_shift_id), наличные операции учёта
 * (financial_transactions.pos_shift_id), внесения и изъятия.
 */
class PosShift extends Model
{
    protected $fillable = [
        'register_key', 'open_register_key', 'register', 'terminal_id',
        'opened_by', 'closed_by', 'opened_at', 'closed_at', 'opening_cash',
        'expected_cash', 'counted_cash', 'cash_difference', 'z_report',
    ];

    protected $casts = [
        'opened_at'       => 'datetime',
        'closed_at'       => 'datetime',
        'opening_cash'    => 'float',
        'expected_cash'   => 'float',
        'counted_cash'    => 'float',
        'cash_difference' => 'float',
        'z_report'        => 'array',
    ];

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('closed_at');
    }

    public function openedBy()
    {
        return $this->belongsTo(User::class, 'opened_by')->withTrashed();
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function terminal()
    {
        return $this->belongsTo(PosTerminal::class);
    }

    public function cashOperations()
    {
        return $this->hasMany(PosCashOperation::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
