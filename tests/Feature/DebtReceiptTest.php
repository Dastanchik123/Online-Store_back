<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Contracts\SmsSender;
use App\Models\CustomerDebt;
use App\Models\DebtPayment;
use App\Models\User;
use App\Services\Sms\LogSmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Квитанция об оплате долга: сколько было, сколько внесли, сколько осталось
class DebtReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SmsSender::class, new LogSmsSender());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'name' => 'Кассир Айбек']));
        $this->client = User::factory()->create(['role' => 'user', 'name' => 'Байжан', 'phone' => '0708828283']);
    }

    private function debt(float $total, float $paid = 0): CustomerDebt
    {
        $orderId = DB::table('orders')->insertGetId([
            'user_id' => $this->client->id, 'order_number' => 'ORD-' . random_int(100000, 999999),
            'status' => 'delivered', 'payment_status' => 'pending', 'subtotal' => $total, 'total' => $total,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return CustomerDebt::create([
            'user_id' => $this->client->id, 'order_id' => $orderId, 'total_amount' => $total, 'paid_amount' => $paid,
            'remaining_amount' => $total - $paid, 'status' => $paid > 0 ? 'partial' : 'active',
        ]);
    }

    private function receipt(int $paymentId): array
    {
        return $this->getJson("/api/accounting/debts/payments/{$paymentId}/receipt")->assertOk()->json();
    }

    public function test_receipt_keeps_the_figures_of_that_payment()
    {
        $debt = $this->debt(1000, 200);   // 200 — первый взнос на кассе
        $this->debt(500);

        $first = $this->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 300])
            ->assertOk()->json('receipt_payment_id');
        $this->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 100])->assertOk();

        $receipt = $this->receipt($first);
        $this->assertSame('Байжан', $receipt['customer']['name']);
        $this->assertSame('Кассир Айбек', $receipt['cashier_name']);
        $this->assertSame('cash', $receipt['method']);
        $this->assertEquals(300, $receipt['paid_total']);
        $this->assertCount(1, $receipt['lines']);
        $this->assertEquals(1000, $receipt['lines'][0]['debt_total']);
        $this->assertEquals(200, $receipt['lines'][0]['paid_before']);
        $this->assertEquals(500, $receipt['lines'][0]['remaining']);
        // Общий долг клиента на тот момент: 500 по этому заказу и 500 по другому
        $this->assertEquals(1000, $receipt['client_remaining']);
        $this->assertFalse($receipt['client_remaining_is_current']);
    }

    public function test_one_receipt_for_a_client_payment_over_several_debts()
    {
        $this->debt(400);
        $this->debt(600);

        $id = $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 700])
            ->assertOk()->json('receipt_payment_id');

        $receipt = $this->receipt($id);
        $this->assertEquals(700, $receipt['paid_total']);
        $this->assertEquals([0, 300], array_column($receipt['lines'], 'remaining'));
        $this->assertEquals(300, $receipt['client_remaining']);
        // По второй выплате той же оплаты — та же квитанция
        $this->assertSame($receipt, $this->receipt(DebtPayment::max('id')));
    }

    public function test_qr_payment_gets_a_receipt_after_the_bank_confirms()
    {
        $provider = new FakePaymentProvider();
        $this->app->instance(PaymentProviderInterface::class, $provider);
        $debt = $this->debt(400);

        $qr = $this->postJson("/api/accounting/debts/{$debt->id}/qr", ['amount' => 400])->assertCreated();
        $this->assertNull($qr->json('receipt_payment_id'));

        app(\App\Services\Payments\PaymentSettlementService::class)
            ->settleCommitted(\App\Models\Payment::findOrFail($qr->json('id'))->transaction_id);

        $id = $this->getJson('/api/accounting/debts/qr/' . $qr->json('id'))->json('receipt_payment_id');
        $receipt = $this->receipt($id);
        $this->assertSame('qr', $receipt['method']);
        $this->assertNull($receipt['cashier_name']);
        $this->assertEquals(400, $receipt['paid_total']);
        $this->assertEquals(0, $receipt['client_remaining']);
    }

    public function test_old_payment_without_saved_figures_is_still_printable()
    {
        $debt = $this->debt(1000);
        foreach ([300, 100] as $amount) {
            $this->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => $amount])->assertOk();
        }
        DebtPayment::query()->update([
            'operation_id' => null, 'debt_total' => null, 'remaining_after' => null, 'client_remaining_after' => null,
        ]);

        $receipt = $this->receipt(DebtPayment::min('id'));
        $this->assertEquals(0, $receipt['lines'][0]['paid_before']);
        $this->assertEquals(700, $receipt['lines'][0]['remaining']);
        $this->assertTrue($receipt['client_remaining_is_current']);
    }

    public function test_receipt_needs_debt_permission()
    {
        $debt = $this->debt(100);
        $id = $this->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 10])->json('receipt_payment_id');

        Sanctum::actingAs($this->client);
        $this->getJson("/api/accounting/debts/payments/{$id}/receipt")->assertForbidden();
    }
}
