<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\PushToken;
use App\Models\RolePermission;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Debts\DebtPaymentService;
use App\Services\Push\PushNotificationService;
use App\Support\Alerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

// Выплата по долгу → запись на странице «Уведомления» и push персоналу
class DebtPaidAlertTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{user:int, title:string, body:string, data:array}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Настоящая рассылка по ролям, но без обращения к Firebase
        $push = Mockery::mock(PushNotificationService::class, [null])->makePartial();
        $push->shouldReceive('isEnabled')->andReturn(true);
        $push->shouldReceive('sendToUser')->andReturnUsing(function (int $user, string $title, string $body, array $data = []) {
            $this->sent[] = compact('user', 'title', 'body', 'data');

            return 1;
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function debt(float $amount = 500): CustomerDebt
    {
        $customer = User::factory()->create(['role' => 'user', 'name' => 'Айбек']);
        PushToken::create(['user_id' => $customer->id, 'token' => 'customer-phone', 'platform' => 'android']);

        return CustomerDebt::create([
            'user_id' => $customer->id, 'total_amount' => $amount, 'paid_amount' => 0,
            'remaining_amount' => $amount, 'status' => 'active',
        ]);
    }

    public function test_cash_payment_raises_alert_and_notifies_staff_only()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermission::create(['role' => 'manager', 'permission' => 'alerts.manage']);
        $manager = User::factory()->create(['role' => 'manager']);
        User::factory()->create(['role' => 'cashier']);
        $debt = $this->debt();

        app(DebtPaymentService::class)->payCash($debt, 200, $admin->id);
        $this->app->terminate();

        $alert = SystemAlert::sole();
        $this->assertSame(Alerts::DEBT_PAID, $alert->type);
        $this->assertSame('Айбек: оплата долга 200 сом наличными. Остаток 300 сом.', $alert->message);
        $this->assertEqualsCanonicalizing([$admin->id, $manager->id], array_column($this->sent, 'user'));
        $this->assertSame('Оплата долга', $this->sent[0]['title']);
        $this->assertSame('/admin/alerts', $this->sent[0]['data']['url']);
    }

    public function test_full_qr_payment_is_reported_as_closed_debt()
    {
        User::factory()->create(['role' => 'admin']);
        $debt = $this->debt(150.5);
        $payment = new \App\Models\Payment(['customer_debt_id' => $debt->id, 'amount' => 150.5]);

        DB::transaction(fn () => app(DebtPaymentService::class)->settleQrPayment($payment));
        $this->app->terminate();

        $this->assertSame('Айбек: оплата долга 150,5 сом по QR. Долг погашен полностью.', SystemAlert::sole()->message);
        $this->assertCount(1, $this->sent);
    }

    public function test_rolled_back_payment_notifies_nobody()
    {
        User::factory()->create(['role' => 'admin']);
        $debt = $this->debt();

        try {
            DB::transaction(function () use ($debt) {
                app(DebtPaymentService::class)->payCash($debt, 100, null);
                throw new \RuntimeException('откат');
            });
        } catch (\RuntimeException $e) {
        }
        $this->app->terminate();

        $this->assertSame(0, SystemAlert::count());
        $this->assertSame([], $this->sent);
    }

    public function test_alert_created_by_api_payment_appears_in_the_alerts_list()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $debt = $this->debt();

        $this->actingAs($admin)->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 500])->assertOk();

        $this->actingAs($admin)->getJson('/api/alerts')
            ->assertOk()
            ->assertJsonPath('open_count', 1)
            ->assertJsonPath('data.0.type', Alerts::DEBT_PAID);
    }
}
