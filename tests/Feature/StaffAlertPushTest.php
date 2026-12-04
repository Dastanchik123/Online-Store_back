<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\PushToken;
use App\Models\RolePermission;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Push\PushNotificationService;
use App\Support\Alerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Push персоналу по странице «Уведомления»: кто получает, что уходит в FCM и
// что сбой доставки не ломает оплату. Настоящая служба и FcmClient, подменён
// только HTTP — в Firebase ничего не отправляется
class StaffAlertPushTest extends TestCase
{
    use RefreshDatabase;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();

        // Настоящий RSA-ключ: FcmClient подписывает им JWT. На Windows OpenSSL
        // без openssl.cnf ключ не генерирует — берём тот, что рядом с php.exe
        $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cnf  = getenv('OPENSSL_CONF') ?: dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
        if (is_file($cnf)) {
            $opts['config'] = $cnf;
        }
        $key = openssl_pkey_new($opts);
        openssl_pkey_export($key, $pem, null, is_file($cnf) ? ['config' => $cnf] : []);
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm') . '.json';
        file_put_contents($this->credentials, json_encode([
            'project_id'   => 'kurulush-test',
            'client_email' => 'push@kurulush-test.iam.gserviceaccount.com',
            'private_key'  => $pem,
        ]));
        Cache::flush();
        $this->usePush($this->credentials);
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function usePush(?string $credentials): void
    {
        config(['services.fcm.credentials' => $credentials]);
        $this->app->forgetInstance(PushNotificationService::class);
    }

    private function fakeFcm(int $status = 200, array $body = ['name' => 'projects/x/messages/1']): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*'    => Http::response($body, $status),
        ]);
    }

    // Пользователь с телефоном; токен устройства = его имя
    private function withPhone(string $role, string $token): User
    {
        $user = User::factory()->create(['role' => $role]);
        PushToken::create(['user_id' => $user->id, 'token' => $token, 'platform' => 'android']);

        return $user;
    }

    /** @return string[] токены устройств, на которые ушёл запрос в FCM */
    private function pushedTokens(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'fcm.googleapis.com'))
            ->map(fn (array $pair) => $pair[0]['message']['token'])
            ->values()->all();
    }

    private function debt(float $amount = 500): CustomerDebt
    {
        $customer = $this->withPhone('user', 'debtor-phone');

        return CustomerDebt::create([
            'user_id' => $customer->id, 'total_amount' => $amount, 'paid_amount' => 0,
            'remaining_amount' => $amount, 'status' => 'active',
        ]);
    }

    public function test_only_staff_with_access_to_the_alerts_page_receive_push()
    {
        $this->fakeFcm();
        RolePermission::create(['role' => 'manager', 'permission' => 'alerts.manage']);
        // Право, выданное роли покупателя, страницу не открывает — и push не даёт
        RolePermission::create(['role' => 'user', 'permission' => 'alerts.manage']);
        RolePermission::create(['role' => 'cashier', 'permission' => 'orders.view']);

        $admin = $this->withPhone('admin', 'admin-phone');
        PushToken::create(['user_id' => $admin->id, 'token' => 'admin-tablet', 'platform' => 'android']);
        $this->withPhone('manager', 'manager-phone');
        $this->withPhone('cashier', 'cashier-phone');
        $this->withPhone('user', 'customer-phone');
        $this->withPhone('admin', 'fired-admin-phone')->delete();

        Alerts::raise(Alerts::NEGATIVE_STOCK, 'Остаток ушёл в минус');
        $this->app->terminate();

        $this->assertEqualsCanonicalizing(['admin-phone', 'admin-tablet', 'manager-phone'], $this->pushedTokens());
    }

    public function test_recipients_match_who_can_open_the_alerts_api()
    {
        RolePermission::create(['role' => 'manager', 'permission' => 'alerts.manage']);
        RolePermission::create(['role' => 'user', 'permission' => 'alerts.manage']);
        $users = collect(['admin', 'manager', 'cashier', 'purchaser', 'user'])
            ->map(fn (string $role) => User::factory()->create(['role' => $role]));

        $canOpen = $users->filter(
            fn (User $u) => $this->actingAs($u)->getJson('/api/alerts')->status() === 200
        )->pluck('id')->all();

        $this->assertEqualsCanonicalizing(
            $canOpen,
            app(PushNotificationService::class)->staffAlertRecipients()->pluck('id')->all()
        );
    }

    public function test_every_alert_type_is_pushed_after_response_and_opens_the_alerts_page()
    {
        $this->fakeFcm();
        $this->withPhone('admin', 'admin-phone');

        $titles = [
            Alerts::DEBT_PAID               => 'Оплата долга',
            Alerts::PAYMENT_NEEDS_REFUND    => 'Нужно вернуть деньги',
            Alerts::PAYMENT_AMOUNT_MISMATCH => 'Сумма оплаты не совпала',
            Alerts::PAYMENT_UNKNOWN         => 'Неизвестная оплата',
            Alerts::NEGATIVE_STOCK          => 'Минус по остатку',
        ];
        // Новый тип без заголовка здесь не останется незамеченным
        $this->assertEqualsCanonicalizing(
            array_values((new \ReflectionClass(Alerts::class))->getConstants()),
            array_keys($titles)
        );

        foreach (array_keys($titles) as $type) {
            Alerts::raise($type, "Текст: {$type}");
        }
        Http::assertNothingSent(); // только после ответа сервера
        $this->app->terminate();

        foreach ($titles as $type => $title) {
            Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'fcm.googleapis.com')
                && $r['message']['notification'] === ['title' => $title, 'body' => "Текст: {$type}"]
                && $r['message']['data'] === ['type' => 'system_alert', 'alert_type' => $type, 'url' => '/admin/alerts']
                && $r['message']['android']['notification']['channel_id'] === 'orders_v2');
        }
        $this->assertCount(count($titles), $this->pushedTokens());
    }

    public function test_fcm_error_does_not_break_debt_payment()
    {
        $this->fakeFcm(500, ['error' => ['status' => 'INTERNAL', 'message' => 'boom']]);
        $admin = $this->withPhone('admin', 'admin-phone');
        $debt  = $this->debt();

        $this->actingAs($admin)->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 200])->assertOk();
        $this->app->terminate();

        $this->assertEquals(300, (float) $debt->fresh()->remaining_amount);
        $this->assertSame(1, SystemAlert::count());
        $this->assertContains('admin-phone', $this->pushedTokens());
        // Временная ошибка — телефон не отвязываем
        $this->assertDatabaseHas('push_tokens', ['token' => 'admin-phone']);
    }

    public function test_unreachable_google_does_not_break_debt_payment()
    {
        Http::fake(function () {
            throw new ConnectionException('нет сети');
        });
        $admin = $this->withPhone('admin', 'admin-phone');
        $debt  = $this->debt();

        $this->actingAs($admin)->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 500])->assertOk();
        $this->app->terminate();

        $this->assertSame('paid', $debt->fresh()->status);
        $this->assertSame(1, SystemAlert::count());
    }

    // Например, на сервере не выполнили миграцию push_tokens
    public function test_database_failure_while_sending_does_not_escape()
    {
        $this->fakeFcm();
        User::factory()->create(['role' => 'admin']);
        $debt = $this->debt();
        $laterCallbackRan = false;

        app(\App\Services\Debts\DebtPaymentService::class)->payCash($debt, 100, null);
        $this->app->terminating(function () use (&$laterCallbackRan) {
            $laterCallbackRan = true;
        });
        Schema::drop('push_tokens');
        $this->app->terminate();

        $this->assertTrue($laterCallbackRan);
        $this->assertEquals(400, (float) $debt->fresh()->remaining_amount);
        Http::assertNothingSent();
    }

    public function test_nothing_is_sent_without_firebase_key()
    {
        $this->usePush(null);
        Http::fake();
        $this->withPhone('admin', 'admin-phone');

        Alerts::raise(Alerts::NEGATIVE_STOCK, 'Остаток ушёл в минус');
        $this->app->terminate();

        Http::assertNothingSent();
        $this->assertSame(1, SystemAlert::count());
    }

    public function test_password_change_by_admin_unlinks_that_users_phones()
    {
        $admin   = $this->withPhone('admin', 'admin-phone');
        $manager = $this->withPhone('manager', 'manager-phone');
        $manager->createToken('phone');

        $this->actingAs($admin)->putJson("/api/users/{$manager->id}", ['name' => 'Без смены пароля'])->assertOk();
        $this->assertDatabaseHas('push_tokens', ['token' => 'manager-phone']);

        // Настоящий вход по токену: контроллер смотрит на текущий токен админа
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('web')->plainTextToken)
            ->putJson("/api/users/{$manager->id}", ['password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
            ->assertOk();

        $this->assertDatabaseMissing('push_tokens', ['token' => 'manager-phone']);
        $this->assertDatabaseHas('push_tokens', ['token' => 'admin-phone']);
    }

    public function test_password_reset_by_link_unlinks_phones()
    {
        $staff = $this->withPhone('manager', 'manager-phone');

        $this->postJson('/api/reset-password', [
            'email'                 => $staff->email,
            'token'                 => Password::createToken($staff),
            'password'              => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertOk();

        $this->assertDatabaseMissing('push_tokens', ['token' => 'manager-phone']);
    }

    public function test_staff_test_command_dry_run_sends_nothing_and_real_run_targets_staff_only()
    {
        $this->fakeFcm();
        $this->withPhone('admin', 'admin-phone');
        $this->withPhone('user', 'customer-phone');

        $this->assertSame(0, Artisan::call('push:test', ['--staff' => true, '--dry-run' => true]));
        Http::assertNothingSent();

        $this->assertSame(0, Artisan::call('push:test', ['--staff' => true]));
        $this->assertSame(['admin-phone'], $this->pushedTokens());
    }
}
