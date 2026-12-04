<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushToken;
use App\Services\Push\PushNotificationService;
use Illuminate\Http\Request;

// Регистрация FCM-токена устройства мобильного приложения
class PushTokenController extends Controller
{
    public function store(Request $request, PushNotificationService $push)
    {
        $data = $request->validate([
            'token'    => 'required|string|max:512',
            'platform' => 'nullable|in:android,ios',
        ]);

        $push->registerToken($request->user(), $data['token'], $data['platform'] ?? 'android');

        return response()->json(['ok' => true, 'push_enabled' => $push->isEnabled()]);
    }

    // При выходе из аккаунта — устройство больше не получает уведомления
    public function destroy(Request $request)
    {
        $data = $request->validate(['token' => 'required|string|max:512']);

        PushToken::where('token', $data['token'])->where('user_id', $request->user()->id)->delete();

        return response()->json(['ok' => true]);
    }
}
