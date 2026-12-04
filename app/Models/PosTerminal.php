<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Касса, на которой разрешён вход кассира бейджем + PIN (см. PosStaffLoginController)
class PosTerminal extends Model
{
    protected $fillable = [
        'name',
        'token_hash',
        'registered_by',
        'last_seen_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
        'revoked_at'   => 'datetime',
    ];

    // Имя токенов кассиров, вошедших на этой кассе: по нему старый вход
    // закрывается при смене кассира и при отзыве кассы
    public function staffTokenName(): string
    {
        return 'pos-badge:' . $this->id;
    }

    public static function findActiveBySecret(?string $secret): ?self
    {
        if (! $secret) {
            return null;
        }

        return static::where('token_hash', hash('sha256', $secret))
            ->whereNull('revoked_at')
            ->first();
    }
}
