<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DebtPayment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'customer_debt_id',
        'amount',
        'payment_method',
        'received_by',
        'operation_id',
        'debt_total',
        'remaining_after',
        'client_remaining_after',
    ];

    // Кто принял деньги — всегда подгружаем для истории оплат
    protected $with = ['receiver'];

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by')->withTrashed()->select(['id', 'name']);
    }

    public function deletedByUser()
    {
        return $this->belongsTo(User::class, 'deleted_by')->withTrashed()->select(['id', 'name']);
    }

    public function debt()
    {
        return $this->belongsTo(CustomerDebt::class, 'customer_debt_id');
    }
}
