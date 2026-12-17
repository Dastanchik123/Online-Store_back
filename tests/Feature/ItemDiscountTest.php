<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Скидка по товару (цена со скидкой в карточке) сохраняется в позиции и
// суммой в заказе — чтобы чек показал «Скидка на товары N сом»
class ItemDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(array $permissions = ['pos.access']): User
    {
        RolePermission::where('role', 'cashier')->delete();
        foreach ($permissions as $permission) {
            RolePermission::create(['role' => 'cashier', 'permission' => $permission]);
        }

        return User::factory()->create(['role' => 'cashier']);
    }

    private function product(float $price, ?float $salePrice): Product
    {
        return Product::factory()->create([
            'stock_quantity' => 50, 'price' => $price, 'sale_price' => $salePrice, 'purchase_price' => 10,
        ]);
    }

    public function test_sale_stores_original_price_and_sums_item_discounts_in_soms()
    {
        // Скидки 40, 50 и 100 сомов на штуку (по одной штуке) = 190
        $a = $this->product(500, 460);
        $b = $this->product(300, 250);
        $c = $this->product(900, 800);
        $d = $this->product(100, null); // без скидки

        $response = $this->actingAs($this->cashier())->postJson('/api/pos/sales', [
            'items' => [
                ['product_id' => $a->id, 'quantity' => 1, 'price' => 460],
                ['product_id' => $b->id, 'quantity' => 1, 'price' => 250],
                ['product_id' => $c->id, 'quantity' => 1, 'price' => 800],
                ['product_id' => $d->id, 'quantity' => 1, 'price' => 100],
            ],
            'cash_amount' => 1610,
        ])->assertStatus(201);

        $order = Order::first();
        $this->assertEquals(190, (float) $order->items_discount);
        $this->assertEquals(1610, (float) $order->total);
        $this->assertEquals(1610, (float) $order->subtotal);
        $this->assertEquals(0, (float) $order->discount);

        $this->assertEquals(500, (float) OrderItem::where('product_id', $a->id)->first()->original_price);
        $this->assertNull(OrderItem::where('product_id', $d->id)->first()->original_price);
    }

    public function test_item_discount_is_multiplied_by_quantity()
    {
        $a = $this->product(500, 460);

        $this->actingAs($this->cashier())->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $a->id, 'quantity' => 3, 'price' => 460]],
            'cash_amount' => 1380,
        ])->assertStatus(201);

        $this->assertEquals(120, (float) Order::first()->items_discount);
    }

    public function test_manual_price_change_is_not_counted_as_item_discount()
    {
        $a = $this->product(500, 460);

        $this->actingAs($this->cashier(['pos.access', 'pos.change_price']))->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $a->id, 'quantity' => 1, 'price' => 400]],
            'cash_amount' => 400,
        ])->assertStatus(201);

        $this->assertEquals(0, (float) Order::first()->items_discount);
        $this->assertNull(OrderItem::first()->original_price);
    }

    public function test_product_without_discount_has_zero_items_discount()
    {
        $a = $this->product(500, null);

        $this->actingAs($this->cashier())->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $a->id, 'quantity' => 1, 'price' => 500]],
            'cash_amount' => 500,
        ])->assertStatus(201);

        $this->assertEquals(0, (float) Order::first()->items_discount);
    }

    public function test_public_receipt_exposes_item_discount()
    {
        $a = $this->product(500, 460);

        $this->actingAs($this->cashier())->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $a->id, 'quantity' => 2, 'price' => 460]],
            'cash_amount' => 920,
        ])->assertStatus(201);

        $uuid = Order::first()->uuid;

        $this->getJson("/api/receipts/{$uuid}")
            ->assertOk()
            ->assertJsonPath('items_discount', 80)
            ->assertJsonPath('items.0.original_price', 500);
    }

    private function purchaser(): User
    {
        RolePermission::updateOrCreate(['role' => 'admin', 'permission' => 'purchases.manage']);

        return User::factory()->create(['role' => 'admin']);
    }

    private function purchase(Product $product, float $salePrice, bool $package = false)
    {
        $supplier = \App\Models\Supplier::create(['name' => 'Поставщик']);

        return $this->actingAs($this->purchaser())->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'paid_amount' => 0,
            'items'       => [[
                'product_id' => $product->id, 'quantity' => 1, 'buy_price' => 100,
                'sale_price' => $salePrice, 'is_package' => $package,
            ]],
        ]);
    }

    public function test_purchase_raising_regular_price_keeps_lower_promo()
    {
        $p = $this->product(500, 460);

        $this->purchase($p, 550)->assertStatus(201)->assertJsonPath('promo_reset', []);

        $this->assertEquals(550, (float) $p->fresh()->price);
        $this->assertEquals(460, (float) $p->fresh()->sale_price);
    }

    public function test_purchase_price_not_above_promo_resets_promo_and_warns()
    {
        $p = $this->product(500, 460);

        $this->purchase($p, 450)->assertStatus(201)->assertJsonPath('promo_reset.0', $p->name);

        $this->assertEquals(450, (float) $p->fresh()->price);
        $this->assertNull($p->fresh()->sale_price);
    }

    public function test_package_purchase_sets_package_price_not_unit_price()
    {
        $p = $this->product(50, null);
        $p->update(['package_unit' => 'уп', 'package_size' => 10, 'package_price' => 450]);

        $this->purchase($p, 480, true)->assertStatus(201);

        $this->assertEquals(50, (float) $p->fresh()->price);
        $this->assertEquals(480, (float) $p->fresh()->package_price);
    }
}
