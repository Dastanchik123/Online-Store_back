<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosTerminal;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

// Вход кассира на зарегистрированной кассе: бейдж (кто) + PIN (подтверждение).
// Те же staff_pin_hash / badge_code_hash, что задаются в карточке сотрудника
// (ими же подтверждают действия на кассе самообслуживания). Сотрудника ищем
// только по бейджу: PIN уникален, и поиск по нему сделал бы бейдж лишним.
class PosStaffLoginController extends Controller
{
    // Неверных PIN на один бейдж до блокировки и сама блокировка, с
    public const MAX_ATTEMPTS = 5;
    public const LOCK_SECONDS = 900;

    // Вход действует одну смену; дальше — снова бейдж + PIN
    public const TOKEN_HOURS = 12;

    public function login(Request $request)
    {
        $terminal = PosTerminal::findActiveBySecret($request->header('X-Pos-Terminal'));
        if (! $terminal) {
            return response()->json(['message' => 'Касса не зарегистрирована. Обратитесь к администратору.'], 401);
        }

        $validated = $request->validate([
            'badge' => 'required|string|max:64',
            'pin'   => 'required|string|max:8',
        ]);

        $badgeHash  = User::staffCredentialHash($validated['badge']);
        $limiterKey = 'pos-badge-login:' . $badgeHash;

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($limiterKey) / 60);
            return response()->json([
                'message' => "Слишком много неверных попыток. Бейдж заблокирован на {$minutes} мин.",
            ], 429);
        }

        $user  = User::where('badge_code_hash', $badgeHash)->first();
        $pinOk = $user
            && $user->staff_pin_hash
            && hash_equals($user->staff_pin_hash, User::staffCredentialHash($validated['pin']));

        if (! $pinOk) {
            RateLimiter::hit($limiterKey, self::LOCK_SECONDS);
            // Не говорим, что именно не так: иначе бейджи можно проверять по одному
            return response()->json(['message' => 'Бейдж или PIN неверны.'], 422);
        }

        if (! $user->hasPermission('pos.access') && ! $user->hasPermission('cashier.access')) {
            return response()->json(['message' => 'У сотрудника нет доступа к кассе.'], 403);
        }

        RateLimiter::clear($limiterKey);

        // Один кассир на кассе: вход нового закрывает вход предыдущего
        PersonalAccessToken::where('name', $terminal->staffTokenName())->delete();

        // Срок проверяет AppServiceProvider (authenticateAccessTokensUsing) по created_at
        $expiresAt = Carbon::now()->addHours(self::TOKEN_HOURS);
        $token     = $user->createToken($terminal->staffTokenName())->plainTextToken;
        $terminal->update(['last_seen_at' => Carbon::now()]);

        return response()->json([
            'token'      => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'user'       => ['id' => $user->id, 'name' => $user->name],
            'terminal'   => ['id' => $terminal->id, 'name' => $terminal->name],
        ]);
    }
}
