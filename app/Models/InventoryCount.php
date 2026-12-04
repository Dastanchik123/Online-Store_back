<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryCount extends Model
{
    public const STATUS_DRAFT   = 'draft';
    public const STATUS_APPLIED = 'applied';

    protected $fillable = ['user_id', 'status', 'applied_at'];

    protected $casts = [
        'applied_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(InventoryCountItem::class);
    }
}
