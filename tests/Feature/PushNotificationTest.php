<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PushToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Push-уведомления о статусе заказа (FCM HTTP v1)
class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();

        // Настоящий RSA-ключ: FcmClient подписывает им JWT
        // На Windows OpenSSL без openssl.cnf не генерирует ключ — берём тот,
        // что лежит рядом с php.exe (extras/ssl), если OPENSSL_CONF не задан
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
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function enablePush(): void
    {
        config(['services.fcm.credentials' => $this->credentials]);
        $this->app->forgetInstance(\App\Services\Push\PushNotificationService::class);
    }

    private function customer(string $phone = '+996555123456'): User
    {
        return User::create(['name' => 'Айбек', 'phone' => $phone, 'role' => 'user', 'password' => bcrypt('x')]);
    }

    private function order(User $user, string $channel = 'online'): Order
    {
        $id = DB::table('orders')->insertGetId([
            'user_id' => $user->id, 'order_number' => 'ORD-PUSH' . (DB::table('orders')->count() + 1),
            'status' => 'pending', 'channel' => $channel,
            'subtotal' => 100, 'total' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Order::find($id);
    }

    private function fakeFcm(int $fcmStatus = 200, array $fcmBody = ['name' => 'projects/x/messages/1']): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*'    => Http::response($fcmBody, $fcmStatus),
        ]);
    }

    public function test_device_registers_token_and_it_moves_to_new_account_on_same_phone()
    {
        $a = $this->customer();
        $b = $this->customer('+996555000222');

        Sanctum::actingAs($a);
        $this->postJson('/api/push/token', ['token' => 'tok-1', 'platform' => 'android'])->assertOk();
        Sanctum::actingAs($b);
        $this->postJson('/api/push/token', ['token' => 'tok-1', 'platform' => 'android'])->assertOk();

        $this->assertSame(1, PushToken::count());
        $this->assertSame($b->id, PushToken::first()->user_id);

        $this->deleteJson('/api/push/token', ['token' => 'tok-1'])->assertOk();
        $this->assertSame(0, PushToken::count());
    }

    public function test_online_order_status_change_sends_push_after_response()
    {
        $this->enablePush();
        $this->fakeFcm();
        $user = $this->customer();
        PushToken::create(['user_id' => $user->id, 'token' => 'tok-1', 'platform' => 'android']);

        $order = $this->order($user);
        $order->update(['status' => 'shipped']);
        Http::assertNothingSent(); // ещё не отправлено — только после ответа
        $this->app->terminate();

        Http::assertSent(function (HttpRequest $r) {
            return str_contains($r->url(), 'fcm.googleapis.com/v1/projects/kurulush-test/messages:send')
                && $r['message']['token'] === 'tok-1'
                && $r['message']['notification']['title'] === 'Заказ в пути'
                && str_contains($r['message']['notification']['body'], 'ORD-PUSH1')
                && $r['message']['data']['status'] === 'shipped'
                && $r->hasHeader('Authorization', 'Bearer ya29.test');
        });
    }

    public function test_pos_sale_and_unchanged_status_do_not_send_push()
    {
        $this->enablePush();
        $this->fakeFcm();
        $user = $this->customer();
        PushToken::create(['user_id' => $user->id, 'token' => 'tok-1', 'platform' => 'android']);

        $this->order($user, 'pos')->update(['status' => 'delivered']);
        $online = $this->order($user);
        $online->update(['notes' => 'без смены статуса']);
        $this->app->terminate();

        Http::assertNothingSent();
    }

    public function test_dead_token_is_removed()
    {
        $this->enablePush();
        $this->fakeFcm(404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.',
            'details' => [['errorCode' => 'UNREGISTERED']]]]);
        $user = $this->customer();
        PushToken::create(['user_id' => $user->id, 'token' => 'dead', 'platform' => 'android']);

        $this->order($user)->update(['status' => 'processing']);
        $this->app->terminate();

        $this->assertSame(0, PushToken::count());
    }

    public function test_push_is_off_without_firebase_key()
    {
        config(['services.fcm.credentials' => null]);
        $this->app->forgetInstance(\App\Services\Push\PushNotificationService::class);
        Http::fake();
        $user = $this->customer();
        PushToken::create(['user_id' => $user->id, 'token' => 'tok-1', 'platform' => 'android']);

        $this->order($user)->update(['status' => 'shipped']);
        $this->app->terminate();

        Http::assertNothingSent();
    }
}
