<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderInvoiceAccessTest extends TestCase
{
    use RefreshDatabase;

    private function orderOf(User $customer): Order
    {
        return Order::create([
            'user_id' => $customer->id, 'order_number' => 'S-1', 'status' => 'pending',
            'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100,
            'currency' => 'KGS', 'payment_method' => 'cash',
        ]);
    }

    public function test_customer_downloads_invoice_of_own_order()
    {
        $customer = User::factory()->create(['role' => 'user']);
        $order = $this->orderOf($customer);

        $response = $this->actingAs($customer)->get("/api/reports/order/{$order->id}");

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_customer_cannot_see_someone_elses_invoice()
    {
        $order = $this->orderOf(User::factory()->create(['role' => 'user']));
        $stranger = User::factory()->create(['role' => 'user']);

        $this->actingAs($stranger)->getJson("/api/reports/order/{$order->id}")->assertNotFound();
        $this->actingAs($stranger)->getJson("/api/reports/order/{$order->uuid}")->assertNotFound();
        // Остальные печатные формы остаются только для сотрудников
        $this->actingAs($stranger)->getJson("/api/reports/order/{$order->id}/thermal")->assertForbidden();
    }

    public function test_guest_cannot_download_invoice()
    {
        $order = $this->orderOf(User::factory()->create(['role' => 'user']));

        $this->getJson("/api/reports/order/{$order->id}")->assertUnauthorized();
    }

    public function test_staff_still_downloads_any_invoice()
    {
        $order = $this->orderOf(User::factory()->create(['role' => 'user']));
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier)->get("/api/reports/order/{$order->id}")->assertOk();
    }
}
