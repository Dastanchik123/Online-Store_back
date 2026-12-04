<?php

namespace App\Services\Push;

use App\Models\Order;
use App\Models\PushToken;
use App\Models\RolePermission;
use App\Models\SystemAlert;
use App\Models\User;
use App\Support\Alerts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Push-уведомления в мобильное приложение: покупателю — о статусе заказа,
 * персоналу — о событиях со страницы «Уведомления».
 *
 * Пока не задан FIREBASE_CREDENTIALS (путь к JSON-ключу сервисного аккаунта),
 * сервис ничего не отправляет — сайт и касса работают как раньше.
 * Ошибка доставки никогда не ломает смену статуса заказа: только лог.
 */
class PushNotificationService
{
    private const ORDER_STATUS_TEXT = [
        'processing' => ['Заказ принят', 'Заказ :n принят и собирается.'],
        'shipped'    => ['Заказ в пути', 'Заказ :n передан в доставку.'],
        'delivered'  => ['Заказ получен', 'Заказ :n доставлен. Спасибо за покупку!'],
        'cancelled'  => ['Заказ отменён', 'Заказ :n отменён.'],
        'refunded'   => ['Возврат оформлен', 'По заказу :n оформлен возврат.'],
    ];

    public function __construct(private ?FcmClient $fcm)
    {
    }

    public function isEnabled(): bool
    {
        return $this->fcm !== null;
    }

    public function notifyOrderStatus(Order $order): void
    {
        $text = self::ORDER_STATUS_TEXT[$order->status] ?? null;
        if (! $text || ! $order->user_id) {
            return;
        }

        [$title, $body] = $text;

        $this->sendToUser($order->user_id, $title, str_replace(':n', $order->order_number, $body), [
            'type'     => 'order_status',
            'order_id' => (string) ($order->uuid ?? $order->id),
            'status'   => (string) $order->status,
            'url'      => '/profile/orders/' . ($order->uuid ?? $order->id),
        ]);
    }

    private const ALERT_TITLES = [
        Alerts::DEBT_PAID               => 'Оплата долга',
        Alerts::PAYMENT_NEEDS_REFUND    => 'Нужно вернуть деньги',
        Alerts::PAYMENT_AMOUNT_MISMATCH => 'Сумма оплаты не совпала',
        Alerts::PAYMENT_UNKNOWN         => 'Неизвестная оплата',
        Alerts::NEGATIVE_STOCK          => 'Минус по остатку',
    ];

    // Получают те, кто видит страницу «Уведомления»: администраторы и роли с
    // правом alerts.manage. Роль user (покупатель) исключена всегда — маршрут
    // /alerts закрыт для неё middleware staff, даже если право ей выдали.
    // Удалённых сотрудников отсекает SoftDeletes.
    public function staffAlertRecipients(): Collection
    {
        $roles = RolePermission::where('permission', 'alerts.manage')->pluck('role')
            ->push('admin')->unique()
            ->reject(fn ($role) => $role === 'user')
            ->values();

        return User::whereIn('role', $roles)->orderBy('id')->get();
    }

    public function notifyStaffAlert(SystemAlert $alert): void
    {
        $recipients = $this->staffAlertRecipients();
        $sent       = 0;

        foreach ($recipients as $user) {
            $sent += $this->sendToUser($user->id, self::ALERT_TITLES[$alert->type] ?? 'Уведомление', $alert->message, [
                'type'       => 'system_alert',
                'alert_type' => (string) $alert->type,
                'url'        => '/admin/alerts',
            ]);
        }

        // По этой строке в логе видно, дошло ли дело до отправки: 0 устройств —
        // никто из получателей не вошёл в приложение и не разрешил уведомления
        Log::info('Push: уведомление персоналу', [
            'alert_id'   => $alert->id,
            'recipients' => $recipients->count(),
            'sent'       => $sent,
        ]);
    }

    /** @param array<string,string> $data */
    public function sendToUser(int $userId, string $title, string $body, array $data = []): int
    {
        if (! $this->fcm) {
            return 0;
        }

        $sent = 0;
        foreach (PushToken::where('user_id', $userId)->get() as $token) {
            try {
                $result = $this->fcm->send($token->token, $title, $body, $data);
                if ($result === FcmClient::RESULT_INVALID_TOKEN) {
                    $token->delete();
                    continue;
                }
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Push: не доставлено — ' . $e->getMessage(), ['user_id' => $userId, 'token_id' => $token->id]);
            }
        }

        return $sent;
    }

    // Сессии пользователя закрыты (смена пароля) — его телефоны больше ничего не
    // получают, пока в приложении не войдут заново. Смену пароля не ломает.
    public function forgetUserDevices(int $userId): void
    {
        try {
            PushToken::where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            Log::warning('Push: не удалось отвязать устройства — ' . $e->getMessage(), ['user_id' => $userId]);
        }
    }

    public function registerToken(User $user, string $token, string $platform): PushToken
    {
        // Токен — это устройство: вход другим аккаунтом на том же телефоне
        // переносит уведомления на него
        return PushToken::updateOrCreate(
            ['token' => $token],
            ['user_id' => $user->id, 'platform' => $platform, 'last_seen_at' => now()],
        );
    }
}
