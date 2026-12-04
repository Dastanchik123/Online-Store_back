<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RolePermission;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockDocumentListTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        RolePermission::firstOrCreate(['role' => 'purchaser', 'permission' => 'inventory.manage']);

        return User::factory()->create(['role' => 'purchaser']);
    }

    private function document(User $user, string $type, string $date): void
    {
        $product  = Product::factory()->create();
        $document = StockDocument::create(['type' => $type, 'user_id' => $user->id]);
        $document->forceFill(['created_at' => $date, 'updated_at' => $date])->save();

        StockDocumentItem::create([
            'stock_document_id' => $document->id,
            'product_id'        => $product->id,
            'quantity'          => 1,
        ]);
    }

    public function test_list_filters_by_type_and_date_range(): void
    {
        $user = $this->staff();
        $this->document($user, StockDocument::TYPE_WRITE_OFF, '2026-12-01 10:00:00');
        $this->document($user, StockDocument::TYPE_RECEIPT, '2026-12-02 10:00:00');
        $this->document($user, StockDocument::TYPE_WRITE_OFF, '2026-12-05 10:00:00');

        $writeOffs = $this->actingAs($user)->getJson('/api/stock-documents?type=write_off')->assertOk();
        $this->assertCount(2, $writeOffs->json('data'));

        $range = $this->actingAs($user)
            ->getJson('/api/stock-documents?date_from=2026-12-02&date_to=2026-12-03')
            ->assertOk();
        $this->assertCount(1, $range->json('data'));
        $this->assertEquals(StockDocument::TYPE_RECEIPT, $range->json('data.0.type'));
    }
}
