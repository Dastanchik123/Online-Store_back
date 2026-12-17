<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Партия товара для учёта себестоимости по ФИФО (см. FifoCostService)
class StockBatch extends Model
{
    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_OPENING  = 'opening';

    protected $fillable = [
        'product_id', 'purchase_item_id', 'source', 'received_at',
        'quantity', 'remaining', 'unit_cost', 'user_id',
    ];

    protected $casts = [
        'received_at' => 'datetime',
        'quantity'    => 'decimal:3',
        'remaining'   => 'decimal:3',
        'unit_cost'   => 'decimal:4',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function purchaseItem()
    {
        return $this->belongsTo(PurchaseItem::class);
    }
}
