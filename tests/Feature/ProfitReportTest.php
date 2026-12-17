<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Payments\GoPayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Отчёт о прибыли после каждого вида событий. Товар: цена 100, себестоимость 60.
class ProfitReportTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test-webhook-secret';

    private User $admin;
    private User $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PaymentProviderInterface::class, new FakePaymentProvider());
        config(['services.gopay.webhook_secret' => self::WEBHOOK_SECRET]);
        Setting::updateOrCreate(['key' => 'pos_allow_debt'], ['value' => '1']);

        $this->admin    = User::factory()->create(['role' => 'admin']);
        $this->customer = User::factory()->create(['role' => 'user']);
        $this->product  = Product::factory()->create(['stock_quantity' => 1000, 'price' => 100, 'purchase_price' => 60]);
        // Себестоимость считается по партиям: весь остаток — партия по 60
        app(\App\Services\Inventory\FifoCostService::class)->openingBalance($this->product, 60);
    }

    // Оба отчёта обязаны показывать одно и то же
    private function check(array $expected): void
    {
        $expected += ['total_revenue' => 0, 'refunds' => 0, 'paid_revenue' => 0, 'gross_profit' => 0,
            'expenses' => 0, 'other_income' => 0, 'net_profit' => 0];

        $summary = $this->actingAs($this->admin)->getJson('/api/analytics/dashboard?period=month')->assertOk()->json('summary');
        foreach ($expected as $key => $value) {
            $this->assertEqualsWithDelta($value, $summary[$key], 0.001, "аналитика: $key");
        }

        $home = $this->actingAs($this->admin)->getJson('/api/accounting/reports')->assertOk()->json('summary');
        $this->assertEqualsWithDelta($expected['total_revenue'], $home['total_revenue'], 0.001, 'главная: выручка');
        $this->assertEqualsWithDelta($expected['net_profit'], $home['net_profit_estimate'], 0.001, 'главная: чистая прибыль');
    }

    private function sale(array $payment, int $quantity = 1, array $item = []): Order
    {
        $item += ['product_id' => $this->product->id, 'quantity' => $quantity, 'price' => 100];
        $id = $this->actingAs($this->admin)->postJson('/api/pos/sales', ['items' => [$item]] + $payment)
            ->assertStatus(201)->json('id') ?? Order::max('id');

        return Order::findOrFail($id);
    }

    private function bankConfirms(Order $order): void
    {
        $payment = $order->payments()->latest('id')->firstOrFail();
        $body    = json_encode(['event' => 'payment.committed', 'data' => ['payment_id' => $payment->transaction_id, 'status' => 'COMMITTED', 'amount' => (string) $payment->amount]]);

        $this->call('POST', '/api/self-service/gopay/webhook', [], [], [], [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_GOPAY_NONCE'     => 'nonce-' . $payment->id,
            'HTTP_GOPAY_SIGNATURE' => GoPayClient::sign(self::WEBHOOK_SECRET, 'nonce-' . $payment->id, $body),
        ], $body)->assertOk();
    }

    private function returnItems(Order $order, float $quantity): void
    {
        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/return-items", [
            'items' => [['id' => $order->items()->first()->id, 'quantity' => $quantity]],
        ])->assertOk();
    }

    private function manual(string $type, string $category, float $amount): void
    {
        $this->actingAs($this->admin)->postJson('/api/finances', [
            'type' => $type, 'category' => $category, 'amount' => $amount, 'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_cash_and_qr_sales_are_counted_once(): void
    {
        $this->sale(['cash_amount' => 100]);
        $this->check(['total_revenue' => 100, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);

        $qr = $this->sale(['cash_amount' => 0, 'qr_amount' => 100]);
        // QR ещё не подтверждён банком — продажи нет
        $this->check(['total_revenue' => 100, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);

        $this->bankConfirms($qr);
        $this->check(['total_revenue' => 200, 'paid_revenue' => 200, 'gross_profit' => 80, 'net_profit' => 80]);

        $mixed = $this->sale(['cash_amount' => 40, 'qr_amount' => 60]);
        $this->bankConfirms($mixed);
        $this->check(['total_revenue' => 300, 'paid_revenue' => 300, 'gross_profit' => 120, 'net_profit' => 120]);
    }

    public function test_debt_sale_payment_and_return_against_debt(): void
    {
        $order = $this->sale(['cash_amount' => 50, 'is_debt' => true, 'user_id' => $this->customer->id], 3);
        $this->check(['total_revenue' => 300, 'paid_revenue' => 50, 'gross_profit' => 120, 'net_profit' => 120]);

        $debt = CustomerDebt::where('order_id', $order->id)->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 100])->assertOk();
        $this->check(['total_revenue' => 300, 'paid_revenue' => 150, 'gross_profit' => 120, 'net_profit' => 120]);

        // Возврат одной штуки идёт в счёт долга, деньги не выдаются
        $this->returnItems($order, 1);
        $this->check(['total_revenue' => 300, 'refunds' => 100, 'paid_revenue' => 150, 'gross_profit' => 80, 'net_profit' => 80]);
    }

    public function test_partial_return_cancel_and_full_refund(): void
    {
        $order = $this->sale(['cash_amount' => 200], 2);
        $this->returnItems($order, 1);
        $this->check(['total_revenue' => 200, 'refunds' => 100, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);

        $cancelled = $this->sale(['cash_amount' => 100]);
        $this->actingAs($this->admin)->putJson("/api/orders/{$cancelled->id}", ["status" => "cancelled"])->assertOk();
        // Отменённого чека будто не было
        $this->check(['total_revenue' => 200, 'refunds' => 100, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);

        $refunded = $this->sale(['cash_amount' => 100]);
        $this->actingAs($this->admin)->putJson("/api/orders/{$refunded->id}", ['status' => 'refunded'])->assertOk();
        $this->check(['total_revenue' => 300, 'refunds' => 200, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);
    }

    public function test_purchases_do_not_reduce_profit_twice(): void
    {
        $this->sale(['cash_amount' => 100]);
        $supplier = Supplier::create(['name' => 'Поставщик']);

        $id = $this->actingAs($this->admin)->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'paid_amount' => 100,
            'items'       => [['product_id' => $this->product->id, 'quantity' => 10, 'buy_price' => 60]],
        ])->assertStatus(201)->json('id');
        $this->actingAs($this->admin)->postJson("/api/purchases/{$id}/pay", ['amount' => 500])->assertOk();
        $this->manual('expense', 'stock', 1000);

        $this->check(['total_revenue' => 100, 'paid_revenue' => 100, 'gross_profit' => 40, 'net_profit' => 40]);
    }

    public function test_package_sale_uses_cost_of_the_whole_package(): void
    {
        $this->product->update(['package_unit' => 'мешок', 'package_size' => 5, 'package_price' => 450]);
        $this->sale(['cash_amount' => 450], 1, ['price' => 450, 'is_package' => true]);

        $this->check(['total_revenue' => 450, 'paid_revenue' => 450, 'gross_profit' => 150, 'net_profit' => 150]);
    }

    // Страница аналитики шлёт обе даты, даже когда заполнена только одна
    public function test_only_end_date_filled(): void
    {
        $this->sale(['cash_amount' => 100]);

        $summary = $this->actingAs($this->admin)
            ->getJson('/api/analytics/dashboard?date_from=&date_to=' . now()->toDateString())
            ->assertOk()->json('summary');
        $this->assertEqualsWithDelta(40, $summary['net_profit'], 0.001);
    }

    public function test_manual_operations_and_extra_bank_payment(): void
    {
        $this->sale(['cash_amount' => 100]);
        $this->manual('expense', 'rent', 10);
        $this->manual('income', 'other', 25);
        $this->manual('expense', 'refund', 5);
        // Лишняя оплата по QR, которую надо вернуть, и сам возврат — не прибыль и не убыток
        foreach (['income' => 'payment_needs_refund', 'expense' => 'refund'] as $type => $category) {
            FinancialTransaction::create([
                'type' => $type, 'category' => $category, 'amount' => 700, 'payment_method' => 'qr',
                'trackable_type' => \App\Models\Payment::class, 'trackable_id' => 999,
            ]);
        }

        $this->check(['total_revenue' => 100, 'refunds' => 5, 'paid_revenue' => 100, 'gross_profit' => 35,
            'expenses' => 10, 'other_income' => 25, 'net_profit' => 50]);
    }

    // ── Прибыль по чекам ──

    private function invoices(string $query = ''): array
    {
        return $this->actingAs($this->admin)->getJson('/api/analytics/invoices?period=month' . $query)->assertOk()->json();
    }

    // Сумма прибыли по чекам совпадает со сводкой после скидки, возврата, упаковки, отмены и полного возврата
    public function test_invoice_profits_add_up_to_summary_gross_profit(): void
    {
        $this->sale(['cash_amount' => 100]);
        $returned = $this->sale(['cash_amount' => 300], 3);
        $this->returnItems($returned, 1);
        $this->sale(['cash_amount' => 180, 'manual_discount' => 20], 2);

        $this->product->update(['package_unit' => 'мешок', 'package_size' => 5, 'package_price' => 450]);
        $this->sale(['cash_amount' => 450], 1, ['price' => 450, 'is_package' => true]);

        $cancelled = $this->sale(['cash_amount' => 100]);
        $this->actingAs($this->admin)->putJson("/api/orders/{$cancelled->id}", ['status' => 'cancelled'])->assertOk();
        $refunded = $this->sale(['cash_amount' => 100]);
        $this->actingAs($this->admin)->putJson("/api/orders/{$refunded->id}", ['status' => 'refunded'])->assertOk();

        $report  = $this->invoices();
        $summary = $this->actingAs($this->admin)->getJson('/api/analytics/dashboard?period=month')->assertOk()->json('summary');

        $this->assertSame(5, $report['total'], 'отменённый чек не входит');
        $this->assertEqualsWithDelta($summary['gross_profit'], array_sum(array_column($report['data'], 'gross_profit')), 0.001);
        $this->assertEqualsWithDelta($summary['gross_profit'], $report['totals']['gross_profit'], 0.001);
        $this->assertEqualsWithDelta($summary['net_revenue'], $report['totals']['net'], 0.001);
        $this->assertEqualsWithDelta($summary['cogs'], $report['totals']['cost'], 0.001);

        $byNumber = collect($report['data'])->keyBy('id');
        $this->assertEqualsWithDelta(80, $byNumber[$returned->id]['gross_profit'], 0.001, '2 шт × (100 − 60)');
        $this->assertEqualsWithDelta(150, $byNumber[Order::where('total', 450)->value('id')]['gross_profit'], 0.001, 'мешок 450 − 5 × 60');
        $this->assertEqualsWithDelta(0, $byNumber[$refunded->id]['gross_profit'], 0.001);
        $this->assertStringStartsWith('P-', $byNumber[$returned->id]['order_number']);
        $this->assertSame('pos', $byNumber[$returned->id]['channel']);
        $this->assertSame($this->admin->name, $byNumber[$returned->id]['staff_name']);
    }

    // Товар без закупочной цены: прибыль не выдаётся за 100% наценку, чек помечен
    public function test_invoice_without_cost_price_is_flagged(): void
    {
        $this->sale(['cash_amount' => 100]);
        $free = Product::factory()->create(['stock_quantity' => 10, 'price' => 50, 'purchase_price' => null]);
        $this->sale(['cash_amount' => 50], 1, ['product_id' => $free->id, 'price' => 50]);

        $report = $this->invoices();
        $rows   = collect($report['data'])->keyBy(fn ($r) => (int) $r['net']);

        $this->assertSame(0, $rows[100]['lines_without_cost']);
        $this->assertEqualsWithDelta(40.0, $rows[100]['margin'], 0.001);
        $this->assertSame(1, $rows[50]['lines_without_cost']);
        $this->assertNull($rows[50]['margin']);
        $this->assertSame(1, $report['totals']['without_cost']);

        $this->assertSame(1, $this->invoices('&cost=missing')['total']);

        $summary = $this->actingAs($this->admin)->getJson('/api/analytics/dashboard?period=month')->json('summary');
        $this->assertSame(1, $summary['orders_without_cost_count']);
        $this->assertSame(2, $summary['orders_count']);
    }

    public function test_invoices_filters_search_and_sort(): void
    {
        $small = $this->sale(['cash_amount' => 100]);
        $big   = $this->sale(['cash_amount' => 300], 3);

        $this->assertSame(0, $this->invoices('&channel=self_service')['total']);
        $this->assertSame(2, $this->invoices('&channel=pos')['total']);
        $this->assertSame([$big->id], array_column($this->invoices('&search=' . $big->order_number)['data'], 'id'));
        $this->assertSame([$big->id, $small->id], array_column($this->invoices('&sort=profit_desc')['data'], 'id'));
        $this->assertSame([$small->id, $big->id], array_column($this->invoices('&sort=profit_asc')['data'], 'id'));

        $page = $this->invoices('&per_page=1&page=2');
        $this->assertSame(2, $page['last_page']);
        $this->assertCount(1, $page['data']);
        $this->assertEqualsWithDelta(160, $page['totals']['gross_profit'], 0.001, 'итоги — по всем страницам');
    }

    public function test_date_to_before_date_from_is_rejected(): void
    {
        $this->actingAs($this->admin)->getJson('/api/analytics/invoices?date_from=2026-12-10&date_to=2026-12-01')->assertStatus(422);
        $this->actingAs($this->admin)->getJson('/api/analytics/dashboard?date_from=2026-12-10&date_to=2026-12-01')->assertStatus(422);
        $this->actingAs($this->admin)->getJson('/api/accounting/reports?date_from=2026-12-10&date_to=2026-12-01')->assertStatus(422);
    }

    public function test_invoices_are_closed_for_non_superadmin(): void
    {
        $this->actingAs($this->customer)->getJson('/api/analytics/invoices')->assertStatus(403);
    }

    // Онлайн-заказ в долг остаётся «pending», но продажа уже состоялась
    public function test_pending_online_order_on_credit_counts_as_sale(): void
    {
        $order = Order::create([
            'user_id' => $this->customer->id, 'status' => 'pending', 'payment_status' => 'pending',
            'subtotal' => 100, 'total' => 100, 'channel' => Order::CHANNEL_ONLINE,
        ]);
        $order->items()->create([
            'product_id' => $this->product->id, 'product_name' => 'Товар', 'product_sku' => 'SKU-1', 'quantity' => 1,
            'purchase_price' => 60, 'cost_amount' => 60, 'price' => 100, 'total' => 100,
        ]);
        CustomerDebt::create([
            'user_id' => $this->customer->id, 'order_id' => $order->id, 'total_amount' => 100,
            'paid_amount' => 30, 'remaining_amount' => 70, 'status' => 'partial',
        ]);
        // Обычный неоплаченный онлайн-заказ — ещё не продажа
        Order::create(['user_id' => $this->customer->id, 'status' => 'pending', 'payment_status' => 'pending',
            'subtotal' => 500, 'total' => 500, 'channel' => Order::CHANNEL_ONLINE]);

        $this->check(['total_revenue' => 100, 'paid_revenue' => 30, 'gross_profit' => 40, 'net_profit' => 40]);
        $this->assertSame(1, $this->invoices()['total']);
    }

    // Фильтр по сотруднику: его продажи, а не его собственные покупки
    public function test_staff_filter_counts_sales_rung_up_not_purchases_made(): void
    {
        $cashier = User::factory()->create(['role' => 'admin']);
        $this->sale(['cash_amount' => 100, 'user_id' => $cashier->id]);

        $own = $this->actingAs($this->admin)->getJson('/api/accounting/reports?user_id=' . $this->admin->id)->json('summary');
        $this->assertEqualsWithDelta(100, $own['total_revenue'], 0.001);

        $buyer = $this->actingAs($this->admin)->getJson('/api/accounting/reports?user_id=' . $cashier->id)->json('summary');
        $this->assertEqualsWithDelta(0, $buyer['total_revenue'], 0.001);
    }
}
