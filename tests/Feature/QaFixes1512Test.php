<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Исправления по ручной проверке 14–15.12.2026. */
class QaFixes1512Test extends TestCase
{
    use RefreshDatabase;

    private function order(string $status, string $payment, int $qty = 2): array
    {
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 100, 'sale_price' => null, 'purchase_price' => 60]);
        $order   = Order::create([
            'user_id' => User::factory()->create(['role' => 'user'])->id, 'status' => $status, 'payment_status' => $payment,
            'payment_method' => 'cash', 'channel' => Order::CHANNEL_ONLINE, 'subtotal' => 100 * $qty, 'total' => 100 * $qty,
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'product_sku' => $product->sku, 'quantity' => $qty, 'price' => 100, 'total' => 100 * $qty,
        ]);
        if ($payment === 'paid') {
            FinancialTransaction::create(['type' => 'income', 'amount' => 100 * $qty, 'category' => 'sale', 'payment_method' => 'cash', 'trackable_type' => Order::class, 'trackable_id' => $order->id]);
        }

        return [$order, $item];
    }

    public function test_partial_return_keeps_status_full_return_marks_order_refunded(): void
    {
        [$order, $item] = $this->order('delivered', 'paid');
        $admin = User::factory()->create(['role' => 'admin']);
        $url   = "/api/orders/{$order->id}/return-items";

        $this->actingAs($admin)->postJson($url, ['items' => [['id' => $item->id, 'quantity' => 1]]])->assertOk();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);

        $this->actingAs($admin)->postJson($url, ['items' => [['id' => $item->id, 'quantity' => 1]]])->assertOk();
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertEquals(200, FinancialTransaction::where('category', 'refund')->sum('amount'));
    }

    public function test_handing_out_with_payment_creates_no_debt(): void
    {
        [$order] = $this->order('shipped', 'pending', 1);
        $admin = User::factory()->create(['role' => 'admin']);

        // Кнопка «Оплачен и выдан» в очереди заказов
        $this->actingAs($admin)->putJson("/api/orders/{$order->id}", [
            'status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash',
        ])->assertOk();

        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(0, CustomerDebt::where('order_id', $order->id)->where('remaining_amount', '>', 0)->count());
    }

    public function test_handing_out_without_payment_records_debt(): void
    {
        [$order] = $this->order('shipped', 'pending', 1);
        $admin = User::factory()->create(['role' => 'admin']);

        // Кнопка «В долг» (после подтверждения)
        $this->actingAs($admin)->putJson("/api/orders/{$order->id}", [
            'status' => 'delivered', 'payment_status' => 'pending', 'payment_method' => 'cash',
        ])->assertOk();

        $this->assertEquals(100, CustomerDebt::where('order_id', $order->id)->value('remaining_amount'));
    }
}
