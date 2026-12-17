<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Обычная (не в долг) продажа на клиента: попадает в его заказы и находится
// поиском по имени и телефону на странице «Продажи кассы».
class PosSaleCustomerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_for_customer_is_found_by_name_and_phone(): void
    {
        $admin    = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'user', 'name' => 'Айгуль Тестова', 'phone' => '+996555123456']);
        $product  = Product::factory()->create(['stock_quantity' => 10, 'price' => 500, 'sale_price' => null, 'purchase_price' => 0]);

        $sale = $this->actingAs($admin)->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 500]],
            'cash_amount' => 500,
            'user_id'     => $customer->id,
        ]);
        $sale->assertStatus(201);
        $this->assertDatabaseHas('orders', ['id' => $sale->json('order_id') ?? $sale->json('id'), 'user_id' => $customer->id]);

        // Гостевая продажа не должна попадать в выдачу по клиенту
        $this->actingAs($admin)->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 500]],
            'cash_amount' => 500,
        ])->assertStatus(201);

        foreach (['Айгуль', '555123', '0555 12 34 56', '+996555123456'] as $term) {
            $res = $this->actingAs($admin)->getJson('/api/orders?source=pos&search=' . urlencode($term));
            $res->assertOk();
            $this->assertCount(1, $res->json('data'), "поиск «{$term}»");
            $this->assertSame($customer->id, $res->json('data.0.user.id'));
        }
    }

    public function test_customer_can_be_set_and_cleared_on_existing_sale(): void
    {
        $admin    = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'user']);
        $product  = Product::factory()->create(['stock_quantity' => 10, 'price' => 500, 'sale_price' => null, 'purchase_price' => 0]);

        $sale = $this->actingAs($admin)->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 500]],
            'cash_amount' => 500,
        ])->assertStatus(201);
        $orderId = $sale->json('order_id') ?? $sale->json('id');

        $this->actingAs($admin)->putJson("/api/orders/{$orderId}/customer", ['user_id' => $customer->id])
            ->assertOk()->assertJsonPath('user.id', $customer->id);
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'user_id' => $customer->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.customer_changed', 'auditable_id' => $orderId]);

        // Сотрудник — не клиент
        $this->actingAs($admin)->putJson("/api/orders/{$orderId}/customer", ['user_id' => $admin->id])->assertStatus(422);

        $this->actingAs($admin)->putJson("/api/orders/{$orderId}/customer", ['user_id' => null])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'user_id' => null]);

        // Без права orders.edit менять нельзя
        $user = User::factory()->create(['role' => 'user']);
        $this->actingAs($user)->putJson("/api/orders/{$orderId}/customer", ['user_id' => $customer->id])->assertStatus(403);
    }
}
