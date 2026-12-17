<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\PhoneLoginService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const LOGIN_MAX_FAILS = 5;
    private const LOGIN_LOCK_SECONDS = 900;

    
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = User::create([
            'name'     => $validated['name'],
            'email'    => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user'       => $user,
            'token'      => $token,
            'token_type' => 'Bearer',
        ], 201);
    }

    
    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        // Блокировка подбора пароля: 5 неудач подряд для пары email + IP — вход закрыт на 15 минут.
        // Сверх этого /login ограничен throttle:5,1 по IP (routes/api.php), так что менять email
        // для обхода тоже нельзя быстрее 5 попыток в минуту.
        $lockKey = 'login-fail:' . mb_strtolower($request->email) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($lockKey, self::LOGIN_MAX_FAILS)) {
            $seconds = RateLimiter::availableIn($lockKey);

            return response()->json([
                'message'     => 'Слишком много неудачных попыток входа. Повторите через ' . ceil($seconds / 60) . ' мин.',
                'retry_after' => $seconds,
            ], 429)->header('Retry-After', $seconds);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($lockKey, self::LOGIN_LOCK_SECONDS);
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        RateLimiter::clear($lockKey);
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user'       => $user,
            'token'      => $token,
            'token_type' => 'Bearer',
        ]);
    }

    
    // Вход покупателя по номеру: шаг 1 — SMS с кодом
    public function sendPhoneCode(Request $request, PhoneLoginService $phoneLogin)
    {
        $request->validate(['phone' => 'required|string|max:32']);

        return response()->json($phoneLogin->sendCode($request->phone, $request->ip()));
    }

    // Шаг 2 — код из SMS. needs_name: новый покупатель, спросить имя
    public function verifyPhoneCode(Request $request, PhoneLoginService $phoneLogin)
    {
        $request->validate([
            'phone' => 'required|string|max:32',
            'code'  => 'required|string|max:8',
        ]);

        $result = $phoneLogin->verify($request->phone, $request->code);

        return response()->json([
            'user'       => $result['user'],
            'token'      => $result['token'],
            'token_type' => 'Bearer',
            'needs_name' => $result['needs_name'],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Successfully logged out']);
    }

    
    public function user(Request $request)
    {
        return response()->json($request->user());
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        // Email необязателен: покупатель может о нём не знать. Номер, по
        // которому он входит, меняется только через магазин
        $validated = $request->validate([
            'name'   => 'required|string|max:255',
            'email'  => 'sometimes|nullable|email|max:255|unique:users,email,' . $user->id,
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($request->hasFile('avatar')) {
            if ($user->avatar_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->avatar_path);
            }
            $validated['avatar_path'] = $request->file('avatar')->store('avatars', 'public');
            unset($validated['avatar']);
        }

        $user->update($validated);

        return response()->json([
            'message' => 'Профиль обновлен',
            'user'    => $user,
        ]);
    }

    // Непогашенные долги покупателя для профиля. Отменённые долги не
    // показываем (по ним ничего не должны), состав заказа с товарами — тоже:
    // в товарах есть закупочная цена
    public function myDebts(Request $request)
    {
        $debts = $request->user()->debts()
            ->whereIn('status', ['active', 'partial'])
            ->with(['payments', 'order:id,order_number'])
            ->latest()
            ->get();

        return response()->json($debts);
    }
}
