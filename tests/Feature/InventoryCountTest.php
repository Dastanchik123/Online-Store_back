<?php

namespace Tests\Feature;

use App\Models\InventoryCount;
use App\Models\InventoryCountItem;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\StockDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryCountTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        RolePermission::firstOrCreate(['role' => 'purchaser', 'permission' => 'inventory.manage']);

        return User::factory()->create(['role' => 'purchaser']);
    }

    private function countItem(User $user, Product $product, ?float $counted)
    {
        return $this->actingAs($user)->putJson('/api/inventory/count/items', [
            'product_id'       => $product->id,
            'counted_quantity' => $counted,
        ]);
    }

    public function test_counting_saves_draft_without_changing_stock(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $this->countItem($user, $product, 7)->assertOk();

        $this->assertEquals(10, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_count_items', ['product_id' => $product->id, 'counted_quantity' => 7]);
    }

    public function test_apply_writes_off_shortage_and_receipts_surplus(): void
    {
        $user    = $this->staff();
        $less    = Product::factory()->create(['stock_quantity' => 10]); // факт 7 → списание 3
        $more    = Product::factory()->create(['stock_quantity' => 2]);  // факт 5 → приход 3
        $same    = Product::factory()->create(['stock_quantity' => 4]);  // совпало → документов нет

        $this->countItem($user, $less, 7);
        $this->countItem($user, $more, 5);
        $this->countItem($user, $same, 4);

        $response = $this->actingAs($user)->postJson('/api/inventory/count/apply', ['notes' => 'Инвентаризация 05.12']);
        $response->assertOk();

        $this->assertEquals(7, $less->fresh()->stock_quantity);
        $this->assertEquals(5, $more->fresh()->stock_quantity);
        $this->assertEquals(4, $same->fresh()->stock_quantity);

        $writeOff = StockDocument::where('type', StockDocument::TYPE_WRITE_OFF)->firstOrFail();
        $receipt  = StockDocument::where('type', StockDocument::TYPE_RECEIPT)->firstOrFail();

        $this->assertEquals('Инвентаризация 05.12', $writeOff->notes);
        $this->assertEquals(3, $writeOff->items->firstOrFail()->quantity);
        $this->assertEquals($less->id, $writeOff->items->firstOrFail()->product_id);
        $this->assertEquals(3, $receipt->items->firstOrFail()->quantity);
        $this->assertEquals($more->id, $receipt->items->firstOrFail()->product_id);

        $this->assertDatabaseCount('stock_documents', 2);
        $this->assertEquals(InventoryCount::STATUS_APPLIED, InventoryCount::firstOrFail()->status);
    }

    public function test_apply_twice_is_rejected_and_creates_nothing_new(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $this->countItem($user, $product, 8);
        $this->actingAs($user)->postJson('/api/inventory/count/apply')->assertOk();
        $this->actingAs($user)->postJson('/api/inventory/count/apply')->assertStatus(422);

        $this->assertDatabaseCount('stock_documents', 1);
    }

    public function test_apply_uses_stock_at_apply_time_not_at_count_time(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $this->countItem($user, $product, 8);
        // Во время подсчёта продали 2 шт. — факт 8 уже учитывает это, списывать нечего
        $product->update(['stock_quantity' => 8]);

        $this->actingAs($user)->postJson('/api/inventory/count/apply')->assertOk();

        $this->assertDatabaseCount('stock_documents', 0);
        $this->assertEquals(8, $product->fresh()->stock_quantity);
    }

    public function test_clearing_a_counted_item_removes_it_from_draft(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $this->countItem($user, $product, 6);
        $this->countItem($user, $product, null);

        $this->assertDatabaseMissing('inventory_count_items', ['product_id' => $product->id]);
    }

    public function test_apply_without_items_is_rejected(): void
    {
        $user = $this->staff();

        $this->actingAs($user)->postJson('/api/inventory/count/apply')->assertStatus(422);
        $this->assertEquals(0, InventoryCountItem::count());
    }
}
