<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Страница «Рейтинг продаж». Набор данных нарочно включает скидку заказа,
 * частичный возврат, отменённый/ожидающий/онлайн-заказ и товар, созданный
 * внутри периода — чтобы проверялись выражения, а не тривиальная сумма.
 *
 * Период 30d при «сейчас» = 02.12.2026 15:00: 03.11 – 02.12 (30 дней),
 * предыдущий: 04.10 – 02.11.
 */
class SalesRankingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $cola;
    private Product $chips;
    private Product $pen;
    private Product $unsold;
    private Category $food;
    private Category $drinks;
    private Category $snacks;
    private Category $other;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'Asia/Bishkek'));
        config(['sales_ranking.cache_ttl' => 0, 'sales_ranking.preference_min_volume' => 5]);

        $this->admin = User::factory()->create(['role' => 'admin']);

        $this->food   = Category::factory()->create(['name' => 'Еда']);
        $this->drinks = Category::factory()->create(['name' => 'Напитки', 'parent_id' => $this->food->id]);
        $this->snacks = Category::factory()->create(['name' => 'Снеки', 'parent_id' => $this->food->id]);
        $this->other  = Category::factory()->create(['name' => 'Прочее']);

        $mk = fn (string $name, Category $c, float $stock, string $created) => tap(Product::factory()->create([
            'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)) . '-1', 'category_id' => $c->id,
            'stock_quantity' => $stock, 'purchase_price' => 40,
        ]), fn ($p) => DB::table('products')->where('id', $p->id)->update(['created_at' => $created]));

        $this->cola   = $mk('Cola', $this->drinks, 30, '2026-01-01 10:00:00');
        $this->chips  = $mk('Chips', $this->snacks, 20, '2026-01-01 10:00:00');
        $this->pen    = $mk('Pen', $this->other, 5, '2026-11-28 09:00:00'); // создан внутри периода
        $this->unsold = $mk('Unsold', $this->snacks, 9, '2026-01-01 10:00:00');

        // O1 касса: Cola 4 + Chips 2, скидка заказа 10% (50 из 500)
        $this->order('pos', '2026-11-20 12:00:00', 500, 50, [[$this->cola, 4, 400, 0], [$this->chips, 2, 100, 0]]);
        // O2 самообслуживание: Cola 6
        $this->order('self_service', '2026-11-25 12:00:00', 600, 0, [[$this->cola, 6, 600, 0]]);
        // O3 самообслуживание: Chips 10 + Pen 2
        $this->order('self_service', '2026-12-01 12:00:00', 600, 0, [[$this->chips, 10, 500, 0], [$this->pen, 2, 100, 0]]);
        // O4 касса: Cola 2, один возвращён
        $this->order('pos', '2026-12-01 13:00:00', 200, 0, [[$this->cola, 2, 200, 1]]);
        // Не продажи: отменён, ожидает оплаты, онлайн
        $this->order('pos', '2026-12-01 14:00:00', 100, 0, [[$this->cola, 1, 100, 0]], 'cancelled', 'failed');
        $this->order('self_service', '2026-12-01 15:00:00', 100, 0, [[$this->cola, 1, 100, 0]], 'pending', 'pending');
        $this->order('online', '2026-12-01 10:00:00', 50, 0, [[$this->cola, 1, 50, 0]]);
        // Предыдущий период: Cola 5 на кассе
        $this->order('pos', '2026-10-20 12:00:00', 500, 0, [[$this->cola, 5, 500, 0]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<int, array{0: Product, 1: float, 2: float, 3: float}> $lines */
    private function order(string $channel, string $at, float $subtotal, float $discount, array $lines, string $status = 'delivered', string $pay = 'paid'): Order
    {
        $order = Order::create([
            'channel' => $channel, 'status' => $status, 'payment_status' => $pay,
            'subtotal' => $subtotal, 'discount' => $discount, 'total' => $subtotal - $discount, 'currency' => 'SOM',
            'terminal_id' => $channel === 'self_service' ? 'SS1' : null,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $at, 'updated_at' => $at]);

        foreach ($lines as [$product, $qty, $total, $refunded]) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'product_sku' => $product->sku,
                'quantity' => $qty, 'refunded_quantity' => $refunded, 'price' => $total / $qty, 'total' => $total,
                // Себестоимость строки по партиям: 40 за штуку
                'purchase_price' => 40, 'cost_amount' => 40 * $qty, 'unit' => 'шт', 'is_package' => false,
            ]);
        }

        return $order;
    }

    private function api(string $path, array $params = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->getJson('/api/reports/sales-ranking/' . $path . '?' . http_build_query($params + ['preset' => '30d']));
    }

    public function test_requires_reports_view_permission(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager)->getJson('/api/reports/sales-ranking/overview')->assertStatus(403);

        RolePermission::create(['role' => 'manager', 'permission' => 'reports.view']);
        $this->actingAs($manager)->getJson('/api/reports/sales-ranking/overview')->assertOk();
    }

    public function test_cashier_plus_self_checkout_equals_total_and_excludes_non_sales(): void
    {
        $all  = $this->api('overview')->assertOk()->json();
        $pos  = $this->api('overview', ['channel' => 'cashier'])->assertOk()->json();
        $self = $this->api('overview', ['channel' => 'self_checkout'])->assertOk()->json();

        // Скидка 10% на O1 и возврат 1 из 2 по O4 учтены: 460+90 на кассе, 600+600 на самообслуживании
        $this->assertEquals(1750, $all['kpi']['revenue']['value']);
        $this->assertEquals(25, $all['kpi']['units']['value']);
        $this->assertEquals(4, $all['kpi']['orders']['value']);
        $this->assertEquals(437.5, $all['kpi']['average_check']['value']);

        $this->assertEquals(550, $pos['kpi']['revenue']['value']);
        $this->assertEquals(7, $pos['kpi']['units']['value']);
        $this->assertEquals(1200, $self['kpi']['revenue']['value']);
        $this->assertEquals(18, $self['kpi']['units']['value']);

        $this->assertEquals($all['kpi']['revenue']['value'], $pos['kpi']['revenue']['value'] + $self['kpi']['revenue']['value']);
        $this->assertEquals($all['kpi']['units']['value'], $pos['kpi']['units']['value'] + $self['kpi']['units']['value']);
        $this->assertEquals($all['kpi']['orders']['value'], $pos['kpi']['orders']['value'] + $self['kpi']['orders']['value']);

        // Разбивка каналов в обзоре и на графике сходится с общей выручкой
        $this->assertEquals(550, $all['channel_totals']['cashier']['revenue']);
        $this->assertEquals(1200, $all['channel_totals']['self_checkout']['revenue']);
        $chart = $this->api('chart')->assertOk()->json();
        $this->assertEquals(1750, round(array_sum(array_map(fn ($p) => $p['cashier_revenue'] + $p['self_revenue'], $chart['points'])), 2));
        $this->assertEquals(25, round(array_sum(array_map(fn ($p) => $p['cashier_units'] + $p['self_units'], $chart['points'])), 3));
        $this->assertSame('day', $chart['bucket']);
        $this->assertCount(30, $chart['points']);
    }

    public function test_products_sum_equals_categories_sum_equals_kpi(): void
    {
        $kpi      = $this->api('overview')->json('kpi');
        $products = $this->api('products', ['per_page' => 100])->assertOk()->json();
        $cats     = $this->api('categories')->assertOk()->json();

        $this->assertEquals($kpi['revenue']['value'], round(array_sum(array_column($products['data'], 'revenue')), 2));
        $this->assertEquals($kpi['units']['value'], round(array_sum(array_column($products['data'], 'units')), 3));

        $roots = array_filter($cats['rows'], fn ($r) => $r['depth'] === 0);
        $this->assertEquals($kpi['revenue']['value'], round(array_sum(array_column($roots, 'revenue')), 2));
        $this->assertEquals($kpi['units']['value'], round(array_sum(array_column($roots, 'units')), 3));
        $this->assertEquals($kpi['revenue']['value'], $cats['totals']['revenue']);

        // Родитель = сумма подкатегорий
        $byName = collect($cats['rows'])->keyBy('name');
        $this->assertEquals(1650, $byName['Еда']['revenue']);
        $this->assertEquals(1060, $byName['Напитки']['revenue']);
        $this->assertEquals(590, $byName['Снеки']['revenue']);
        $this->assertEquals(1, $byName['Напитки']['depth']);
        $this->assertTrue($byName['Еда']['has_children']);
        $this->assertSame('Cola', $byName['Напитки']['leader']['name']);
        $this->assertSame('Chips', $byName['Еда']['leader']['name']);      // лидер родителя — лучший из детей
        $this->assertSame('Chips', $byName['Еда']['ss_leader']['name']);
        $this->assertSame(2, $byName['Еда']['products_sold']);
    }

    public function test_product_metrics_velocity_stock_change_and_channel_split(): void
    {
        $rows = collect($this->api('products', ['per_page' => 100])->json('data'))->keyBy('name');

        $cola = $rows['Cola'];
        $this->assertEquals(11, $cola['units']);
        $this->assertEquals(1060, $cola['revenue']);
        $this->assertEquals(5, $cola['pos_units']);
        $this->assertEquals(460, $cola['pos_revenue']);
        $this->assertEquals(6, $cola['ss_units']);
        $this->assertEquals(600, $cola['ss_revenue']);
        $this->assertEquals(round(11 / 30, 3), $cola['velocity']);
        $this->assertEquals(120.0, $cola['change_pct']);          // 5 → 11
        $this->assertEquals(round(30 / (11 / 30), 0), $cola['days_of_stock']);
        $this->assertEquals(54.5, $cola['ss_share']);
        $this->assertEquals(60.6, round($cola['share_revenue'], 1));
        $this->assertEquals(3, $cola['orders']);                 // O1, O2, O4
        $this->assertEquals(round(1060 - 40 * 11, 2), $cola['profit']);

        // Товар, созданный внутри периода, делится на дни с даты создания (28.11–02.12 = 5 дней)
        $this->assertEquals(0.4, $rows['Pen']['velocity']);
        $this->assertNull($rows['Pen']['change_pct']);           // в прошлом периоде продаж не было

        // Индекс предпочтения: доля SS у Chips 10/12 против 18/25 в целом
        $this->assertEquals(round((10 / 12) / (18 / 25), 2), $rows['Chips']['preference_index']);

        // Сортировка по скорости (Chips и Pen по 0.4 — при равенстве выше тот, у кого больше штук) и пагинация на сервере
        $byVelocity = $this->api('products', ['sort' => 'velocity', 'per_page' => 2])->json();
        $this->assertSame(['Chips', 'Pen'], array_column($byVelocity['data'], 'name'));
        $this->assertEquals(3, $byVelocity['total']);
        $this->assertEquals(2, $byVelocity['last_page']);
        $this->assertEquals([1, 2], array_column($byVelocity['data'], 'rank'));
        $page2 = $this->api('products', ['sort' => 'velocity', 'per_page' => 2, 'page' => 2])->json('data');
        $this->assertSame(['Cola'], array_column($page2, 'name'));
        $this->assertEquals(3, $page2[0]['rank']);

        // Спарклайн: по одному значению на день периода, сумма = продано
        $this->assertCount(30, $cola['spark']);
        $this->assertEquals(11, round(array_sum($cola['spark']), 3));
    }

    public function test_self_checkout_block_ignores_channel_filter_and_ranks_products(): void
    {
        foreach (['all', 'cashier', 'self_checkout'] as $channel) {
            $res = $this->api('self-service', ['channel' => $channel])->assertOk()->json();
            $this->assertSame(['Chips', 'Cola', 'Pen'], array_column($res['top'], 'name'), $channel);
        }

        $res = $this->api('self-service')->json();
        $chips = $res['top'][0];
        $this->assertEquals(10, $chips['ss_units']);
        $this->assertEquals(500, $chips['ss_revenue']);
        $this->assertEquals(55.6, round($chips['share_of_self_service'], 1));   // 10 из 18
        $this->assertEquals(1, $chips['overall_rank']);                         // 12 шт. — больше всех
        $this->assertEquals(2, $res['top'][1]['overall_rank']);                 // Cola 11 шт.

        $byRevenue = $this->api('self-service', ['sort' => 'revenue'])->json('top');
        $this->assertSame('Cola', $byRevenue[0]['name']);                       // 600 > 500

        // Списки предпочтения с порогом объёма (config: 5)
        $this->assertSame('Chips', $res['prefer_self_service'][0]['name']);
        $this->assertSame('Cola', $res['prefer_cashier'][0]['name']);
        $this->assertNotContains('Pen', array_column($res['prefer_self_service'], 'name')); // 2 шт. < порога
        $this->assertEquals(72.0, $res['overall_self_share_pct']);
    }

    public function test_quick_slices_and_no_sales(): void
    {
        $o = $this->api('overview')->json();
        $this->assertSame('Chips', $o['quick']['fastest'][0]['name']);
        $this->assertSame(['Cola'], array_column($o['quick']['growing'], 'name'));
        $this->assertSame([], $o['quick']['falling']);
        $this->assertEquals(1, $o['no_sales_count']);

        $ns = $this->api('no-sales')->assertOk()->json();
        $this->assertSame(['Unsold'], array_column($ns['data'], 'name'));

        // Товары без продаж видны в таблице, если выключить «только с продажами»
        $all = $this->api('products', ['only_sold' => 0, 'per_page' => 100])->json();
        $this->assertEquals(4, $all['total']);
        $this->assertContains('Unsold', array_column($all['data'], 'name'));
    }

    public function test_filters_category_search_and_no_selfservice_sales(): void
    {
        $byCat = $this->api('products', ['categories' => [$this->food->id]])->json();
        $this->assertEqualsCanonicalizing(['Cola', 'Chips'], array_column($byCat['data'], 'name'));   // родитель включает подкатегории
        $this->assertEquals(1650, $this->api('overview', ['categories' => [$this->food->id]])->json('kpi.revenue.value'));

        $bySku = $this->api('products', ['search' => 'pen'])->json('data');
        $this->assertSame(['Pen'], array_column($bySku, 'name'));

        // Канал без продаж: период, где нет самообслуживания
        $none = $this->api('overview', ['preset' => 'custom', 'date_from' => '2026-11-01', 'date_to' => '2026-11-10', 'channel' => 'self_checkout'])->json();
        $this->assertEquals(0, $none['kpi']['revenue']['value']);
        $this->assertEquals(0, $none['kpi']['orders']['value']);
        $this->assertNull($none['kpi']['revenue']['change_pct']);
    }

    public function test_product_detail_and_heatmap(): void
    {
        $d = $this->api('products/' . $this->cola->id)->assertOk()->json();
        $this->assertSame('Cola', $d['product']['name']);
        $this->assertEquals(2, $d['overall_rank']);
        $this->assertCount(30, $d['periods']);
        $this->assertEquals(11, round(array_sum(array_map(fn ($p) => $p['cashier_units'] + $p['self_units'], $d['periods'])), 3));

        // Товар без продаж за период открывается с нулями, несуществующий — 404
        $this->assertEquals(0, $this->api('products/' . $this->unsold->id)->assertOk()->json('product.units'));
        $this->api('products/99999')->assertStatus(404);

        $h = $this->api('heatmap')->assertOk()->json();
        $this->assertSame('week', $h['bucket']);
        $this->assertSame('Chips', $h['rows'][0]['name']);
        $this->assertEquals(12, round(array_sum($h['rows'][0]['cells']), 3));
        $self = $this->api('heatmap', ['heatmap_channel' => 'self_checkout'])->json();
        $this->assertEquals(10, round(array_sum($self['rows'][0]['cells']), 3));
    }

    public function test_chart_compare_series_limit_and_content(): void
    {
        $res = $this->api('chart', ['compare_products' => [$this->cola->id], 'compare_categories' => [$this->food->id]])->assertOk()->json();
        $this->assertCount(2, $res['compare']);
        $this->assertEquals(11, round(array_sum($res['compare'][0]['units']), 3));
        $this->assertEquals(23, round(array_sum($res['compare'][1]['units']), 3));   // Еда = Cola + Chips

        $this->api('chart', ['compare_products' => [1, 2, 3, 4, 5, 6]])->assertStatus(422);
    }

    public function test_validation_rejects_bad_input(): void
    {
        $this->api('overview', ['channel' => 'online'])->assertStatus(422);
        $this->api('overview', ['preset' => 'custom'])->assertStatus(422);
        $this->api('overview', ['preset' => 'custom', 'date_from' => '2026-11-10', 'date_to' => '2026-11-01'])->assertStatus(422);
        $this->api('products', ['sort' => 'password'])->assertStatus(422);
    }

    public function test_export_matches_screen(): void
    {
        $screen = $this->api('products', ['per_page' => 100])->json('data');

        $csv = $this->actingAs($this->admin)->get('/api/reports/sales-ranking/export?preset=30d&format=csv');
        $csv->assertOk();
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', ltrim($csv->getContent(), "\xEF\xBB\xBF")))));
        $this->assertStringContainsString('Канал', $lines[0]);
        $this->assertStringContainsString('Самообслуживание: продано', $lines[0]);    // режим «Все» → разбивка по каналам
        $this->assertCount(count($screen) + 1, $lines);
        $this->assertStringContainsString($screen[0]['name'], $lines[1]);
        $this->assertStringContainsString('Все каналы', $lines[1]);

        // На одном канале колонок разбивки нет, а в колонке «Канал» — выбранный канал
        $one = $this->actingAs($this->admin)->get('/api/reports/sales-ranking/export?preset=30d&format=csv&channel=cashier')->getContent();
        $this->assertStringNotContainsString('Самообслуживание: продано', $one);
        $this->assertStringContainsString('Обычная касса', $one);

        $xlsx = $this->actingAs($this->admin)->get('/api/reports/sales-ranking/export?preset=30d&format=xlsx');
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->headers->get('Content-Type'));
        $this->assertSame('PK', substr($xlsx->getContent(), 0, 2));
    }

    public function test_pdf_export_is_a_landscape_pdf(): void
    {
        $res = $this->actingAs($this->admin)->get('/api/reports/sales-ranking/export?preset=30d&format=pdf');
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $pdf = $res->getContent();
        $this->assertSame('%PDF', substr($pdf, 0, 4));
        // A4 альбомная: MediaBox [0 0 841.89 595.28] — ширина больше высоты
        $this->assertMatchesRegularExpression('/MediaBox\s*\[0\.000 0\.000 841\.890 595\.280\]/', $pdf);
    }
}
