<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

// Инвентаризация, закупки с возвратом поставщику, страница возвратов, стоимость склада
class CalcFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_inventory_keeps_three_decimal_stock(): void
    {
        $product = Product::factory()->create(['unit' => 'кг', 'stock_quantity' => 1.235]);

        $this->actingAs($this->admin)->putJson('/api/inventory/count/items', ['product_id' => $product->id, 'counted_quantity' => 1.235])->assertOk();
        $this->actingAs($this->admin)->postJson('/api/inventory/count/apply')->assertOk()->assertJsonCount(0, 'documents');
        $this->assertEqualsWithDelta(1.235, (float) $product->fresh()->stock_quantity, 0.0001);

        $this->actingAs($this->admin)->putJson('/api/inventory/count/items', ['product_id' => $product->id, 'counted_quantity' => 1.234])->assertOk();
        $this->actingAs($this->admin)->postJson('/api/inventory/count/apply')->assertOk()->assertJsonCount(1, 'documents');
        $this->assertEqualsWithDelta(1.234, (float) $product->fresh()->stock_quantity, 0.0001);
    }

    public function test_purchase_payment_respects_supplier_return_and_payment_method(): void
    {
        $product  = Product::factory()->create(['stock_quantity' => 0]);
        $supplier = Supplier::create(['name' => 'Поставщик']);

        // 10 × 60 = 600, аванс 100 переводом
        $id = $this->actingAs($this->admin)->postJson('/api/purchases', [
            'supplier_id'    => $supplier->id,
            'paid_amount'    => 100,
            'payment_method' => 'bank_transfer',
            'items'          => [['product_id' => $product->id, 'quantity' => 10, 'buy_price' => 60]],
        ])->assertStatus(201)->json('id');
        $this->assertSame('bank', FinancialTransaction::where('category', 'purchase')->value('payment_method'));

        // Вернули поставщику 5 штук = 300
        $returnId = $this->actingAs($this->admin)->postJson('/api/supplier-returns', [
            'supplier_id' => $supplier->id,
            'reason'      => 'Брак',
            'items'       => [['purchase_item_id' => PurchaseItem::where('purchase_id', $id)->value('id'), 'quantity' => 5]],
        ])->assertStatus(201)->json('id');
        $this->actingAs($this->admin)->postJson("/api/supplier-returns/{$returnId}/confirm")->assertOk();

        $row = collect($this->actingAs($this->admin)->getJson('/api/purchases')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertEqualsWithDelta(300, $row['returned_amount'], 0.001);

        // Осталось 600 − 100 − 300 = 200
        $this->actingAs($this->admin)->postJson("/api/purchases/{$id}/pay", ['amount' => 201])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/purchases/{$id}/pay", ['amount' => 200, 'payment_method' => 'cash'])->assertOk();
        $this->assertEqualsWithDelta(0, (float) $supplier->fresh()->debt_to_supplier, 0.001);
        $this->assertSame('cash', FinancialTransaction::where('category', 'purchase_payment')->value('payment_method'));

        // Правка закупки тоже не даёт переплатить
        $this->actingAs($this->admin)->putJson("/api/purchases/{$id}", ['paid_amount' => 600])->assertStatus(422);
    }

    public function test_returns_page_lists_only_returns_of_goods(): void
    {
        $order = Order::create(['order_number' => 'T-1', 'total' => 100, 'subtotal' => 100, 'status' => 'delivered', 'payment_status' => 'paid']);
        $base  = ['type' => 'expense', 'category' => 'refund', 'payment_method' => 'cash'];
        FinancialTransaction::create($base + ['amount' => 40, 'trackable_type' => Order::class, 'trackable_id' => $order->id]);
        FinancialTransaction::create($base + ['amount' => 5]);
        // Возврат лишней QR-оплаты — не возврат товара
        FinancialTransaction::create($base + ['amount' => 700, 'trackable_type' => \App\Models\Payment::class, 'trackable_id' => 1]);

        $this->actingAs($this->admin)->getJson('/api/returns/summary')->assertOk()
            ->assertJson(['total_refunded' => 45, 'returns_count' => 2]);
        $this->assertCount(2, $this->actingAs($this->admin)->getJson('/api/returns')->assertOk()->json('data'));
    }

    public function test_stock_value_is_the_same_everywhere_and_ignores_negative_stock(): void
    {
        // Себестоимость склада — по партиям (ФИФО): остатки вводятся начальными остатками
        $fifo = app(\App\Services\Inventory\FifoCostService::class);
        $fifo->openingBalance(Product::factory()->create(['stock_quantity' => 2, 'price' => 100, 'sale_price' => 80, 'purchase_price' => 50]), 50);
        $fifo->openingBalance(Product::factory()->create(['stock_quantity' => 3, 'price' => 10, 'sale_price' => null, 'purchase_price' => 4]), 4);
        Product::factory()->create(['stock_quantity' => -50, 'price' => 1000, 'purchase_price' => 500]);
        Product::factory()->create(['stock_quantity' => 7, 'price' => 1000])->delete();

        $market = 2 * 80 + 3 * 10;
        $cost   = 2 * 50 + 3 * 4;

        $inventory = $this->actingAs($this->admin)->getJson('/api/analytics/dashboard')->assertOk()->json('inventory');
        $this->assertEqualsWithDelta($market, $inventory['total_market_value'], 0.001);
        $this->assertEqualsWithDelta($cost, $inventory['total_cost_value'], 0.001);

        $home = $this->actingAs($this->admin)->getJson('/api/accounting/reports')->assertOk()->json('summary');
        $this->assertEqualsWithDelta($market, $home['inventory_market_value'], 0.001);
        $this->assertEqualsWithDelta($cost, $home['inventory_cost_estimate'], 0.001);

        if (Route::has('reports.stock-value') || collect(Route::getRoutes())->contains(fn ($r) => $r->uri() === 'api/reports/stock-value')) {
            $this->actingAs($this->admin)->getJson('/api/reports/stock-value')->assertOk()->assertJson(['market_value' => $market]);
        }
    }
}
