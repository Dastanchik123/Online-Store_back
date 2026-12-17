<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Из какой партии списана строка чека. stock_batch_id = null — продано без партии
class OrderItemBatch extends Model
{
    protected $fillable = ['order_item_id', 'stock_batch_id', 'quantity', 'returned_quantity', 'unit_cost'];

    protected $casts = [
        'quantity'          => 'decimal:3',
        'returned_quantity' => 'decimal:3',
        'unit_cost'         => 'decimal:4',
    ];

    public function batch()
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
