<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReturnAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $status, string $payment): array
    {
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 100, 'sale_price' => null, 'purchase_price' => 60, 'sales_count' => 4]);
        $order   = Order::create([
            'user_id' => User::factory()->create()->id, 'status' => $status, 'payment_status' => $payment,
            'payment_method' => 'cash', 'channel' => Order::CHANNEL_ONLINE, 'subtotal' => 100, 'total' => 100,
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'product_sku' => $product->sku, 'quantity' => 1, 'price' => 100, 'total' => 100,
        ]);
        if ($payment === 'paid') {
            FinancialTransaction::create(['type' => 'income', 'amount' => 100, 'category' => 'sale', 'payment_method' => 'cash', 'trackable_type' => Order::class, 'trackable_id' => $order->id]);
        }

        return [$order, $item, $product];
    }

    public function test_unpaid_pending_order_cannot_be_returned(): void
    {
        [$order, $item] = $this->order('pending', 'pending');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson("/api/orders/{$order->id}/return-items", ['items' => [['id' => $item->id, 'quantity' => 1]]])
            ->assertStatus(422);
        $this->assertSame(0, FinancialTransaction::where('category', 'refund')->count());
    }

    public function test_return_rolls_back_sales_count_and_retry_with_same_key_pays_once(): void
    {
        [$order, $item, $product] = $this->order('delivered', 'paid');
        $admin = User::factory()->create(['role' => 'admin']);
        $url   = "/api/orders/{$order->id}/return-items";
        $body  = ['items' => [['id' => $item->id, 'quantity' => 1]]];

        $this->actingAs($admin)->postJson($url, $body, ['Idempotency-Key' => 'ret-1'])->assertOk();
        $this->actingAs($admin)->postJson($url, $body, ['Idempotency-Key' => 'ret-1'])->assertOk();

        $this->assertEquals(1, FinancialTransaction::where('category', 'refund')->count());
        $this->assertEquals(3, $product->fresh()->sales_count);
        $this->assertEquals(6, $product->fresh()->stock_quantity);
    }
}
