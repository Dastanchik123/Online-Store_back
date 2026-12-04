<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDocument extends Model
{
    public const TYPE_WRITE_OFF = 'write_off';
    public const TYPE_RECEIPT   = 'receipt';

    protected $fillable = ['type', 'user_id', 'inventory_count_id', 'notes'];

    public function items()
    {
        return $this->hasMany(StockDocumentItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
