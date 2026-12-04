<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeightedLabelPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $role, array $permissions): User
    {
        foreach ($permissions as $permission) {
            RolePermission::create(['role' => $role, 'permission' => $permission]);
        }

        return User::factory()->create(['role' => $role]);
    }

    private function generate(User $user, Product $product)
    {
        return $this->actingAs($user)
            ->postJson("/api/products/{$product->id}/weighted-barcode", ['weight_kg' => 1.5]);
    }

    public function test_cashier_with_label_permission_can_generate_without_product_editing()
    {
        $cashier = $this->userWith('cashier', ['pos.access', 'labels.print_weighted']);
        $product = Product::factory()->create(['is_weighted' => true]);

        $this->generate($cashier, $product)->assertOk()->assertJsonStructure(['code', 'weight_kg']);
    }

    public function test_generation_is_forbidden_without_label_permission()
    {
        // Права на редактирование товаров самого по себе уже недостаточно
        $user = $this->userWith('manager', ['products.view', 'products.edit']);
        $product = Product::factory()->create(['is_weighted' => true]);

        $this->generate($user, $product)->assertForbidden();
    }

    public function test_migration_grants_permission_to_roles_that_edit_products()
    {
        $manager = $this->userWith('manager', ['products.edit']);
        $cashier = $this->userWith('cashier', ['pos.access']);
        $product = Product::factory()->create(['is_weighted' => true]);

        // Роли уже есть в базе — как на работающем магазине в момент обновления
        $migration = require database_path('migrations/2026_12_03_000001_add_weighted_label_permission.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, RolePermission::where('permission', 'labels.print_weighted')->count());
        $this->generate($manager, $product)->assertOk();
        $this->generate($cashier, $product)->assertForbidden();
    }

    public function test_catalog_can_be_filtered_to_weighted_products()
    {
        $weighted = Product::factory()->create(['is_weighted' => true, 'is_active' => true]);
        Product::factory()->create(['is_weighted' => false, 'is_active' => true]);

        $response = $this->getJson('/api/products?is_weighted=1&is_active=1&per_page=-1&fields=list');

        $response->assertOk();
        $this->assertSame([$weighted->id], array_column($response->json('data'), 'id'));
    }
}
