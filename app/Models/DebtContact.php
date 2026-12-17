<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DebtContact extends Model
{
    public const TYPES    = ['call', 'sms', 'push', 'whatsapp', 'visit', 'note'];
    public const OUTCOMES = ['reached', 'no_answer', 'promised', 'refused', 'wrong_number'];

    protected $fillable = [
        'customer_debt_id',
        'user_id',
        'type',
        'outcome',
        'note',
        'promise_date',
        'promise_amount',
    ];

    protected $casts = [
        'promise_date'   => 'date:Y-m-d',
        'promise_amount' => 'decimal:2',
    ];

    public function debt()
    {
        return $this->belongsTo(CustomerDebt::class, 'customer_debt_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
