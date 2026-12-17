<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Покупатель вводит код купона как удобно: «qatest10» = «QATEST10». */
class CouponCodeCaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_coupon_is_found_regardless_of_case()
    {
        Coupon::create(['code' => 'QATEST10', 'type' => 'percent', 'value' => 10, 'min_order_amount' => 0, 'is_active' => true]);
        // Старый купон, заведённый строчными (до приведения к верхнему регистру)
        Coupon::create(['code' => 'зима', 'type' => 'fixed', 'value' => 50, 'min_order_amount' => 0, 'is_active' => true]);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($customer)->postJson('/api/coupons/validate', ['code' => ' qatest10 ', 'amount' => 100])
            ->assertOk()->assertJson(['valid' => true, 'code' => 'QATEST10']);
        $this->actingAs($customer)->postJson('/api/coupons/validate', ['code' => 'ЗИМА', 'amount' => 100])
            ->assertOk()->assertJson(['valid' => true]);
        $this->actingAs($customer)->postJson('/api/coupons/validate', ['code' => 'nope', 'amount' => 100])
            ->assertNotFound();
    }

    public function test_new_coupon_code_is_stored_uppercase_and_unique_ignoring_case()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $payload = ['type' => 'percent', 'value' => 5, 'is_active' => true];

        $this->actingAs($admin)->postJson('/api/coupons', $payload + ['code' => 'новый5'])->assertCreated();
        $this->assertDatabaseHas('coupons', ['code' => 'НОВЫЙ5']);

        $this->actingAs($admin)->postJson('/api/coupons', $payload + ['code' => 'НОВЫЙ5'])->assertStatus(422);
    }
}
