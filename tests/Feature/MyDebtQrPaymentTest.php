<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Models\CustomerDebt;
use App\Models\DebtPayment;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\GoPayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Покупатель гасит свой долг по QR из профиля: только свой долг, не больше
// остатка, списание — по подтверждению банка и ровно один раз на платёж.
class MyDebtQrPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test-webhook-secret';

    private FakePaymentProvider $provider;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakePaymentProvider();
        $this->app->instance(PaymentProviderInterface::class, $this->provider);
        config(['services.gopay.webhook_secret' => self::WEBHOOK_SECRET]);

        $this->customer = User::factory()->create(['role' => 'user']);
    }

    private function debt(float $amount = 800, ?User $owner = null, array $attrs = []): CustomerDebt
    {
        $owner ??= $this->customer;
        $number = 'ORD-' . random_int(100000, 999999);

        $orderId = DB::table('orders')->insertGetId([
            'user_id' => $owner->id, 'order_number' => $number, 'status' => 'delivered',
            'payment_status' => 'pending', 'subtotal' => $amount, 'total' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return CustomerDebt::create($attrs + [
            'user_id' => $owner->id, 'order_id' => $orderId, 'total_amount' => $amount,
            'paid_amount' => 0, 'remaining_amount' => $amount, 'status' => 'active',
        ]);
    }

    private function createQr(CustomerDebt $debt, $amount, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->customer)->postJson("/api/my-debts/{$debt->id}/qr", ['amount' => $amount]);
    }

    private function commit(int $paymentId, string $amount)
    {
        $body  = json_encode(['event' => 'payment.committed', 'data' => ['payment_id' => 'fake-' . $paymentId, 'status' => 'COMMITTED', 'amount' => $amount]]);
        $nonce = 'n' . random_int(1000, 9999);

        return $this->call('POST', '/api/self-service/gopay/webhook', [], [], [], [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_GOPAY_NONCE'     => $nonce,
            'HTTP_GOPAY_SIGNATURE' => GoPayClient::sign(self::WEBHOOK_SECRET, $nonce, $body),
        ], $body);
    }

    private function assertUntouched(CustomerDebt $debt, float $remaining = 800): void
    {
        $this->assertEquals($remaining, (float) $debt->fresh()->remaining_amount);
        $this->assertSame(0, DebtPayment::count());
        $this->assertSame(0, FinancialTransaction::where('category', 'debt_payment')->count());
    }

    public function test_debt_is_reduced_only_after_bank_confirmation()
    {
        $debt = $this->debt();

        $qr = $this->createQr($debt, 300)->assertStatus(201)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('amount', 300)
            ->assertJsonStructure(['id', 'qr_value', 'checkout_url', 'expires_at', 'debt' => ['id', 'status', 'remaining_amount']])
            ->json();

        // Ни выпуск QR, ни опрос, ни проверка у банка без оплаты долг не меняют
        $this->getJson("/api/my-debts/qr/{$qr['id']}")->assertOk()->assertJsonPath('status', 'pending');
        $this->provider->status = PaymentProviderInterface::STATUS_OPEN;
        $this->postJson("/api/my-debts/qr/{$qr['id']}/check")->assertOk()->assertJsonPath('status', 'pending');
        $this->assertUntouched($debt);

        $this->commit($qr['id'], '300.00')->assertOk();

        $debt->refresh();
        $this->assertEquals(500, (float) $debt->remaining_amount);
        $this->assertEquals(300, (float) $debt->paid_amount);
        $this->assertSame('partial', $debt->status);
        $this->assertSame('partial', $debt->order->payment_status);
        $this->actingAs($this->customer)->getJson("/api/my-debts/qr/{$qr['id']}")
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('debt.status', 'partial');
    }

    public function test_full_amount_closes_debt_and_it_leaves_profile()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 800)->assertStatus(201)->json('id');
        $this->actingAs($this->customer)->getJson('/api/my-debts')->assertJsonCount(1);

        $this->commit($id, '800.00')->assertOk();

        $this->assertSame('paid', $debt->fresh()->status);
        $this->assertEquals(0, (float) $debt->fresh()->remaining_amount);
        $this->assertSame('paid', $debt->order->fresh()->payment_status);
        $this->actingAs($this->customer)->getJson('/api/my-debts')->assertJsonCount(0);
    }

    public function test_repeated_webhook_and_check_reduce_debt_once()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 300)->json('id');

        $this->commit($id, '300.00')->assertOk();
        $this->commit($id, '300.00')->assertOk();
        $this->provider->status = PaymentProviderInterface::STATUS_PAID;
        $this->actingAs($this->customer)->postJson("/api/my-debts/qr/{$id}/check")->assertOk();
        $this->commit($id, '300.00')->assertOk();

        $this->assertEquals(500, (float) $debt->fresh()->remaining_amount);
        $this->assertSame(1, DebtPayment::count());
        $this->assertSame(1, FinancialTransaction::where('category', 'debt_payment')->count());
    }

    public function test_customer_pays_part_of_total_debt_by_qr_and_it_goes_to_oldest_orders()
    {
        $d1 = $this->debt(400);
        $d2 = $this->debt(600);
        $d3 = $this->debt(800);

        $res = $this->actingAs($this->customer)->postJson('/api/my-debts/qr', ['amount' => 600])->assertCreated();
        $id = $res->json('id');

        $this->commit($id, '600.00')->assertOk();

        $this->assertSame('paid', $d1->fresh()->status);
        $this->assertEquals(400, $d2->fresh()->remaining_amount);
        $this->assertSame('active', $d3->fresh()->status);
    }

    public function test_customer_cannot_pay_more_than_total_or_for_someone_else()
    {
        $this->debt(400);
        $this->debt(600);
        $other = User::factory()->create(['role' => 'user']);
        $otherDebt = $this->debt(900, $other);

        $this->actingAs($this->customer)->postJson('/api/my-debts/qr', ['amount' => 1001])->assertStatus(422);

        // Платёж привязан только к долгам самого покупателя
        $id = $this->actingAs($this->customer)->postJson('/api/my-debts/qr', ['amount' => 1000])->json('id');

        $this->assertEquals(900, $otherDebt->fresh()->remaining_amount);
        $this->actingAs($other)->getJson("/api/my-debts/qr/{$id}")->assertNotFound();
    }

    public function test_check_settles_when_webhook_is_late()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 800)->json('id');
        $this->provider->status = PaymentProviderInterface::STATUS_PAID;

        $this->actingAs($this->customer)->postJson("/api/my-debts/qr/{$id}/check")
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('debt.status', 'paid');

        $this->assertSame(1, DebtPayment::count());
    }

    public function test_webhook_with_other_amount_does_not_reduce_debt()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 800)->json('id');

        $this->commit($id, '1.00')->assertOk();

        $this->assertUntouched($debt);
        $this->assertSame('pending', Payment::find($id)->status);
    }

    public function test_foreign_debt_and_payment_are_not_found_and_owner_qr_survives()
    {
        $owner    = User::factory()->create(['role' => 'user']);
        $debt     = $this->debt(800, $owner);
        $id       = $this->createQr($debt, 100, $owner)->assertStatus(201)->json('id');
        $stranger = $this->customer;

        $this->createQr($debt, 100, $stranger)->assertStatus(404);
        $this->createQr($debt, 100000, $stranger)->assertStatus(404);
        $this->actingAs($stranger)->getJson("/api/my-debts/qr/{$id}")->assertStatus(404);
        $this->provider->status = PaymentProviderInterface::STATUS_PAID;
        $this->actingAs($stranger)->postJson("/api/my-debts/qr/{$id}/check")->assertStatus(404);
        $this->actingAs($stranger)->postJson("/api/my-debts/qr/{$id}/cancel")->assertStatus(404);
        $this->actingAs($stranger)->getJson('/api/my-debts')->assertJsonCount(0);

        $this->assertSame(1, Payment::count());
        $this->assertSame('pending', Payment::find($id)->status);
        $this->assertSame([], $this->provider->cancelled);
        $this->assertUntouched($debt);
    }

    public function test_order_payment_is_not_exposed_as_debt_qr()
    {
        $debt = $this->debt();
        $payment = Payment::create(['order_id' => $debt->order_id, 'payment_method' => 'qr', 'status' => 'pending', 'amount' => 800]);

        $this->actingAs($this->customer)->getJson("/api/my-debts/qr/{$payment->id}")->assertStatus(404);
        $this->actingAs($this->customer)->postJson("/api/my-debts/qr/{$payment->id}/cancel")->assertStatus(404);
    }

    public function test_wrong_amount_is_rejected_and_keeps_current_qr()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 100)->json('id');

        $this->createQr($debt, 800.01)->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->createQr($debt, 0)->assertStatus(422);
        $this->createQr($debt, -50)->assertStatus(422);
        $this->createQr($debt, 'abc')->assertStatus(422);

        $this->assertSame(1, Payment::count());
        $this->assertSame('pending', Payment::find($id)->status);
        $this->assertSame([], $this->provider->cancelled);
    }

    public function test_closed_debt_cannot_be_paid()
    {
        $paid      = $this->debt(800, null, ['status' => 'paid', 'paid_amount' => 800, 'remaining_amount' => 0]);
        $cancelled = $this->debt(800, null, ['status' => 'cancelled']);

        $this->createQr($paid, 10)->assertStatus(422);
        $this->createQr($cancelled, 10)->assertStatus(409);
        $this->assertSame(0, Payment::count());
        $this->actingAs($this->customer)->getJson('/api/my-debts')->assertJsonCount(0);
    }

    public function test_new_qr_cancels_previous_one()
    {
        $debt = $this->debt();
        $first = $this->createQr($debt, 100)->json('id');
        $second = $this->createQr($debt, 200)->assertStatus(201)->json('id');

        $this->assertSame([$first], $this->provider->cancelled);
        $this->assertSame('failed', Payment::find($first)->status);
        $this->assertSame('pending', Payment::find($second)->status);
    }

    public function test_new_qr_is_not_issued_when_previous_one_is_already_paid()
    {
        $debt = $this->debt();
        $this->createQr($debt, 300)->assertStatus(201);
        $this->provider->cancelOutcome = PaymentProviderInterface::CANCEL_ALREADY_PAID;

        $this->createQr($debt, 300)->assertStatus(409);

        $this->assertSame(1, Payment::count());
        $this->assertSame(1, DebtPayment::count());
        $this->assertEquals(500, (float) $debt->fresh()->remaining_amount);
    }

    public function test_cancelled_qr_closes_without_touching_debt()
    {
        $debt = $this->debt();
        $id = $this->createQr($debt, 800)->json('id');

        $this->actingAs($this->customer)->postJson("/api/my-debts/qr/{$id}/cancel")
            ->assertOk()->assertJsonPath('status', 'failed');

        $this->assertUntouched($debt);
    }

    public function test_provider_failure_is_reported_in_customer_wording()
    {
        $debt = $this->debt();
        $this->provider->failOnCreate = true;

        $response = $this->createQr($debt, 800)->assertStatus(503);

        $this->assertStringNotContainsString('наличны', $response->json('message'));
        $this->assertSame('failed', Payment::first()->status);
        $this->assertUntouched($debt);
    }

    public function test_debt_without_order_is_paid_in_store()
    {
        $debt = $this->debt(800, null, ['order_id' => null]);

        $this->createQr($debt, 100)->assertStatus(422);
        $this->assertSame(0, Payment::count());
    }

    public function test_guest_and_customer_access_limits()
    {
        $debt = $this->debt();

        $this->postJson("/api/my-debts/{$debt->id}/qr", ['amount' => 1])->assertStatus(401);
        // Приём наличных и страница «Долги» — только для персонала
        $this->actingAs($this->customer)->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 800])->assertStatus(403);
        $this->actingAs($this->customer)->postJson("/api/accounting/debts/{$debt->id}/qr", ['amount' => 800])->assertStatus(403);
        $this->assertUntouched($debt);
    }

    public function test_profile_debts_do_not_expose_order_items_or_cost()
    {
        $debt = $this->debt();

        $response = $this->actingAs($this->customer)->getJson('/api/my-debts')
            ->assertOk()
            ->assertJsonPath('0.order.order_number', $debt->order->order_number);

        $this->assertArrayNotHasKey('items', $response->json('0.order'));
    }
}
