<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use App\Services\Payments\GoPayClient;
use App\Services\Pos\PosSaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Неудачная оплата по QR: повтор и наличные — на том же чеке, а не новым
class PosQrRetryTest extends TestCase
{
    use RefreshDatabase;

    private FakePaymentProvider $provider;
    private const WEBHOOK_SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new FakePaymentProvider();
        $this->app->instance(PaymentProviderInterface::class, $this->provider);
        config(['services.gopay.webhook_secret' => self::WEBHOOK_SECRET]);
    }

    private function cashier(array $extra = []): User
    {
        foreach (array_merge(['pos.access'], $extra) as $permission) {
            RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => $permission]);
        }

        return User::factory()->create(['role' => 'cashier']);
    }

    private function product(): Product
    {
        return Product::factory()->create(['stock_quantity' => 10, 'price' => 1000, 'sale_price' => null, 'purchase_price' => 0]);
    }

    private function qrSale(User $cashier, Product $product, array $extra = []): int
    {
        return $this->actingAs($cashier)->postJson('/api/pos/sales', array_merge([
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]],
            'cash_amount' => 0,
            'qr_amount'   => 1000,
        ], $extra))->assertStatus(201)->json('id');
    }

    private function webhook(string $event, Payment $payment)
    {
        $body  = json_encode(['event' => $event, 'data' => ['payment_id' => $payment->transaction_id, 'amount' => (string) $payment->amount]]);
        $nonce = 'n' . random_int(1000, 9999);

        return $this->call('POST', '/api/self-service/gopay/webhook', [], [], [], [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_GOPAY_NONCE'     => $nonce,
            'HTTP_GOPAY_SIGNATURE' => GoPayClient::sign(self::WEBHOOK_SECRET, $nonce, $body),
        ], $body)->assertOk();
    }

    // Случай 14.12: четыре неудачных QR, потом наличные — вместо P-3…P-7 один чек
    public function test_several_failed_qr_and_then_cash_stay_on_one_receipt()
    {
        $cashier = $this->cashier();
        $product = $this->product();
        $orderId = $this->qrSale($cashier, $product);

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/qr")->assertOk()
                ->assertJsonPath('order_number', 'P-1')
                ->assertJsonPath('qr_closed_reason', null);
        }

        $response = $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 1500])->assertOk();

        $response->assertJsonPath('order_number', 'P-1')
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('payment_method', 'cash')
            ->assertJsonPath('awaiting_payment', false);
        $this->assertEquals(1000, (float) $response->json('cash_received'));
        $this->assertEquals(0, (float) $response->json('transfer_received'));
        $this->assertEquals(500, (float) $response->json('change_amount'));

        $this->assertEquals(1, Order::count());
        $this->assertEquals(9, (float) $product->fresh()->stock_quantity);
        // Попытки остались внутри чека, живых QR нет
        $this->assertEquals(4, Payment::where('order_id', $orderId)->where('status', 'failed')->count());
        $this->assertCount(4, $this->provider->cancelled);
        // Деньги записаны один раз и только наличными
        $this->assertEquals(1, FinancialTransaction::count());
        $this->assertEquals(1000, (float) FinancialTransaction::where('category', PosSaleService::CATEGORY_CASH)->sum('amount'));
    }

    public function test_cash_without_amount_means_exact_sum()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $response = $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertOk();

        $this->assertEquals(1000, (float) $response->json('cash_received'));
        $this->assertEquals(0, (float) $response->json('change_amount'));
    }

    public function test_mixed_sale_switches_to_cash_for_the_whole_total()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product(), ['cash_amount' => 400, 'qr_amount' => 600]);

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 600])->assertStatus(422);
        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 1000])->assertOk()
            ->assertJsonPath('payment_method', 'cash');

        $this->assertEquals(1000, (float) FinancialTransaction::where('category', PosSaleService::CATEGORY_CASH)->sum('amount'));
        $this->assertEquals(0, FinancialTransaction::where('category', PosSaleService::CATEGORY_QR)->count());
    }

    public function test_too_little_cash_does_not_kill_the_working_qr()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 100])
            ->assertStatus(422)->assertJsonPath('message', 'Недостаточно наличных: к оплате 1000 сом.');

        $this->assertCount(0, $this->provider->cancelled);
        $this->assertEquals('pending', Order::find($orderId)->status);
    }

    public function test_cash_is_refused_when_qr_was_already_paid()
    {
        $cashier = $this->cashier();
        $product = $this->product();
        $orderId = $this->qrSale($cashier, $product);
        $this->provider->cancelOutcome = PaymentProviderInterface::CANCEL_ALREADY_PAID;

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 1000])
            ->assertStatus(409)
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('order.payment_method', 'qr');

        $this->assertEquals(9, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(0, FinancialTransaction::where('category', PosSaleService::CATEGORY_CASH)->count());
        $this->assertEquals(1000, (float) FinancialTransaction::where('category', PosSaleService::CATEGORY_QR)->sum('amount'));
    }

    public function test_cash_waits_when_bank_does_not_answer_about_qr()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());
        $this->provider->unavailableOnCancel = true;

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertStatus(503);

        $this->assertEquals('pending', Order::find($orderId)->status);
        $this->assertEquals(0, FinancialTransaction::count());
    }

    public function test_repeated_cash_request_does_not_double_the_sale()
    {
        $cashier = $this->cashier();
        $product = $this->product();
        $orderId = $this->qrSale($cashier, $product);

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertOk();
        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertStatus(409)
            ->assertJsonPath('order.payment_status', 'paid');

        $this->assertEquals(9, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(1, FinancialTransaction::count());
    }

    // Банк прислал оплату по погашенному QR уже после наличных — деньги к возврату
    public function test_late_bank_payment_after_cash_is_marked_for_refund()
    {
        $cashier = $this->cashier();
        $product = $this->product();
        $orderId = $this->qrSale($cashier, $product);
        $payment = Payment::where('order_id', $orderId)->first();
        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertOk();

        $this->webhook('payment.committed', $payment);

        $this->assertEquals(9, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(1, FinancialTransaction::where('category', \App\Services\Payments\PaymentSettlementService::CATEGORY_NEEDS_REFUND)->count());
    }

    public function test_debt_sale_takes_down_payment_in_cash()
    {
        Setting::updateOrCreate(['key' => 'pos_allow_debt'], ['value' => '1']);
        $cashier  = $this->cashier(['pos.debt_sale']);
        $customer = User::factory()->create(['role' => 'customer']);
        $orderId  = $this->qrSale($cashier, $this->product(), [
            'cash_amount' => 100, 'qr_amount' => 300, 'is_debt' => true, 'user_id' => $customer->id,
        ]);

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", ['cash_amount' => 500])->assertOk()
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('is_debt', true);

        $debt = CustomerDebt::where('order_id', $orderId)->firstOrFail();
        $this->assertEquals(400, (float) $debt->paid_amount);
        $this->assertEquals(600, (float) $debt->remaining_amount);
        $this->assertEquals(400, (float) FinancialTransaction::where('category', PosSaleService::CATEGORY_CASH)->sum('amount'));
        $this->assertEquals(100, (float) Order::find($orderId)->change_amount);
    }

    public function test_other_cashier_cannot_take_cash()
    {
        $orderId = $this->qrSale($this->cashier(), $this->product());
        $other   = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($other)->postJson("/api/pos/sales/{$orderId}/cash")->assertStatus(403);
    }

    public function test_cash_goes_to_the_open_shift()
    {
        $cashier = $this->cashier();
        $product = $this->product();
        $shiftId = $this->actingAs($cashier)->postJson('/api/pos/shift/open', ['opening_cash' => 0, 'register' => 'web'])->json('shift.id');
        $this->assertNotNull($shiftId);
        $headers = ['X-Pos-Shift' => (string) $shiftId];
        $orderId = $this->actingAs($cashier)->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 1000]],
            'cash_amount' => 0,
            'qr_amount'   => 1000,
        ], $headers)->json('id');

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash", [], $headers)->assertOk();

        $this->assertEquals($shiftId, FinancialTransaction::first()->pos_shift_id);
        $this->assertEquals($shiftId, Order::find($orderId)->pos_shift_id);
    }

    public function test_bank_refusal_from_webhook_is_shown_to_cashier()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status")->assertJsonPath('qr_closed_reason', null);

        $this->webhook('payment.failed', Payment::where('order_id', $orderId)->first());

        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status")->assertOk()
            ->assertJsonPath('awaiting_payment', true)
            ->assertJsonPath('qr_payment', null)
            ->assertJsonPath('qr_closed_reason', 'declined');

        // Новый QR — тот же чек, отказ больше не показывается
        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/qr")->assertOk()
            ->assertJsonPath('order_number', 'P-1')
            ->assertJsonPath('qr_closed_reason', null);
    }

    public function test_expired_qr_from_webhook_is_not_called_refusal()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $this->webhook('payment.expired', Payment::where('order_id', $orderId)->first());

        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status")->assertJsonPath('qr_closed_reason', 'expired');
    }

    // Вебхук не дошёл (нет туннеля) — отказ виден по прямому вопросу банку
    public function test_bank_refusal_is_found_by_direct_check()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $this->provider->status = PaymentProviderInterface::STATUS_DECLINED;
        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status?check=1")->assertJsonPath('qr_closed_reason', 'declined');
    }

    public function test_closed_qr_is_expired_only_after_its_time()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());
        $this->provider->status = PaymentProviderInterface::STATUS_CLOSED;

        $this->travel(6)->minutes();

        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status?check=1")->assertJsonPath('qr_closed_reason', 'expired');
    }

    // Новый QR не создался: старый уже погашен, но чек жив и ждёт решения кассира
    public function test_failed_renewal_keeps_the_receipt()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());
        $this->provider->failOnCreate = true;

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/qr")->assertStatus(503)
            ->assertJsonPath('message', 'Не удалось создать новый QR. Повторите или примите наличные.');
        $this->actingAs($cashier)->getJson("/api/pos/sales/{$orderId}/status")
            ->assertJsonPath('awaiting_payment', true)
            ->assertJsonPath('qr_closed_reason', 'closed');

        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/cash")->assertOk()->assertJsonPath('order_number', 'P-1');
    }

    // Чек держат дольше 30 минут, перевыпуская QR: брошенным он считается от последнего QR
    public function test_receipt_with_fresh_qr_is_not_expired_by_schedule()
    {
        $cashier = $this->cashier();
        $orderId = $this->qrSale($cashier, $this->product());

        $this->travel(28)->minutes();
        $this->actingAs($cashier)->postJson("/api/pos/sales/{$orderId}/qr")->assertOk();
        $this->travel(5)->minutes();
        $this->artisan('orders:expire-unpaid')->assertExitCode(0);
        $this->assertEquals('pending', Order::find($orderId)->status);

        $this->travel(31)->minutes();
        $this->artisan('orders:expire-unpaid')->assertExitCode(0);
        $this->assertEquals('cancelled', Order::find($orderId)->status);
    }
}
