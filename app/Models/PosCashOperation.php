<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Внесение или изъятие наличных из ящика в течение смены. */
class PosCashOperation extends Model
{
    public const DEPOSIT    = 'deposit';
    public const WITHDRAWAL = 'withdrawal';

    protected $fillable = ['pos_shift_id', 'user_id', 'type', 'amount', 'comment'];

    protected $casts = [
        'amount' => 'float',
    ];

    public function shift()
    {
        return $this->belongsTo(PosShift::class, 'pos_shift_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
