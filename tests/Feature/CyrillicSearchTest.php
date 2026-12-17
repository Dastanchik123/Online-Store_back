<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\TextSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Поиск по-русски без учёта регистра и с опечатками. Раньше на Postgres
 * с локалью C «цемент» не находил «Цемент», а «цемнт» не находил ничего.
 */
class CyrillicSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Цемент Кызыл-кыя', 'Грунтовка 5л', 'Краска BERGER 1л', 'Монтажная пена Akfix', 'Ёрш для унитаза', 'Молоток 450гр'] as $name) {
            Product::factory()->create(['name' => $name, 'is_active' => true, 'description' => null]);
        }
    }

    private function catalog(string $search): array
    {
        return collect($this->getJson('/api/products?' . http_build_query(['search' => $search]))
            ->assertOk()->json('data'))->pluck('name')->all();
    }

    public function test_catalog_search_ignores_case_for_cyrillic()
    {
        $this->assertSame(['Цемент Кызыл-кыя'], $this->catalog('цемент'));
        $this->assertSame(['Цемент Кызыл-кыя'], $this->catalog('ЦЕМЕНТ'));
        $this->assertSame(['Краска BERGER 1л'], $this->catalog('berger'));
        $this->assertSame(['Ёрш для унитаза'], $this->catalog('ерш'));
    }

    public function test_catalog_search_tolerates_typos_and_word_order()
    {
        $this->assertSame(['Цемент Кызыл-кыя'], $this->catalog('цемнт'));
        $this->assertSame(['Грунтовка 5л'], $this->catalog('грнтовка'));
        $this->assertSame(['Краска BERGER 1л'], $this->catalog('краскаа'));
        $this->assertSame(['Монтажная пена Akfix'], $this->catalog('пена монтажн'));
        $this->assertSame([], $this->catalog('кирпич'));
    }

    public function test_strict_admin_search_ignores_case_and_falls_back_to_similar()
    {
        $names = fn ($q) => collect($this->getJson('/api/products?' . http_build_query(['search' => $q, 'search_strict' => 1]))
            ->json('data'))->pluck('name')->all();

        $this->assertSame(['Молоток 450гр'], $names('МОЛОТОК'));
        // Точного нет — показываем близкое, но не мусор
        $this->assertSame(['Молоток 450гр'], $names('молоткк'));
        $this->assertSame([], $names('кирпич'));
        $this->assertSame([], TextSearch::productIds('кирпич'));
    }

    public function test_pos_search_ignores_case_and_typos()
    {
        RolePermission::create(['role' => 'cashier', 'permission' => 'pos.access']);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $names = fn ($q) => collect($this->actingAs($cashier)->getJson('/api/pos/products/search?q=' . urlencode($q))
            ->assertOk()->json())->pluck('name')->all();

        $this->assertSame(['Молоток 450гр'], $names('молоток'));
        $this->assertSame(['Молоток 450гр'], $names('малоток'));
    }

    public function test_distance_counts_letters_not_bytes()
    {
        $this->assertSame(1, TextSearch::distance('цемнт', 'цемент'));
        $this->assertSame(0, TextSearch::distance('клей', 'клей'));
        $this->assertSame('ерш клей', TextSearch::normalize('  ЁРШ   Клей '));
    }
}
