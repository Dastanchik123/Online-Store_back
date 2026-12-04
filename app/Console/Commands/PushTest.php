<?php

namespace App\Console\Commands;

use App\Models\PushToken;
use App\Models\User;
use App\Services\Push\PushNotificationService;
use App\Support\Phone;
use Illuminate\Console\Command;

// Тестовое push-уведомление:
//   php artisan push:test 0700000001        — покупателю по номеру
//   php artisan push:test --staff           — всем получателям «Уведомлений»
//   php artisan push:test --staff --dry-run — только показать получателей и их телефоны
class PushTest extends Command
{
    protected $signature = 'push:test
        {phone? : номер покупателя, вошедшего в мобильное приложение}
        {--staff : всем, кто получает уведомления страницы «Уведомления»}
        {--dry-run : вместе с --staff: показать получателей, ничего не отправляя}';

    protected $description = 'Отправить тестовое push-уведомление покупателю или персоналу';

    public function handle(PushNotificationService $push): int
    {
        if ($this->option('staff')) {
            return $this->testStaff($push, (bool) $this->option('dry-run'));
        }

        if ($this->option('dry-run') || ! $this->argument('phone')) {
            $this->error('Укажите номер покупателя или --staff (--dry-run работает только с --staff)');

            return self::FAILURE;
        }

        if (! $push->isEnabled()) {
            $this->error('Push выключен: задайте FIREBASE_CREDENTIALS в .env');

            return self::FAILURE;
        }

        $phone = Phone::normalize($this->argument('phone'));
        $user  = $phone ? User::where('phone', $phone)->first() : null;
        if (! $user) {
            $this->error('Покупатель с таким номером не найден');

            return self::FAILURE;
        }

        $devices = PushToken::where('user_id', $user->id)->count();
        if ($devices === 0) {
            $this->warn('У покупателя нет зарегистрированных устройств: войдите в приложение и разрешите уведомления.');

            return self::FAILURE;
        }

        $sent = $push->sendToUser($user->id, 'Проверка уведомлений', 'Push-уведомления работают 🎉', [
            'type' => 'test',
            'url'  => '/profile/orders',
        ]);

        $this->info("Отправлено на {$sent} из {$devices} устройств");

        return $sent > 0 ? self::SUCCESS : self::FAILURE;
    }

    private function testStaff(PushNotificationService $push, bool $dryRun): int
    {
        if (! $dryRun && ! $push->isEnabled()) {
            $this->error('Push выключен: задайте FIREBASE_CREDENTIALS в .env');

            return self::FAILURE;
        }

        $this->line('Push ' . ($push->isEnabled() ? 'включён' : 'ВЫКЛЮЧЕН: задайте FIREBASE_CREDENTIALS в .env'));

        $rows      = [];
        $devices   = 0;
        $delivered = 0;
        foreach ($push->staffAlertRecipients() as $user) {
            $count    = PushToken::where('user_id', $user->id)->count();
            $devices += $count;

            $sent = $dryRun ? null : $push->sendToUser($user->id, 'Проверка уведомлений', 'Push-уведомления персоналу работают', [
                'type' => 'test',
                'url'  => '/admin/alerts',
            ]);
            $delivered += (int) $sent;

            $rows[] = [$user->name, $user->email ?: $user->phone, $user->role, $count, $sent ?? '—'];
        }

        $this->table(['Сотрудник', 'Вход', 'Роль', 'Телефонов', 'Отправлено'], $rows);

        if ($devices === 0) {
            $this->warn('Ни один получатель не зарегистрировал телефон: войдите в приложении через «Вход для сотрудников» и разрешите уведомления.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info("Телефонов: {$devices}. Ничего не отправлено.");

            return self::SUCCESS;
        }

        $this->info("Отправлено на {$delivered} из {$devices} устройств");

        return $delivered > 0 ? self::SUCCESS : self::FAILURE;
    }
}
