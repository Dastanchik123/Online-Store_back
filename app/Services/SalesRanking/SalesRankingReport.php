<?php

namespace App\Services\SalesRanking;

use App\Http\Requests\SalesRankingRequest;
use App\Models\Category;
use App\Models\SelfServiceDevice;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Собирает ответы блоков страницы из SQL-агрегатов (SalesRankingQuery) и
 * арифметики (SalesRankingCalculator). Каждый публичный метод — один блок/эндпоинт;
 * результат кешируется на config('sales_ranking.cache_ttl') секунд с ключом,
 * включающим канал и все остальные параметры.
 */
class SalesRankingReport
{
    private ?array $categoryMap = null;

    public function __construct(private array $params, private SalesPeriod $period)
    {
    }

    // ───────────────────────── общие помощники ─────────────────────────

    /** Тот же отчёт с изменёнными параметрами (например, другой размер страницы). */
    public function withParams(array $override): self
    {
        return new self(array_merge($this->params, $override), $this->period);
    }

    private function channel(): string
    {
        return SalesRankingRequest::channelOf($this->params['channel'] ?? 'all');
    }

    private function cached(string $block, \Closure $build): array
    {
        $ttl = (int) config('sales_ranking.cache_ttl', 120);
        if ($ttl <= 0) {
            return $build();
        }
        // Даты периода в ключе: «сегодня» завтра — уже другой период
        $key = 'sales_ranking:' . $block . ':' . md5(json_encode([$this->params, $this->period->toArray()]));

        return Cache::remember($key, $ttl, $build);
    }

    private function query(array $override = []): SalesRankingQuery
    {
        return new SalesRankingQuery($this->period, array_merge([
            'channel'      => $this->channel(),
            'category_ids' => $this->expandedCategoryIds($this->params['categories'] ?? []),
            'search'       => $this->params['search'] ?? '',
            'terminal'     => $this->params['terminal'] ?? '',
        ], $override));
    }

    /** id => ['id','parent_id','name'] одним запросом. */
    private function categories(): array
    {
        return $this->categoryMap ??= Category::query()->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn ($c) => [$c->id => ['id' => $c->id, 'parent_id' => $c->parent_id, 'name' => $c->name]])
            ->all();
    }

    /** Выбранные категории + все их потомки. */
    private function expandedCategoryIds(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $children = [];
        foreach ($this->categories() as $c) {
            $children[$c['parent_id'] ?? 0][] = $c['id'];
        }
        $out   = [];
        $stack = $ids;
        while ($stack) {
            $id = array_pop($stack);
            if (isset($out[$id])) {
                continue;
            }
            $out[$id] = $id;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return array_values($out);
    }

    private static function f(mixed $v, int $d = 2): float
    {
        return round((float) $v, $d);
    }

    private function currency(): string
    {
        return Setting::where('key', 'currency_symbol')->value('value') ?: config('sales_ranking.currency', 'сом');
    }

    // ───────────────────────── форматирование строки товара ─────────────────────────

    /** Строка productList() → ответ API. $ctx — см. context(). */
    private function productRow(array $r, array $ctx): array
    {
        $units    = (float) $r['units'];
        $revenue  = (float) $r['revenue'];
        $velocity = SalesRankingCalculator::velocity($units, (float) $r['eff_days']);
        $stock    = $r['stock'] !== null ? (float) $r['stock'] : null;
        $cost     = (float) $r['cost'];
        $cats     = $this->categories();

        $pref = SalesRankingCalculator::preferenceIndex(
            (float) $r['ss_units'],
            (float) $r['ss_units'] + (float) $r['pos_units'],
            $ctx['overall_ss_units'],
            $ctx['overall_units']
        );
        $change    = SalesRankingCalculator::changePercent($units, (float) $r['prev_units']);
        $revChange = SalesRankingCalculator::changePercent($revenue, (float) $r['prev_revenue']);
        $days      = SalesRankingCalculator::daysOfStock($stock, $velocity);

        return [
            'id'            => (int) $r['product_id'],
            'name'          => $r['name'],
            'sku'           => $r['sku'],
            'category_id'   => $r['category_id'] !== null ? (int) $r['category_id'] : null,
            'category'      => $r['category_id'] !== null ? ($cats[$r['category_id']]['name'] ?? null) : null,
            'unit'          => $r['unit'],
            'units'         => self::f($units, 3),
            'prev_units'    => self::f($r['prev_units'], 3),
            'revenue'       => self::f($revenue),
            'prev_revenue'  => self::f($r['prev_revenue']),
            'orders'        => (int) $r['orders'],
            'share_units'   => self::f(SalesRankingCalculator::sharePercent($units, $ctx['units'])),
            'share_revenue' => self::f(SalesRankingCalculator::sharePercent($revenue, $ctx['revenue'])),
            'velocity'      => self::f($velocity, 3),
            'change_pct'    => $change === null ? null : self::f($change, 1),
            'revenue_change_pct' => $revChange === null ? null : self::f($revChange, 1),
            'stock'         => $stock,
            'days_of_stock' => $days === null ? null : self::f($days, 0),
            'ss_units'      => self::f($r['ss_units'], 3),
            'ss_revenue'    => self::f($r['ss_revenue']),
            'pos_units'     => self::f($r['pos_units'], 3),
            'pos_revenue'   => self::f($r['pos_revenue']),
            'ss_share'      => self::f(SalesRankingCalculator::sharePercent((float) $r['ss_units'], (float) $r['ss_units'] + (float) $r['pos_units']), 1),
            'preference_index' => $pref === null ? null : self::f($pref, 2),
            'profit'        => $ctx['has_cost'] && $cost > 0 ? self::f(SalesRankingCalculator::profit($revenue, $cost, true)) : null,
        ];
    }

    private ?array $contextMemo = null;

    /** Итоги области фильтров + общая доля самообслуживания (без фильтров товара). Считается один раз за запрос. */
    private function context(): array
    {
        if ($this->contextMemo !== null) {
            return $this->contextMemo;
        }
        $raw = $this->query()->totalsRaw();
        $sel = SalesRankingQuery::scopeTotals($raw, $this->channel());
        // Без фильтров товара «все продажи» — те же итоги: второй проход по данным не нужен
        $overall = empty($this->params['categories']) && ($this->params['search'] ?? '') === ''
            ? $raw
            : (new SalesRankingQuery($this->period, ['channel' => 'all', 'terminal' => $this->params['terminal'] ?? '']))->totalsRaw();
        $all = SalesRankingQuery::scopeTotals($overall, 'all');

        return $this->contextMemo = [
            'raw'              => $raw,
            'sel'              => $sel,
            'units'            => $sel['cur']['units'],
            'revenue'          => $sel['cur']['revenue'],
            'has_cost'         => $sel['has_cost'],
            'overall_units'    => $all['cur']['units'],
            'overall_ss_units' => $overall['cur']['self_service']['units'],
        ];
    }

    // ───────────────────────── a/b/f/h: обзор ─────────────────────────

    public function overview(): array
    {
        return $this->cached('overview', function () {
            $ctx = $this->context();
            $sel = $ctx['sel'];
            $raw = $ctx['raw'];

            $metric = function (float $cur, float $prev) {
                $c = SalesRankingCalculator::changePercent($cur, $prev);

                return ['value' => self::f($cur, 3), 'prev' => self::f($prev, 3), 'change_pct' => $c === null ? null : self::f($c, 1)];
            };

            $avgCur  = SalesRankingCalculator::averageCheck($sel['cur']['revenue'], $sel['cur']['orders']);
            $avgPrev = SalesRankingCalculator::averageCheck($sel['prev']['revenue'], $sel['prev']['orders']);

            // Доля канала в продажах. «Все» и самообслуживание → доля самообслуживания, обычная касса → её доля.
            $shareCh = $this->channel() === 'pos' ? 'pos' : 'self_service';
            $allTot  = SalesRankingQuery::scopeTotals($raw, 'all');
            $chShare = fn (string $p, string $m) => SalesRankingCalculator::sharePercent($raw[$p][$shareCh][$m], $allTot[$p][$m]);

            $q     = $this->query();
            $lists = $q->quickLists((int) config('sales_ranking.quick_list_size', 5));
            $quick = fn (array $rows) => array_map(fn ($r) => $this->quickRow($r, $ctx), $rows);

            $fast    = $quick($lists['fastest']);
            $growing = $quick($lists['growing']);
            $falling = $quick($lists['falling']);

            return [
                'period'   => $this->period->toArray(),
                'channel'  => $this->params['channel'] ?? 'all',
                'currency' => $this->currency(),
                'has_cost' => $sel['has_cost'],
                'kpi' => [
                    'revenue'       => $metric($sel['cur']['revenue'], $sel['prev']['revenue']),
                    'units'         => $metric($sel['cur']['units'], $sel['prev']['units']),
                    'orders'        => $metric((float) $sel['cur']['orders'], (float) $sel['prev']['orders']),
                    'average_check' => $metric($avgCur, $avgPrev),
                    'profit'        => $sel['has_cost'] ? $metric($sel['cur']['revenue'] - $sel['cur']['cost'], $sel['prev']['revenue'] - $sel['prev']['cost']) : null,
                ],
                'channel_share' => [
                    'channel'          => $shareCh === 'pos' ? 'cashier' : 'self_checkout',
                    'revenue_pct'      => self::f($chShare('cur', 'revenue'), 1),
                    'units_pct'        => self::f($chShare('cur', 'units'), 1),
                    'revenue_delta_pp' => self::f($chShare('cur', 'revenue') - $chShare('prev', 'revenue'), 1),
                    'units_delta_pp'   => self::f($chShare('cur', 'units') - $chShare('prev', 'units'), 1),
                    'has_prev'         => $allTot['prev']['units'] > 0,
                ],
                'channel_totals' => [
                    'cashier'       => ['units' => self::f($raw['cur']['pos']['units'], 3), 'revenue' => self::f($raw['cur']['pos']['revenue'])],
                    'self_checkout' => ['units' => self::f($raw['cur']['self_service']['units'], 3), 'revenue' => self::f($raw['cur']['self_service']['revenue'])],
                ],
                'quick'              => ['fastest' => $fast, 'growing' => $growing, 'falling' => $falling],
                'no_sales_count'     => $q->noSalesQuery()->count(),
                'channel_comparison' => $this->channelComparison(),
            ];
        });
    }

    private function quickRow(array $r, array $ctx): array
    {
        return array_intersect_key(
            $this->productRow($r, $ctx),
            array_flip(['id', 'name', 'unit', 'units', 'prev_units', 'velocity', 'change_pct', 'ss_share', 'revenue'])
        );
    }

    private function channelComparison(): array
    {
        $bucket = $this->period->comparisonBucket();
        $rows   = $this->query()->series($bucket, 'channel', null, null);
        $by     = [];
        foreach ($rows as $r) {
            $by[$r['grp']][$r['bucket']] = $r;
        }
        $out = [];
        foreach ($this->period->bucketKeys($bucket) as $k) {
            $pu = $by['pos'][$k]['units'] ?? 0;
            $su = $by['self_service'][$k]['units'] ?? 0;
            $out[] = [
                'bucket'          => $k,
                'cashier_units'   => self::f($pu, 3),
                'self_units'      => self::f($su, 3),
                'cashier_revenue' => self::f($by['pos'][$k]['revenue'] ?? 0),
                'self_revenue'    => self::f($by['self_service'][$k]['revenue'] ?? 0),
                'self_share_pct'  => self::f(SalesRankingCalculator::sharePercent($su, $pu + $su), 1),
            ];
        }

        return ['bucket' => $bucket, 'rows' => $out];
    }

    // ───────────────────────── c: динамика ─────────────────────────

    public function chart(): array
    {
        return $this->cached('chart', function () {
            $bucket = $this->period->chartBucket();
            $keys   = $this->period->bucketKeys($bucket);

            $by = [];
            foreach ($this->query()->series($bucket, 'channel') as $r) {
                $by[$r['grp']][$r['bucket']] = $r;
            }
            $points = [];
            foreach ($keys as $k) {
                $points[] = [
                    'bucket'          => $k,
                    'cashier_units'   => self::f($by['pos'][$k]['units'] ?? 0, 3),
                    'self_units'      => self::f($by['self_service'][$k]['units'] ?? 0, 3),
                    'cashier_revenue' => self::f($by['pos'][$k]['revenue'] ?? 0),
                    'self_revenue'    => self::f($by['self_service'][$k]['revenue'] ?? 0),
                ];
            }

            return [
                'period'  => $this->period->toArray(),
                'bucket'  => $bucket,
                'points'  => $points,
                'compare' => $this->compareSeries($bucket, $keys),
            ];
        });
    }

    private function compareSeries(string $bucket, array $keys): array
    {
        $out = [];
        $q   = $this->query();

        if ($pids = $this->params['compare_products'] ?? []) {
            $names = DB::table('products')->whereIn('id', $pids)->pluck('name', 'id');
            $by    = [];
            foreach ($q->series($bucket, 'product', $pids) as $r) {
                $by[$r['grp']][$r['bucket']] = $r;
            }
            foreach ($pids as $id) {
                $out[] = [
                    'type' => 'product', 'id' => $id, 'name' => $names[$id] ?? ('#' . $id),
                    'units'   => array_map(fn ($k) => self::f($by[$id][$k]['units'] ?? 0, 3), $keys),
                    'revenue' => array_map(fn ($k) => self::f($by[$id][$k]['revenue'] ?? 0), $keys),
                ];
            }
        }

        if ($cids = $this->params['compare_categories'] ?? []) {
            $cats      = $this->categories();
            $leafToSel = [];
            foreach ($cids as $cid) {
                foreach ($this->expandedCategoryIds([$cid]) as $leaf) {
                    $leafToSel[$leaf] = $cid;
                }
            }
            $by = [];
            foreach ($q->series($bucket, 'category', array_keys($leafToSel)) as $r) {
                $sel = $leafToSel[$r['grp']] ?? null;
                if ($sel === null) {
                    continue;
                }
                $by[$sel][$r['bucket']]['units']   = ($by[$sel][$r['bucket']]['units'] ?? 0) + $r['units'];
                $by[$sel][$r['bucket']]['revenue'] = ($by[$sel][$r['bucket']]['revenue'] ?? 0) + $r['revenue'];
            }
            foreach ($cids as $id) {
                $out[] = [
                    'type' => 'category', 'id' => $id, 'name' => $cats[$id]['name'] ?? ('#' . $id),
                    'units'   => array_map(fn ($k) => self::f($by[$id][$k]['units'] ?? 0, 3), $keys),
                    'revenue' => array_map(fn ($k) => self::f($by[$id][$k]['revenue'] ?? 0), $keys),
                ];
            }
        }

        return $out;
    }

    // ───────────────────────── d: таблица товаров ─────────────────────────

    public function products(bool $export = false): array
    {
        $build = function () use ($export) {
            $ctx      = $this->context();
            $onlySold = $this->params['only_sold'] ?? true;
            $perPage  = $export ? (int) config('sales_ranking.export_max_rows', 50000) : max(1, min(100, (int) ($this->params['per_page'] ?? 20)));
            $page     = $export ? 1 : max(1, (int) ($this->params['page'] ?? 1));

            $qb = $this->query()->productList($onlySold);
            SalesRankingQuery::applySort($qb, $this->params['sort'] ?? 'units', $this->params['dir'] ?? 'desc');
            // Общее число строк — оконной функцией в том же запросе (без второго прохода по данным)
            $rows  = $qb->addSelect(DB::raw('COUNT(*) OVER () AS total_rows'))->forPage($page, $perPage)->get()->map(fn ($r) => (array) $r)->all();
            $total = $rows ? (int) $rows[0]['total_rows'] : ($page > 1 ? $this->query()->productList($onlySold)->count() : 0);

            $bucket = $this->period->chartBucket();
            $spark  = $export ? [] : $this->query()->sparklines(array_map(fn ($r) => (int) $r['product_id'], $rows), $bucket);

            $data = [];
            foreach ($rows as $i => $r) {
                $row          = $this->productRow($r, $ctx);
                $row['rank']  = ($page - 1) * $perPage + $i + 1;
                $row['spark'] = $spark[(int) $r['product_id']] ?? [];
                $data[]       = $row;
            }

            return [
                'data'      => $data,
                'total'     => $total,
                'page'      => $page,
                'per_page'  => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'totals'    => ['units' => self::f($ctx['units'], 3), 'revenue' => self::f($ctx['revenue'])],
                'has_cost'  => $ctx['has_cost'],
                'bucket'    => $bucket,
                'buckets'   => $this->period->bucketKeys($bucket),
                'currency'  => $this->currency(),
            ];
        };

        return $export ? $build() : $this->cached('products', $build);
    }

    // ───────────────────────── e: касса самообслуживания ─────────────────────────

    public function selfService(string $sort = 'units'): array
    {
        $sort = in_array($sort, ['units', 'revenue', 'velocity'], true) ? $sort : 'units';

        return $this->cached('self_service:' . $sort, function () use ($sort) {
            // Канал зафиксирован — фильтр канала страницы здесь не действует
            $q        = $this->query(['channel' => 'self_service']);
            $ctx      = $this->context();
            $ssTotals = SalesRankingQuery::scopeTotals($ctx['raw'], 'self_service');   // итоги по каналам уже посчитаны в context()
            $ctx['units']   = $ssTotals['cur']['units'];
            $ctx['revenue'] = $ssTotals['cur']['revenue'];

            $limit = (int) config('sales_ranking.self_service_top', 20);
            $rows  = SalesRankingQuery::applySort($q->productList(true), $sort, 'desc')->limit($limit)->get()->map(fn ($r) => (array) $r)->all();
            $ranks = (new SalesRankingQuery($this->period, ['channel' => 'all', 'terminal' => $this->params['terminal'] ?? '']))
                ->overallRanks(array_map(fn ($r) => (int) $r['product_id'], $rows));

            $top = [];
            foreach ($rows as $i => $r) {
                $row   = $this->productRow($r, $ctx);
                $top[] = [
                    'rank'         => $i + 1,
                    'id'           => $row['id'],
                    'name'         => $row['name'],
                    'unit'         => $row['unit'],
                    'ss_units'     => $row['units'],
                    'ss_revenue'   => $row['revenue'],
                    'velocity'     => $row['velocity'],
                    'share_of_self_service' => $row['share_units'],
                    'overall_rank' => isset($ranks[$r['product_id']]) ? (int) $ranks[$r['product_id']] : null,
                ];
            }

            $ov     = $this->context();   // уже посчитан выше — без повторного прохода
            $minVol = (int) config('sales_ranking.preference_min_volume', 10);
            $size   = (int) config('sales_ranking.preference_list_size', 10);
            $prefQ  = new SalesRankingQuery($this->period, ['channel' => 'all', 'terminal' => $this->params['terminal'] ?? '']);
            $prefs  = $prefQ->preferenceLists($minVol, $size);
            $mkPref = fn (bool $selfFirst) => array_map(function ($r) use ($ov) {
                $row = $this->productRow($r, $ov);

                return [
                    'id' => $row['id'], 'name' => $row['name'], 'unit' => $row['unit'],
                    'units' => $row['units'], 'ss_units' => $row['ss_units'], 'pos_units' => $row['pos_units'],
                    'ss_share' => $row['ss_share'], 'preference_index' => $row['preference_index'],
                ];
            }, $selfFirst ? $prefs['self'] : $prefs['cashier']);

            return [
                'period'     => $this->period->toArray(),
                'sort'       => $sort,
                'total'      => ['units' => self::f($ssTotals['cur']['units'], 3), 'revenue' => self::f($ssTotals['cur']['revenue'])],
                'top'        => $top,
                'prefer_self_service' => $mkPref(true),
                'prefer_cashier'      => $mkPref(false),
                'min_volume' => $minVol,
                'overall_self_share_pct' => self::f(SalesRankingCalculator::sharePercent($ov['overall_ss_units'], $ov['overall_units']), 1),
            ];
        });
    }

    // ───────────────────────── g: категории ─────────────────────────

    public function categoriesBlock(): array
    {
        return $this->cached('categories', function () {
            $q       = $this->query();
            $rows    = $q->categoryRows();
            $leaders = $q->categoryLeaders();
            $cats    = $this->categories();

            // Цепочка «категория → родитель → … → корень»; 0 — товары без категории
            $chain = function (?int $id) use ($cats): array {
                $out  = [];
                $seen = [];
                while ($id !== null && isset($cats[$id]) && ! isset($seen[$id])) {
                    $out[]     = $id;
                    $seen[$id] = true;
                    $id        = $cats[$id]['parent_id'];
                }

                return $out ?: [0];
            };
            $blank = fn () => ['units' => 0, 'prev_units' => 0, 'revenue' => 0, 'prev_revenue' => 0, 'ss_units' => 0, 'ss_revenue' => 0, 'products_sold' => 0, 'leader' => null, 'ss_leader' => null];

            $acc = [];
            foreach ($rows as $r) {
                foreach ($chain($r['category_id'] !== null ? (int) $r['category_id'] : null) as $id) {
                    $acc[$id] ??= $blank();
                    foreach (['units', 'prev_units', 'revenue', 'prev_revenue', 'ss_units', 'ss_revenue', 'products_sold'] as $m) {
                        $acc[$id][$m] += (float) $r[$m];
                    }
                }
            }
            foreach ($leaders as $l) {
                foreach ($chain($l['category_id'] !== null ? (int) $l['category_id'] : null) as $id) {
                    $acc[$id] ??= $blank();
                    if ((int) $l['rn'] === 1 && ($acc[$id]['leader'] === null || (float) $l['units'] > $acc[$id]['leader']['units'])) {
                        $acc[$id]['leader'] = ['id' => (int) $l['product_id'], 'name' => $l['name'], 'units' => (float) $l['units'], 'unit' => $l['unit']];
                    }
                    if ((int) $l['rn_ss'] === 1 && (float) $l['ss_units'] > 0 && ($acc[$id]['ss_leader'] === null || (float) $l['ss_units'] > $acc[$id]['ss_leader']['units'])) {
                        $acc[$id]['ss_leader'] = ['id' => (int) $l['product_id'], 'name' => $l['name'], 'units' => (float) $l['ss_units'], 'unit' => $l['unit']];
                    }
                }
            }

            $parentOf = fn ($id) => $id === 0 ? null : ($cats[$id]['parent_id'] ?? null);

            // Итого — по корням (у каждого листа продажи уже добавлены во всех предков)
            $totalUnits   = 0.0;
            $totalRevenue = 0.0;
            foreach ($acc as $id => $a) {
                if ($parentOf($id) === null || ! isset($cats[$parentOf($id)])) {
                    $totalUnits   += $a['units'];
                    $totalRevenue += $a['revenue'];
                }
            }

            $visible = array_filter($acc, fn ($a) => $a['units'] > 0 || $a['prev_units'] > 0);
            $kids    = [];
            foreach ($visible as $id => $a) {
                $p = $parentOf($id);
                $kids[($p !== null && isset($visible[$p])) ? $p : -1][] = $id;
            }
            $sortKids = function (array $ids) use ($visible) {
                usort($ids, fn ($a, $b) => $visible[$b]['units'] <=> $visible[$a]['units'] ?: $visible[$b]['revenue'] <=> $visible[$a]['revenue']);

                return $ids;
            };

            $out  = [];
            $walk = function (int $parent, int $depth) use (&$walk, &$out, $kids, $visible, $cats, $sortKids, $totalUnits, $totalRevenue) {
                foreach ($sortKids($kids[$parent] ?? []) as $id) {
                    $a = $visible[$id];
                    $c = SalesRankingCalculator::changePercent($a['units'], $a['prev_units']);
                    $out[] = [
                        'id'              => $id ?: null,
                        'parent_id'       => $depth > 0 ? $parent : null,
                        'depth'           => $depth,
                        'name'            => $id === 0 ? 'Без категории' : ($cats[$id]['name'] ?? ('#' . $id)),
                        'has_children'    => ! empty($kids[$id]),
                        'products_sold'   => (int) $a['products_sold'],
                        'units'           => self::f($a['units'], 3),
                        'revenue'         => self::f($a['revenue']),
                        'prev_units'      => self::f($a['prev_units'], 3),
                        'share_units'     => self::f(SalesRankingCalculator::sharePercent($a['units'], $totalUnits), 1),
                        'share_revenue'   => self::f(SalesRankingCalculator::sharePercent($a['revenue'], $totalRevenue), 1),
                        'change_pct'      => $c === null ? null : self::f($c, 1),
                        'ss_units'        => self::f($a['ss_units'], 3),
                        'ss_revenue'      => self::f($a['ss_revenue']),
                        'cashier_units'   => self::f($a['units'] - $a['ss_units'], 3),
                        'cashier_revenue' => self::f($a['revenue'] - $a['ss_revenue']),
                        'ss_share'        => self::f(SalesRankingCalculator::sharePercent($a['ss_units'], $a['units']), 1),
                        'leader'          => $a['leader'],
                        'ss_leader'       => $a['ss_leader'],
                    ];
                    $walk($id, $depth + 1);
                }
            };
            $walk(-1, 0);

            return [
                'period' => $this->period->toArray(),
                'totals' => ['units' => self::f($totalUnits, 3), 'revenue' => self::f($totalRevenue)],
                'rows'   => $out,
            ];
        });
    }

    // ───────────────────────── i: тепловая карта ─────────────────────────

    public function heatmap(): array
    {
        return $this->cached('heatmap', function () {
            $ch     = SalesRankingRequest::channelOf($this->params['heatmap_channel'] ?? 'all');
            $bucket = $this->period->comparisonBucket();
            $keys   = $this->period->bucketKeys($bucket);
            $q      = $this->query(['channel' => $ch]);

            $top = SalesRankingQuery::applySort($q->productList(true), 'units', 'desc')
                ->limit((int) config('sales_ranking.heatmap_rows', 20))->get();
            $ids = $top->pluck('product_id')->map(fn ($v) => (int) $v)->all();

            $by = [];
            foreach ($q->series($bucket, 'product', $ids, $ch === 'all' ? null : $ch) as $r) {
                $by[(int) $r['grp']][$r['bucket']] = $r['units'];
            }

            $max = 0;
            $out = [];
            foreach ($top as $t) {
                $cells = array_map(fn ($k) => self::f($by[(int) $t->product_id][$k] ?? 0, 3), $keys);
                $max   = max($max, max($cells ?: [0]));
                $out[] = ['id' => (int) $t->product_id, 'name' => $t->name, 'unit' => $t->unit, 'total' => self::f($t->units, 3), 'cells' => $cells];
            }

            return ['bucket' => $bucket, 'buckets' => $keys, 'channel' => $this->params['heatmap_channel'] ?? 'all', 'max' => $max, 'rows' => $out];
        });
    }

    // ───────────────────────── боковая панель товара ─────────────────────────

    public function productDetail(int $productId): ?array
    {
        $result = $this->cached('product:' . $productId, function () use ($productId) {
            // Панель всегда показывает оба канала — фильтры канала/категорий не действуют
            $q = new SalesRankingQuery($this->period, ['channel' => 'all', 'terminal' => $this->params['terminal'] ?? '']);

            $row = $q->productList(false)->where('u.product_id', $productId)->first();
            if (! $row) {
                return ['found' => false];
            }

            $raw = $q->totalsRaw();
            $all = SalesRankingQuery::scopeTotals($raw, 'all');
            $ctx = [
                'units'            => $all['cur']['units'],
                'revenue'          => $all['cur']['revenue'],
                'has_cost'         => $all['has_cost'],
                'overall_units'    => $all['cur']['units'],
                'overall_ss_units' => $raw['cur']['self_service']['units'],
            ];

            $bucket = $this->period->chartBucket();
            $by     = [];
            foreach ($q->series($bucket, 'channel', [$productId], null, false) as $r) {
                $by[$r['grp']][$r['bucket']] = $r;
            }
            $periods = array_map(fn ($k) => [
                'bucket'          => $k,
                'cashier_units'   => self::f($by['pos'][$k]['units'] ?? 0, 3),
                'cashier_revenue' => self::f($by['pos'][$k]['revenue'] ?? 0),
                'self_units'      => self::f($by['self_service'][$k]['units'] ?? 0, 3),
                'self_revenue'    => self::f($by['self_service'][$k]['revenue'] ?? 0),
            ], $this->period->bucketKeys($bucket));

            $rank = $q->overallRanks([$productId]);

            return [
                'found'        => true,
                'product'      => $this->productRow((array) $row, $ctx),
                'overall_rank' => isset($rank[$productId]) ? (int) $rank[$productId] : null,
                'bucket'       => $bucket,
                'periods'      => $periods,
                'overall_self_share_pct' => self::f(SalesRankingCalculator::sharePercent($ctx['overall_ss_units'], $ctx['overall_units']), 1),
            ];
        });

        return $result['found'] ? $result : null;
    }

    // ───────────────────────── f: товары без продаж ─────────────────────────

    public function noSales(): array
    {
        return $this->cached('no_sales', function () {
            $perPage = max(1, min(100, (int) ($this->params['per_page'] ?? 20)));
            $page    = max(1, (int) ($this->params['page'] ?? 1));
            $qb      = $this->query()->noSalesQuery();
            $total   = (clone $qb)->count();
            $rows    = $qb->orderBy('p.name')->orderBy('p.id')->forPage($page, $perPage)->get(['p.id', 'p.name', 'p.sku', 'p.category_id', 'p.stock_quantity', 'p.unit']);
            $cats    = $this->categories();

            return [
                'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage)),
                'data'  => $rows->map(fn ($r) => [
                    'id' => (int) $r->id, 'name' => $r->name, 'sku' => $r->sku,
                    'category' => $cats[$r->category_id]['name'] ?? null,
                    'stock' => $r->stock_quantity !== null ? (float) $r->stock_quantity : null, 'unit' => $r->unit,
                ])->all(),
            ];
        });
    }

    // ───────────────────────── справочники фильтров ─────────────────────────

    public function filterOptions(): array
    {
        $terminals = SelfServiceDevice::query()->whereNull('revoked_at')->orderBy('terminal_id')->get(['terminal_id', 'label'])
            ->map(fn ($d) => ['id' => $d->terminal_id, 'label' => $d->label ?: $d->terminal_id])->unique('id')->values()->all();

        return [
            'categories' => array_values($this->categories()),
            'terminals'  => $terminals,
            'currency'   => $this->currency(),
            // У товара нет бренда и поставщика, в системе одна точка продаж, а
            // обычная касса не пишет свой id в заказ — эти фильтры не показываются.
            'has_brand'    => false,
            'has_supplier' => false,
            'has_stores'   => false,
            'min_volume'   => (int) config('sales_ranking.preference_min_volume', 10),
        ];
    }

    // ───────────────────────── экспорт ─────────────────────────

    /** @return array{0: array, 1: array} [заголовки, строки] — те же числа, что в таблице на экране. */
    public function exportTable(): array
    {
        $res     = $this->products(true);
        $compare = (bool) ($this->params['compare'] ?? true);
        $both    = ($this->params['channel'] ?? 'all') === 'all';
        $channelLabel = match ($this->params['channel'] ?? 'all') {
            'cashier' => 'Обычная касса', 'self_checkout' => 'Касса самообслуживания', default => 'Все каналы',
        };

        $head = ['Место', 'Товар', 'Артикул', 'Категория', 'Канал', 'Продано', 'Ед.', 'Выручка'];
        if ($res['has_cost']) {
            $head[] = 'Прибыль';
        }
        array_push($head, 'Доля выручки, %', 'Доля количества, %', 'Заказов', 'Скорость, ед./день');
        if ($compare) {
            array_push($head, 'Изменение, %', 'Прошлый период: продано', 'Прошлый период: выручка');
        }
        array_push($head, 'Остаток', 'Хватит на, дн.');
        if ($both) {
            array_push($head, 'Обычная касса: продано', 'Обычная касса: выручка', 'Самообслуживание: продано', 'Самообслуживание: выручка');
        }
        array_push($head, 'Доля самообслуживания, %', 'Индекс предпочтения');

        $rows = [];
        foreach ($res['data'] as $r) {
            $line = [$r['rank'], $r['name'], $r['sku'], $r['category'], $channelLabel, $r['units'], $r['unit'], $r['revenue']];
            if ($res['has_cost']) {
                $line[] = $r['profit'];
            }
            array_push($line, $r['share_revenue'], $r['share_units'], $r['orders'], $r['velocity']);
            if ($compare) {
                array_push($line, $r['change_pct'], $r['prev_units'], $r['prev_revenue']);
            }
            array_push($line, $r['stock'], $r['days_of_stock']);
            if ($both) {
                array_push($line, $r['pos_units'], $r['pos_revenue'], $r['ss_units'], $r['ss_revenue']);
            }
            array_push($line, $r['ss_share'], $r['preference_index']);
            $rows[] = $line;
        }

        return [$head, $rows];
    }
}
