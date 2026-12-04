<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosPriceOverrideTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(array $permissions): User
    {
        RolePermission::where('role', 'cashier')->delete();
        foreach ($permissions as $permission) {
            RolePermission::create(['role' => 'cashier', 'permission' => $permission]);
        }

        return User::factory()->create(['role' => 'cashier']);
    }

    private function product(): Product
    {
        return Product::factory()->create(['stock_quantity' => 10, 'price' => 1000, 'sale_price' => null, 'purchase_price' => 500]);
    }

    private function sale(User $cashier, Product $product, float $price, array $extra = [])
    {
        return $this->actingAs($cashier)->postJson('/api/pos/sales', array_merge([
            'items'           => [['product_id' => $product->id, 'quantity' => 2, 'price' => $price]],
            'cash_amount'     => $price * 2,
            'transfer_amount' => 0,
        ], $extra));
    }

    public function test_changed_price_is_stored_in_order_item_and_total()
    {
        $product = $this->product();

        $this->sale($this->cashier(['pos.access', 'pos.change_price']), $product, 800)->assertStatus(201);

        $item = OrderItem::first();
        $this->assertEquals(800, (float) $item->price);
        $this->assertEquals(1600, (float) $item->total);
        $this->assertEquals(1600, (float) Order::first()->total);
        // Каталожная цена товара не должна меняться из-за продажи
        $this->assertEquals(1000, (float) $product->fresh()->price);
    }

    public function test_changed_price_without_permission_is_rejected_and_nothing_saved()
    {
        $this->sale($this->cashier(['pos.access']), $this->product(), 800)->assertStatus(422);

        $this->assertEquals(0, Order::count());
        $this->assertEquals(0, OrderItem::count());
    }

    public function test_price_below_cost_is_rejected_even_with_permission()
    {
        $this->sale($this->cashier(['pos.access', 'pos.change_price']), $this->product(), 400)->assertStatus(422);

        $this->assertEquals(0, Order::count());
    }

    public function test_changed_price_and_manual_discount_combine_in_saved_total()
    {
        $product = $this->product();
        $cashier = $this->cashier(['pos.access', 'pos.change_price', 'pos.discount']);

        $this->sale($cashier, $product, 800, ['manual_discount' => 100, 'cash_amount' => 1500])->assertStatus(201);

        $order = Order::first();
        $this->assertEquals(800, (float) OrderItem::first()->price);
        $this->assertEquals(100, (float) $order->manual_discount);
        $this->assertEquals(1500, (float) $order->total);
    }
}
