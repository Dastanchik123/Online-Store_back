<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Firebase Cloud Messaging HTTP v1 без сторонних пакетов.
 *
 * Авторизация — сервисный аккаунт Firebase (JSON-ключ из консоли Firebase:
 * Настройки проекта → Сервисные аккаунты → «Создать закрытый ключ»).
 * Из него подписываем JWT (RS256) и меняем на OAuth-токен Google, который
 * кэшируем почти на час.
 */
class FcmClient
{
    // Токен устройства больше не действует — удалить из базы
    public const RESULT_INVALID_TOKEN = 'invalid_token';
    public const RESULT_SENT          = 'sent';

    // Канал уведомлений Android — тот же id создаёт приложение
    // (plugins/push.client.ts) и указывает AndroidManifest
    public const CHANNEL_ID = 'orders_v2';

    private array $account;

    public function __construct(string $credentialsPath)
    {
        $json = is_file($credentialsPath) ? json_decode((string) file_get_contents($credentialsPath), true) : null;

        if (! is_array($json) || empty($json['client_email']) || empty($json['private_key']) || empty($json['project_id'])) {
            throw new \RuntimeException("FCM: не прочитан ключ сервисного аккаунта Firebase ({$credentialsPath})");
        }

        $this->account = $json;
    }

    /**
     * @param array<string,string> $data  только строки (требование FCM)
     * @return string RESULT_SENT | RESULT_INVALID_TOKEN
     * @throws \RuntimeException при прочих ошибках FCM
     */
    public function send(string $token, string $title, string $body, array $data = []): string
    {
        $response = Http::timeout(10)
            ->withToken($this->accessToken())
            ->post("https://fcm.googleapis.com/v1/projects/{$this->account['project_id']}/messages:send", [
                'message' => [
                    'token'        => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data'         => array_map('strval', $data),
                    'android'      => [
                        'priority'     => 'high',
                        'notification' => ['channel_id' => self::CHANNEL_ID, 'sound' => 'default'],
                    ],
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                ],
            ]);

        if ($response->successful()) {
            return self::RESULT_SENT;
        }

        $status = $response->json('error.status');
        $code   = collect($response->json('error.details', []))->pluck('errorCode')->filter()->first();

        // Приложение удалено / токен устарел или чужой
        if ($response->status() === 404 || $code === 'UNREGISTERED'
            || ($status === 'INVALID_ARGUMENT' && $code === 'INVALID_ARGUMENT')) {
            return self::RESULT_INVALID_TOKEN;
        }

        throw new \RuntimeException("FCM: HTTP {$response->status()} " . ($response->json('error.message') ?: $response->body()));
    }

    private function accessToken(): string
    {
        $cacheKey = 'fcm_access_token_' . md5($this->account['client_email']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () {
            $now     = time();
            $header  = $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $payload = $this->b64(json_encode([
                'iss'   => $this->account['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud'   => 'https://oauth2.googleapis.com/token',
                'iat'   => $now,
                'exp'   => $now + 3600,
            ]));

            $signature = '';
            if (! openssl_sign("{$header}.{$payload}", $signature, $this->account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('FCM: не удалось подписать JWT ключом сервисного аккаунта');
            }

            $response = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => "{$header}.{$payload}." . $this->b64($signature),
            ]);

            $token = $response->json('access_token');
            if (! $token) {
                throw new \RuntimeException('FCM: Google не выдал access token — ' . $response->body());
            }

            return $token;
        });
    }

    private function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
