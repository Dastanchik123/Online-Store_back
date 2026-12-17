<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosArticleSearchTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        RolePermission::create(['role' => 'cashier', 'permission' => 'pos.access']);

        return User::factory()->create(['role' => 'cashier']);
    }

    public function test_numeric_query_finds_product_by_id_first(): void
    {
        $target = Product::factory()->create(['name' => 'Гвозди', 'sku' => '2000000000011', 'is_active' => true]);
        // Название содержит цифры запроса — должно идти после точного артикула.
        $other = Product::factory()->create(['name' => "Болт {$target->id}", 'is_active' => true]);

        $res = $this->actingAs($this->cashier())->getJson('/api/pos/products/search?q=' . $target->id);

        $res->assertOk();
        $this->assertSame($target->id, $res->json('0.id'));
        $this->assertContains($other->id, array_column($res->json(), 'id'));
    }

    public function test_inactive_product_not_found_by_id(): void
    {
        $p = Product::factory()->create(['is_active' => false]);

        $res = $this->actingAs($this->cashier())->getJson('/api/pos/products/search?q=' . $p->id);

        $this->assertNotContains($p->id, array_column($res->json(), 'id'));
    }
}
