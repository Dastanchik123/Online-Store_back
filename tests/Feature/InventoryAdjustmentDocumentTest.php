<?php

namespace Tests\Feature;

use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\StockDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryAdjustmentDocumentTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        RolePermission::firstOrCreate(['role' => 'purchaser', 'permission' => 'inventory.manage']);

        return User::factory()->create(['role' => 'purchaser']);
    }

    public function test_manual_surplus_creates_receipt_document_immediately(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 2]);

        $this->actingAs($user)->postJson('/api/inventory/adjustments', [
            'product_id'   => $product->id,
            'new_quantity' => 5,
            'reason'       => 'Найдено на складе',
        ])->assertCreated();

        $this->assertEquals(5, $product->fresh()->stock_quantity);

        $document = StockDocument::firstOrFail();
        $this->assertEquals(StockDocument::TYPE_RECEIPT, $document->type);
        $this->assertEquals('Найдено на складе', $document->notes);
        $this->assertEquals(3, $document->items->firstOrFail()->quantity);

        $adjustment = InventoryAdjustment::firstOrFail();
        $this->assertEquals($document->id, $adjustment->reference_id);
    }

    public function test_manual_shortage_creates_write_off_document(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 10]);

        $this->actingAs($user)->postJson('/api/inventory/adjustments', [
            'product_id'   => $product->id,
            'new_quantity' => 7,
            'reason'       => 'Брак / Повреждение',
        ])->assertCreated();

        $document = StockDocument::firstOrFail();
        $this->assertEquals(StockDocument::TYPE_WRITE_OFF, $document->type);
        $this->assertEquals(3, $document->items->firstOrFail()->quantity);
    }

    public function test_adjustment_without_change_creates_no_document(): void
    {
        $user    = $this->staff();
        $product = Product::factory()->create(['stock_quantity' => 4]);

        $this->actingAs($user)->postJson('/api/inventory/adjustments', [
            'product_id'   => $product->id,
            'new_quantity' => 4,
            'reason'       => 'Проверка',
        ])->assertCreated();

        $this->assertDatabaseCount('stock_documents', 0);
    }
}
