<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\FifoCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Себестоимость по партиям (ФИФО): сначала списывается самая старая партия
class FifoCostTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $product;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PaymentProviderInterface::class, new FakePaymentProvider());
        $this->admin    = User::factory()->create(['role' => 'admin']);
        $this->product  = Product::factory()->create(['stock_quantity' => 0, 'price' => 400, 'purchase_price' => null]);
        $this->supplier = Supplier::create(['name' => 'Поставщик']);
    }

    // Остаток = партии + остаток без партии; партии не превышают остатка
    protected function tearDown(): void
    {
        if (isset($this->product) && $this->product->exists) {
            $stock   = (float) $this->product->fresh()->stock_quantity;
            $batched = (float) StockBatch::where('product_id', $this->product->id)->sum('remaining');
            $this->assertGreaterThanOrEqual(-0.0005, $batched, 'остаток партий не отрицательный');
            $this->assertLessThanOrEqual(max($stock, 0) + 0.0005, $batched, 'партии не больше остатка');
        }
        parent::tearDown();
    }

    private function purchase(float $qty, float $price, ?Product $product = null): int
    {
        return $this->actingAs($this->admin)->postJson('/api/purchases', [
            'supplier_id' => $this->supplier->id,
            'paid_amount' => 0,
            'items'       => [['product_id' => ($product ?? $this->product)->id, 'quantity' => $qty, 'buy_price' => $price]],
        ])->assertStatus(201)->json('id');
    }

    private function sell(float $qty, ?Product $product = null, array $item = []): Order
    {
        $product ??= $this->product;
        $item += ['product_id' => $product->id, 'quantity' => $qty, 'price' => (float) $product->price];
        $id = $this->actingAs($this->admin)->postJson('/api/pos/sales', [
            'items' => [$item], 'cash_amount' => $item['price'] * $qty,
        ])->assertStatus(201)->json('id');

        return Order::findOrFail($id);
    }

    private function invoice(Order $order): array
    {
        $rows = $this->actingAs($this->admin)->getJson('/api/analytics/invoices?period=month&per_page=200')->assertOk()->json('data');

        return collect($rows)->firstWhere('id', $order->id);
    }

    private function remaining(): array
    {
        return StockBatch::where('product_id', $this->product->id)->orderBy('id')->pluck('remaining')->map(fn ($v) => (float) $v)->all();
    }

    public function test_sale_takes_oldest_batch_first_and_spans_batches(): void
    {
        $this->purchase(10, 100);
        $this->purchase(10, 300);

        $first = $this->sell(8);
        $this->assertEqualsWithDelta(800, $this->invoice($first)['cost'], 0.001, '8 × 100');

        // 2 шт из первой партии и 5 из второй
        $second = $this->sell(7);
        $row    = $this->invoice($second);
        $this->assertEqualsWithDelta(2 * 100 + 5 * 300, $row['cost'], 0.001);
        $this->assertEqualsWithDelta(7 * 400 - 1700, $row['gross_profit'], 0.001);
        $this->assertSame(0, $row['lines_without_cost']);
        $this->assertSame([0.0, 5.0], $this->remaining());
    }

    // Ваш случай: старая партия кончилась, новая дороже — старые чеки не меняются
    public function test_new_purchase_price_does_not_change_earlier_sales(): void
    {
        $this->purchase(5, 100);
        $old = $this->sell(5);
        $this->purchase(5, 300);
        $new = $this->sell(1);

        $this->assertEqualsWithDelta(500, $this->invoice($old)['cost'], 0.001);
        $this->assertEqualsWithDelta(300, $this->invoice($new)['cost'], 0.001);
        $this->assertEqualsWithDelta(100, $this->invoice($new)['gross_profit'], 0.001);
    }

    public function test_partial_return_goes_back_to_its_batches(): void
    {
        $this->purchase(10, 100);
        $this->purchase(10, 300);
        $this->sell(5);                 // 5 × 100
        $order = $this->sell(10);        // 5 × 100 + 5 × 300 = 2000

        $this->actingAs($this->admin)->postJson("/api/orders/{$order->id}/return-items", [
            'items' => [['id' => $order->items()->first()->id, 'quantity' => 4]],
        ])->assertOk();

        // Возвращено 4 из 10: по 2 в каждую партию, себестоимость остатка строки — 6/10
        $this->assertSame([2.0, 7.0], $this->remaining());
        $this->assertEqualsWithDelta(1200, $this->invoice($order)['cost'], 0.001);

        // Следующая продажа берёт вернувшееся в старую партию по 100
        $next = $this->sell(2);
        $this->assertEqualsWithDelta(200, $this->invoice($next)['cost'], 0.001);
    }

    public function test_cancel_returns_stock_to_batches_and_reactivation_takes_it_again(): void
    {
        $this->purchase(10, 100);
        $order = $this->sell(4);

        $this->actingAs($this->admin)->putJson("/api/orders/{$order->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame([10.0], $this->remaining());

        $this->actingAs($this->admin)->putJson("/api/orders/{$order->id}", ['status' => 'delivered'])->assertOk();
        $this->assertSame([6.0], $this->remaining());
        $this->assertEqualsWithDelta(400, $this->invoice($order)['cost'], 0.001);
    }

    public function test_full_refund_returns_stock_to_batches(): void
    {
        $this->purchase(10, 100);
        $order = $this->sell(3);

        $this->actingAs($this->admin)->putJson("/api/orders/{$order->id}", ['status' => 'refunded'])->assertOk();
        $this->assertSame([10.0], $this->remaining());
    }

    // Товар, заведённый без прихода, — самый старый слой, себестоимость неизвестна
    public function test_stock_without_batch_is_sold_first_and_flagged(): void
    {
        $this->product->update(['stock_quantity' => 3]);
        $this->purchase(10, 100);

        $order = $this->sell(5);
        $row   = $this->invoice($order);

        $this->assertEqualsWithDelta(2 * 100, $row['cost'], 0.001, '3 шт без партии (0) + 2 × 100');
        $this->assertSame(1, $row['lines_without_cost']);
        $this->assertNull($row['margin']);
        $this->assertSame([8.0], $this->remaining());
    }

    public function test_opening_balance_gives_cost_to_stock_without_batch(): void
    {
        $this->product->update(['stock_quantity' => 3]);

        $this->actingAs($this->admin)->getJson('/api/inventory/opening-balance')->assertOk()
            ->assertJsonPath('data.0.id', $this->product->id)
            ->assertJsonPath('data.0.unbatched', 3);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 150]],
        ])->assertStatus(201);
        $this->purchase(10, 100);

        // Начальный остаток — старше закупки, уходит первым
        $order = $this->sell(4);
        $this->assertEqualsWithDelta(3 * 150 + 100, $this->invoice($order)['cost'], 0.001);
        $this->assertSame(0, $this->invoice($order)['lines_without_cost']);

        $this->actingAs($this->admin)->getJson('/api/inventory/opening-balance')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 150]],
        ])->assertStatus(422);
    }

    // Новый магазин: товар заведён с нулём, количество, цену продажи и закупки задаём одним действием
    public function test_opening_balance_sets_quantity_sale_price_and_cost(): void
    {
        $this->actingAs($this->admin)->getJson('/api/inventory/opening-balance')->assertOk()
            ->assertJsonPath('data.0.id', $this->product->id)
            ->assertJsonPath('data.0.has_batches', false);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 20, 'unit_cost' => 50, 'price' => 70]],
        ])->assertStatus(201);

        $fresh = $this->product->fresh();
        $this->assertEqualsWithDelta(20, (float) $fresh->stock_quantity, 0.001);
        $this->assertEqualsWithDelta(70, (float) $fresh->price, 0.001);
        $this->assertEqualsWithDelta(50, (float) $fresh->purchase_price, 0.001);
        $this->assertSame([20.0], $this->remaining());
        $this->assertDatabaseHas('stock_documents', ['type' => 'receipt', 'notes' => 'Начальный остаток']);

        $order = $this->sell(2);
        $row   = $this->invoice($order);
        $this->assertEqualsWithDelta(100, $row['cost'], 0.001);
        $this->assertSame(0, $row['lines_without_cost']);

        // Повторная отправка той же формы не удваивает остаток
        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 20, 'unit_cost' => 50]],
        ])->assertStatus(422);
        $this->assertEqualsWithDelta(18, (float) $this->product->fresh()->stock_quantity, 0.001);
    }

    // Фактический остаток меньше учтённого: излишек списывается документом
    public function test_opening_balance_quantity_below_current_stock_writes_off_difference(): void
    {
        $this->product->update(['stock_quantity' => 10]);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 6, 'unit_cost' => 40]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(6, (float) $this->product->fresh()->stock_quantity, 0.001);
        $this->assertSame([6.0], $this->remaining());
        $this->assertDatabaseHas('stock_documents', ['type' => 'write_off', 'notes' => 'Начальный остаток']);
    }

    // Касса не продаёт ниже закупочной цены товара. Старая цена из карточки
    // не должна мешать: её больше нельзя поправить вручную
    public function test_opening_balance_replaces_stale_card_cost_so_pos_can_sell(): void
    {
        $this->product->update(['purchase_price' => 100]);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 5, 'unit_cost' => 50, 'price' => 70]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(50, (float) $this->product->fresh()->purchase_price, 0.001);
        $this->assertEqualsWithDelta(20, $this->invoice($this->sell(1, $this->product->fresh()))['gross_profit'], 0.001);
    }

    // Партии уже были: в карточке цена последней закупки, остаток без цены её не меняет
    public function test_opening_cost_keeps_latest_purchase_price(): void
    {
        $this->product->update(['stock_quantity' => 3]);
        $this->purchase(10, 100);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'unit_cost' => 60]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(100, (float) $this->product->fresh()->purchase_price, 0.001);
        $this->assertEqualsWithDelta(13, array_sum($this->remaining()), 0.001);
    }

    // Пока вводили количество, товар продали: ввод отклоняется, остаток цел
    public function test_opening_balance_rejects_quantity_when_stock_changed(): void
    {
        $this->product->update(['stock_quantity' => 8]);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 12, 'expected_stock' => 10, 'unit_cost' => 50]],
        ])->assertStatus(422);

        $this->assertEqualsWithDelta(8, (float) $this->product->fresh()->stock_quantity, 0.001);
        $this->assertSame([], $this->remaining());
    }

    public function test_opening_price_resets_promo_that_is_not_cheaper(): void
    {
        $this->product->update(['sale_price' => 300]);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_cost' => 50, 'price' => 250]],
        ])->assertStatus(201)->assertJsonPath('promo_reset.0', $this->product->name);

        $this->assertNull($this->product->fresh()->sale_price);
    }

    // Начальный остаток — не покупка и не доход: отчёты меняются только там,
    // где должны (себестоимость склада и новых продаж), прошлые чеки не трогаются
    public function test_opening_balance_does_not_distort_reports(): void
    {
        $this->product->update(['stock_quantity' => 5]);
        $old = $this->sell(1);

        $summary = fn () => app(\App\Services\Reports\ProfitReport::class)->summary(now()->subDay(), now()->addDay());
        $before  = $summary();
        $this->assertSame(1, $before['orders_without_cost_count']);

        $this->actingAs($this->admin)->postJson('/api/inventory/opening-balance', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'expected_stock' => 4, 'unit_cost' => 150]],
        ])->assertStatus(201);

        $this->assertEquals($before, $summary(), 'ввод остатков не меняет выручку, прибыль и расходы');
        $this->assertEqualsWithDelta(10 * 150, \App\Support\StockValue::totals()['cost'], 0.001);
        $this->assertSame(1, $this->invoice($old)['lines_without_cost']);

        $new   = $this->sell(2);
        $after = $summary();
        $this->assertEqualsWithDelta($before['total_revenue'] + 800, $after['total_revenue'], 0.001);
        $this->assertEqualsWithDelta($before['cogs'] + 300, $after['cogs'], 0.001);
        $this->assertEqualsWithDelta($before['gross_profit'] + 500, $after['gross_profit'], 0.001);
        $this->assertSame(1, $after['orders_without_cost_count']);
        $this->assertEqualsWithDelta(8 * 150, \App\Support\StockValue::totals()['cost'], 0.001);

        // Сводка и «Прибыль по чекам» сходятся
        $rows = $this->invoice($old)['gross_profit'] + $this->invoice($new)['gross_profit'];
        $this->assertEqualsWithDelta($after['gross_profit'], $rows, 0.001);
    }

    // Продали в минус, потом пришёл товар: партия сначала закрывает недостачу
    public function test_purchase_after_negative_stock_covers_the_shortage(): void
    {
        $this->product->update(['stock_quantity' => -3]);
        $this->purchase(10, 100);

        $this->assertSame([7.0], $this->remaining());
        $this->assertEqualsWithDelta(7, (float) $this->product->fresh()->stock_quantity, 0.001);
    }

    public function test_package_purchase_and_sale_use_cost_per_base_unit(): void
    {
        $this->product->update(['unit' => 'кг', 'package_unit' => 'мешок', 'package_size' => 50, 'package_price' => 1500]);
        $id = $this->actingAs($this->admin)->postJson('/api/purchases', [
            'supplier_id' => $this->supplier->id, 'paid_amount' => 0,
            'items'       => [['product_id' => $this->product->id, 'quantity' => 2, 'buy_price' => 1000, 'is_package' => true]],
        ])->assertStatus(201)->json('id');

        $batch = StockBatch::where('product_id', $this->product->id)->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $batch->quantity, 0.001);
        $this->assertEqualsWithDelta(20, (float) $batch->unit_cost, 0.0001, 'мешок 1000 / 50 кг');

        $order = $this->sell(1, null, ['price' => 1500, 'is_package' => true]);
        $this->assertEqualsWithDelta(1000, $this->invoice($order)['cost'], 0.001);
        $this->assertEqualsWithDelta(500, $this->invoice($order)['gross_profit'], 0.001);
    }

    public function test_purchase_cannot_be_changed_or_deleted_after_its_goods_were_sold(): void
    {
        $id = $this->purchase(10, 100);
        $this->sell(1);

        $this->actingAs($this->admin)->deleteJson("/api/purchases/{$id}")->assertStatus(409);
        $this->actingAs($this->admin)->putJson("/api/purchases/{$id}", [
            'supplier_id' => $this->supplier->id,
            'items'       => [['product_id' => $this->product->id, 'quantity' => 10, 'buy_price' => 120]],
        ])->assertStatus(409);
    }

    public function test_untouched_purchase_can_be_rewritten_and_deleted(): void
    {
        $id = $this->purchase(10, 100);

        $this->actingAs($this->admin)->putJson("/api/purchases/{$id}", [
            'supplier_id' => $this->supplier->id,
            'items'       => [['product_id' => $this->product->id, 'quantity' => 8, 'buy_price' => 120]],
        ])->assertOk();
        $batch = StockBatch::where('product_id', $this->product->id)->sole();
        $this->assertEqualsWithDelta(8, (float) $batch->remaining, 0.001);
        $this->assertEqualsWithDelta(120, (float) $batch->unit_cost, 0.0001);

        $this->actingAs($this->admin)->deleteJson("/api/purchases/{$id}")->assertOk();
        $this->assertSame(0, StockBatch::where('product_id', $this->product->id)->count());
    }

    public function test_supplier_return_takes_goods_from_its_own_batch(): void
    {
        $this->purchase(10, 100);
        $second = $this->purchase(5, 300);
        $item   = PurchaseItem::where('purchase_id', $second)->firstOrFail();

        $returnId = $this->actingAs($this->admin)->postJson('/api/supplier-returns', [
            'supplier_id' => $this->supplier->id,
            'items'       => [['purchase_item_id' => $item->id, 'quantity' => 2]],
        ])->assertStatus(201)->json('id');
        $this->actingAs($this->admin)->postJson("/api/supplier-returns/{$returnId}/confirm")->assertOk();
        $this->assertSame([10.0, 3.0], $this->remaining());

        $this->actingAs($this->admin)->postJson("/api/supplier-returns/{$returnId}/cancel")->assertOk();
        $this->assertSame([10.0, 5.0], $this->remaining());
    }

    public function test_supplier_return_is_blocked_when_that_batch_was_sold(): void
    {
        $id   = $this->purchase(5, 100);
        $item = PurchaseItem::where('purchase_id', $id)->firstOrFail();
        $this->product->increment('stock_quantity', 10); // ещё товар без партии на складе
        $this->product->refresh();
        $this->sell(14);                                // 10 без партии + 4 из партии

        $returnId = $this->actingAs($this->admin)->postJson('/api/supplier-returns', [
            'supplier_id' => $this->supplier->id,
            'items'       => [['purchase_item_id' => $item->id, 'quantity' => 1]],
        ])->assertStatus(201)->json('id');
        $this->actingAs($this->admin)->postJson("/api/supplier-returns/{$returnId}/confirm")->assertOk();

        $returnId = $this->actingAs($this->admin)->postJson('/api/supplier-returns', [
            'supplier_id' => $this->supplier->id,
            'items'       => [['purchase_item_id' => $item->id, 'quantity' => 1]],
        ])->assertStatus(201)->json('id');
        $this->actingAs($this->admin)->postJson("/api/supplier-returns/{$returnId}/confirm")->assertStatus(422);
    }

    public function test_shortage_writes_off_oldest_batch(): void
    {
        $this->purchase(5, 100);
        $this->purchase(5, 300);

        $this->actingAs($this->admin)->postJson('/api/inventory/adjustments', [
            'product_id' => $this->product->id, 'new_quantity' => 7, 'reason' => 'Недостача',
        ])->assertStatus(201);
        $this->assertSame([2.0, 5.0], $this->remaining());

        // Излишек — остаток без партии, партии не меняются
        $this->actingAs($this->admin)->postJson('/api/inventory/adjustments', [
            'product_id' => $this->product->id, 'new_quantity' => 9, 'reason' => 'Излишек',
        ])->assertStatus(201);
        $this->assertSame([2.0, 5.0], $this->remaining());
        $this->assertEqualsWithDelta(2, app(FifoCostService::class)->unbatchedQuantity($this->product->fresh()), 0.001);
    }

    public function test_batch_report_shows_sales_and_profit_per_batch(): void
    {
        $this->purchase(10, 100);
        $this->purchase(10, 300);
        $this->sell(12);

        $rows = collect($this->actingAs($this->admin)->getJson('/api/inventory/batches')->assertOk()->json('data'))
            ->sortBy('unit_cost')->values();

        $this->assertEqualsWithDelta(10, $rows[0]['sold'], 0.001);
        $this->assertEqualsWithDelta(4000, $rows[0]['revenue'], 0.01);
        $this->assertEqualsWithDelta(3000, $rows[0]['profit'], 0.01);
        $this->assertEqualsWithDelta(2, $rows[1]['sold'], 0.001);
        $this->assertEqualsWithDelta(200, $rows[1]['profit'], 0.01);
        $this->assertEqualsWithDelta(8, $rows[1]['remaining'], 0.001);
    }

    public function test_stock_value_uses_batches(): void
    {
        $this->purchase(5, 100);
        $this->purchase(5, 300);
        $this->sell(6);

        $inventory = $this->actingAs($this->admin)->getJson('/api/analytics/dashboard')->assertOk()->json('inventory');
        $this->assertEqualsWithDelta(4 * 300, $inventory['total_cost_value'], 0.001);
    }

    public function test_customer_does_not_see_cost_in_own_order(): void
    {
        $this->purchase(5, 100);
        $order = $this->sell(1);
        $this->assertArrayNotHasKey('cost_amount', $order->items()->first()->toArray());
    }
}
