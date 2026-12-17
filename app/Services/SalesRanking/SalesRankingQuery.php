<?php

namespace App\Services\SalesRanking;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SQL-часть страницы «Рейтинг продаж». Все суммы считаются GROUP BY на стороне
 * БД и ВСЕГДА одними и теми же выражениями (units/revenue/cost ниже): KPI,
 * товары, категории, графики и экспорт обязаны сходиться копейка в копейку.
 *
 * Что считается продажей: заказы каналов pos и self_service, не удалённые
 * (DB::table не знает про SoftDeletes — условие явное), не в статусах
 * pending/cancelled/refunded. Онлайн-заказы в рейтинг не входят: «Все» =
 * обычная касса + самообслуживание.
 *
 * Выручка позиции = сумма строки − доля скидки заказа (купон + ручная скидка
 * размазаны пропорционально строкам) − возвращённая часть. Количество — в
 * базовых единицах (упаковка × размер упаковки), как списывается остаток.
 */
class SalesRankingQuery
{
    public const CH_POS     = 'pos';
    public const CH_SELF    = 'self_service';
    public const IN_STORE   = [self::CH_POS, self::CH_SELF];
    public const EXCLUDED_STATUSES = ['pending', 'cancelled', 'refunded'];

    /**
     * @param array{channel?:string,category_ids?:array,search?:?string,terminal?:?string} $filters
     *        channel: all|pos|self_service
     */
    public function __construct(private SalesPeriod $period, private array $filters = [])
    {
    }

    public function period(): SalesPeriod
    {
        return $this->period;
    }

    public function withFilters(array $filters): self
    {
        return new self($this->period, $filters);
    }

    public function mergeFilters(array $filters): self
    {
        return new self($this->period, array_merge($this->filters, $filters));
    }

    // ───────────────────────── SQL-выражения ─────────────────────────

    /** Нетто-количество строки в единицах заказа (без возвратов). */
    public static function netQtySql(): string
    {
        return '(oi.quantity - oi.refunded_quantity)';
    }

    /** Нетто-количество в базовых единицах товара. */
    public static function unitsSql(): string
    {
        return self::netQtySql()
            . ' * (CASE WHEN oi.is_package AND COALESCE(p.package_size, 0) > 0 THEN p.package_size ELSE 1 END)';
    }

    /** Выручка строки с учётом скидки заказа и частичного возврата. */
    public static function revenueSql(): string
    {
        return 'COALESCE(oi.total'
            . ' * (1 - COALESCE(o.discount * 1.0 / NULLIF(o.subtotal, 0), 0))'
            . ' * ' . self::netQtySql() . ' * 1.0 / NULLIF(oi.quantity, 0), 0)';
    }

    public static function costSql(): string
    {
        // Себестоимость по партиям (ФИФО) — тот же расчёт, что в ProfitReport
        return 'COALESCE(' . \App\Services\Reports\ProfitReport::costSql() . ', 0)';
    }

    public static function bucketSql(string $bucket, string $col = 'o.created_at'): string
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            return match ($bucket) {
                'hour'  => "strftime('%Y-%m-%d %H:00', $col)",
                'week'  => "date($col, 'weekday 0', '-6 days')",
                'month' => "strftime('%Y-%m', $col)",
                default => "strftime('%Y-%m-%d', $col)",
            };
        }

        if ($driver === 'mysql') {
            return match ($bucket) {
                'hour'  => "DATE_FORMAT($col, '%Y-%m-%d %H:00')",
                'week'  => "DATE_FORMAT(DATE_SUB(DATE($col), INTERVAL WEEKDAY($col) DAY), '%Y-%m-%d')",
                'month' => "DATE_FORMAT($col, '%Y-%m')",
                default => "DATE_FORMAT($col, '%Y-%m-%d')",
            };
        }

        return match ($bucket) {
            'hour'  => "(to_char($col, 'YYYY-MM-DD HH24') || ':00')",
            'week'  => "to_char(date_trunc('week', $col), 'YYYY-MM-DD')",
            'month' => "to_char($col, 'YYYY-MM')",
            default => "to_char($col, 'YYYY-MM-DD')",
        };
    }

    /** Календарные дни от даты $col до конца периода включительно (целое число). */
    private function daysFromSql(string $col): string
    {
        $end    = $this->period->end->toDateString();
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'sqlite' => "CAST(julianday('$end') - julianday(date($col)) + 1 AS INTEGER)",
            'mysql'  => "(DATEDIFF('$end', $col) + 1)",
            default  => "(CAST('$end' AS date) - CAST($col AS date) + 1)",
        };
    }

    /** Дней «жизни» товара в периоде: с даты создания, если он появился позже начала. Зеркало SalesRankingCalculator::effectiveDays. */
    private function effectiveDaysSql(): string
    {
        $d     = $this->period->days;
        $start = $this->period->sqlStart();
        $dd    = $this->daysFromSql('MAX(p.created_at)');

        return "CASE WHEN MAX(p.created_at) > '$start' AND $dd >= 1 THEN (CASE WHEN $dd > $d THEN $d ELSE $dd END) ELSE $d END";
    }

    private function cur(): string
    {
        return "(o.created_at >= '{$this->period->sqlStart()}' AND o.created_at <= '{$this->period->sqlEnd()}')";
    }

    private function prev(): string
    {
        return "(o.created_at >= '{$this->period->sqlPrevStart()}' AND o.created_at < '{$this->period->sqlStart()}')";
    }

    private function sumIf(string $cond, string $expr): string
    {
        return "COALESCE(SUM(CASE WHEN $cond THEN $expr ELSE 0 END), 0)";
    }

    // ───────────────────────── построение запросов ─────────────────────────

    private function channel(): ?string
    {
        $ch = $this->filters['channel'] ?? 'all';

        return in_array($ch, self::IN_STORE, true) ? $ch : null;
    }

    /** Условия на заказ (работает и для Builder, и для JoinClause). */
    private function applyOrderScope($q, ?string $channel, bool $includePrev = true): void
    {
        $from = $includePrev ? $this->period->sqlPrevStart() : $this->period->sqlStart();

        $q->whereNull('o.deleted_at')
            ->whereIn('o.channel', $channel ? [$channel] : self::IN_STORE)
            ->whereNotIn('o.status', self::EXCLUDED_STATUSES)
            ->where('o.created_at', '>=', $from)
            ->where('o.created_at', '<=', $this->period->sqlEnd());

        if (! empty($this->filters['terminal'])) {
            $q->where('o.terminal_id', $this->filters['terminal']);
        }
    }

    private function applyProductFilters($q, bool $hasLines = true): void
    {
        if (! empty($this->filters['category_ids'])) {
            $q->whereIn('p.category_id', $this->filters['category_ids']);
        }

        $search = trim((string) ($this->filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)) . '%';
            $q->where(function ($w) use ($like, $hasLines) {
                $w->whereRaw("LOWER(p.name) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(p.sku) LIKE ? ESCAPE '\\'", [$like]);
                if ($hasLines) {
                    $w->orWhereRaw("LOWER(oi.product_name) LIKE ? ESCAPE '\\'", [$like]);
                }
            });
        }
    }

    /**
     * Строки продаж. $channel: null — оба канала; $useChannelFilter —
     * подставить канал из фильтров (иначе берётся $channel как есть).
     */
    private function lines(?string $channel, bool $productFilters = true, bool $includeZero = false, bool $includePrev = true): Builder
    {
        if ($includeZero) {
            $q = DB::table('products as p')
                ->leftJoin('order_items as oi', 'oi.product_id', '=', 'p.id')
                ->leftJoin('orders as o', function ($j) use ($channel, $includePrev) {
                    $j->on('o.id', '=', 'oi.order_id');
                    $this->applyOrderScope($j, $channel, $includePrev);
                })
                ->whereNull('p.deleted_at');
        } else {
            $q = DB::table('order_items as oi')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')
                // Товар мог быть удалён — историческая продажа остаётся (без deleted_at-фильтра)
                ->leftJoin('products as p', 'p.id', '=', 'oi.product_id');
            $this->applyOrderScope($q, $channel, $includePrev);
        }

        if ($productFilters) {
            $this->applyProductFilters($q, true);
        }

        return $q;
    }

    // ───────────────────────── KPI ─────────────────────────

    /**
     * Сырые итоги [cur|prev][pos|self_service][units|revenue|cost|orders] по обоим
     * каналам (канал из фильтров НЕ применяется — карточка «Доля самообслуживания»
     * должна видеть оба). Фильтры товара (категория, поиск) применяются.
     */
    private ?array $totalsMemo = null;

    public function totalsRaw(): array
    {
        if ($this->totalsMemo !== null) {
            return $this->totalsMemo;
        }
        $q = $this->lines(null);
        $selects = [];
        foreach (['cur' => $this->cur(), 'prev' => $this->prev()] as $p => $pc) {
            foreach ([self::CH_POS => 'pos', self::CH_SELF => 'ss'] as $ch => $short) {
                $cond = "$pc AND o.channel = '$ch'";
                $selects[] = $this->sumIf($cond, self::unitsSql()) . " AS {$p}_{$short}_units";
                $selects[] = $this->sumIf($cond, self::revenueSql()) . " AS {$p}_{$short}_revenue";
                $selects[] = $this->sumIf($cond, self::costSql()) . " AS {$p}_{$short}_cost";
                $selects[] = "COUNT(DISTINCT CASE WHEN $cond THEN o.id END) AS {$p}_{$short}_orders";
            }
        }
        $selects[] = "COUNT(CASE WHEN {$this->cur()} AND COALESCE(oi.cost_amount, 0) > 0 THEN 1 END) AS cost_lines";
        $row = (array) $q->selectRaw(implode(', ', $selects))->first();

        $out = ['cost_lines' => (int) ($row['cost_lines'] ?? 0)];
        foreach (['cur', 'prev'] as $p) {
            foreach (['pos' => 'pos', 'self_service' => 'ss'] as $ch => $short) {
                foreach (['units', 'revenue', 'cost'] as $m) {
                    $out[$p][$ch][$m] = (float) ($row["{$p}_{$short}_{$m}"] ?? 0);
                }
                $out[$p][$ch]['orders'] = (int) ($row["{$p}_{$short}_orders"] ?? 0);
            }
        }

        return $this->totalsMemo = $out;
    }

    /** Итоги выбранного канала [cur|prev][units|revenue|cost|orders] из totalsRaw(). */
    public static function scopeTotals(array $raw, string $channel): array
    {
        $chs = $channel === 'all' ? self::IN_STORE : [$channel];
        $out = [];
        foreach (['cur', 'prev'] as $p) {
            foreach (['units', 'revenue', 'cost', 'orders'] as $m) {
                $out[$p][$m] = array_sum(array_map(fn ($ch) => $raw[$p][$ch][$m], $chs));
            }
        }
        $out['has_cost'] = ($raw['cost_lines'] ?? 0) > 0;

        return $out;
    }

    // ───────────────────────── товары ─────────────────────────

    private function productAggregate(?string $channel, bool $productFilters, bool $includeZero): Builder
    {
        $idCol = $includeZero ? 'p.id' : 'oi.product_id';
        $cur   = $this->cur();
        $prev  = $this->prev();
        $ss    = "$cur AND o.channel = '" . self::CH_SELF . "'";
        $pos   = "$cur AND o.channel = '" . self::CH_POS . "'";

        return $this->lines($channel, $productFilters, $includeZero)
            ->selectRaw(implode(', ', [
                "$idCol AS product_id",
                'MAX(COALESCE(p.name, oi.product_name)) AS name',
                'MAX(COALESCE(p.sku, oi.product_sku)) AS sku',
                'MAX(p.category_id) AS category_id',
                "MAX(COALESCE(p.unit, oi.unit, 'шт')) AS unit",
                'MAX(p.stock_quantity) AS stock',
                'MAX(p.created_at) AS product_created_at',
                $this->sumIf($cur, self::unitsSql()) . ' AS units',
                $this->sumIf($prev, self::unitsSql()) . ' AS prev_units',
                $this->sumIf($cur, self::revenueSql()) . ' AS revenue',
                $this->sumIf($prev, self::revenueSql()) . ' AS prev_revenue',
                $this->sumIf($cur, self::costSql()) . ' AS cost',
                "COUNT(DISTINCT CASE WHEN $cur THEN o.id END) AS orders",
                $this->sumIf($ss, self::unitsSql()) . ' AS ss_units',
                $this->sumIf($ss, self::revenueSql()) . ' AS ss_revenue',
                $this->sumIf($pos, self::unitsSql()) . ' AS pos_units',
                $this->sumIf($pos, self::revenueSql()) . ' AS pos_revenue',
                $this->effectiveDaysSql() . ' AS eff_days',
            ]))
            ->groupByRaw($idCol);
    }

    /**
     * Обёртка над агрегатом: добавляет производные поля для сортировки и
     * отбора (скорость, изменение, доля самообслуживания).
     */
    public function productList(bool $onlySold = true, ?string $channelOverride = null, bool $productFilters = true): Builder
    {
        $channel = $channelOverride ?? $this->channel();
        $agg     = $this->productAggregate($channel, $productFilters, ! $onlySold);

        $derived = DB::query()->fromSub($agg, 't')->selectRaw(implode(', ', [
            't.*',
            '(t.units * 1.0 / NULLIF(t.eff_days, 0)) AS velocity',
            'CASE WHEN t.prev_units > 0 THEN (t.units - t.prev_units) * 100.0 / t.prev_units END AS change_pct',
            '(t.ss_units * 1.0 / NULLIF(t.units, 0)) AS ss_share_ratio',
            '(t.revenue - t.cost) AS profit',
        ]));

        // Второй слой: в Postgres ORDER BY не может ссылаться на алиасы SELECT
        // внутри выражений (col IS NULL), а на колонки подзапроса — может.
        $q = DB::query()->fromSub($derived, 'u')->select('u.*');

        if ($onlySold) {
            $q->where('u.units', '>', 0);
        }

        return $q;
    }

    private const SORTS = [
        'units'    => ['units', false],
        'revenue'  => ['revenue', false],
        'velocity' => ['velocity', true],
        'change'   => ['change_pct', true],
        'stock'    => ['stock', true],
        'ss_share' => ['ss_share_ratio', true],
        'profit'   => ['profit', false],
        'name'     => ['name', false],
    ];

    public static function applySort(Builder $q, string $sort, string $dir): Builder
    {
        [$col, $nullable] = self::SORTS[$sort] ?? self::SORTS['units'];
        $dir = strtolower($dir) === 'asc' ? 'asc' : 'desc';

        if ($nullable) {
            $q->orderByRaw("u.$col IS NULL ASC");
        }
        $q->orderBy("u.$col", $dir);
        // Стабильный порядок для пагинации
        if ($col !== 'units') {
            $q->orderBy('u.units', 'desc');
        }

        return $q->orderBy('u.name')->orderBy('u.product_id');
    }

    /** Спарклайн: единицы по корзинам для набора товаров — один запрос (без N+1). */
    public function sparklines(array $productIds, string $bucket): array
    {
        if (! $productIds) {
            return [];
        }

        $rows = $this->lines($this->channel(), false, false, false)
            ->whereIn('oi.product_id', $productIds)
            ->selectRaw('oi.product_id AS product_id, ' . self::bucketSql($bucket) . ' AS bucket, ' . $this->sumIf('1=1', self::unitsSql()) . ' AS units')
            ->groupByRaw('oi.product_id, ' . self::bucketSql($bucket))
            ->get();

        $keys = $this->period->bucketKeys($bucket);
        $map  = [];
        foreach ($rows as $r) {
            $map[$r->product_id][$r->bucket] = (float) $r->units;
        }

        $out = [];
        foreach ($productIds as $id) {
            $out[$id] = array_map(fn ($k) => round($map[$id][$k] ?? 0, 3), $keys);
        }

        return $out;
    }

    /** Место товаров в общем рейтинге (по единицам, оба канала, без фильтров товара). */
    public function overallRanks(array $productIds): array
    {
        if (! $productIds) {
            return [];
        }

        $sub = $this->lines(null, false, false, false)
            ->selectRaw('oi.product_id AS product_id, RANK() OVER (ORDER BY SUM(' . self::unitsSql() . ') DESC) AS rnk')
            ->groupBy('oi.product_id')
            ->havingRaw('SUM(' . self::unitsSql() . ') > 0');

        return DB::query()->fromSub($sub, 'r')->whereIn('r.product_id', $productIds)->pluck('rnk', 'product_id')->all();
    }

    /** Товары без продаж за период (активные, не удалённые) с учётом фильтров. */
    public function noSalesQuery(): Builder
    {
        $channel = $this->channel();
        $q = DB::table('products as p')
            ->whereNull('p.deleted_at')
            ->where('p.is_active', true)
            ->whereNotExists(function ($s) use ($channel) {
                $s->selectRaw('1')->from('order_items as oi')
                    ->join('orders as o', 'o.id', '=', 'oi.order_id')
                    ->whereColumn('oi.product_id', 'p.id')
                    ->whereRaw(self::netQtySql() . ' > 0');
                $this->applyOrderScope($s, $channel, false);
            });
        $this->applyProductFilters($q, false);

        return $q;
    }

    // ───────────────────────── временные ряды ─────────────────────────

    /**
     * Ряды по корзинам: [{bucket, grp, units, revenue}]. $group: channel|product|category|none.
     * $ids — ограничение по товарам/категориям (тогда фильтры товара не применяются).
     */
    public function series(string $bucket, string $group, ?array $ids = null, ?string $channelOverride = '__filter__', bool $productFilters = true): array
    {
        $channel = $channelOverride === '__filter__' ? $this->channel() : $channelOverride;
        $q = $this->lines($channel, $productFilters && $ids === null, false, false);

        $grp = match ($group) {
            'channel'  => 'o.channel',
            'product'  => 'oi.product_id',
            'category' => 'p.category_id',
            default    => "'all'",
        };

        if ($ids !== null) {
            $q->whereIn($group === 'category' ? 'p.category_id' : 'oi.product_id', $ids ?: [0]);
        }

        $b = self::bucketSql($bucket);

        return $q->selectRaw("$b AS bucket, $grp AS grp, "
            . $this->sumIf('1=1', self::unitsSql()) . ' AS units, '
            . $this->sumIf('1=1', self::revenueSql()) . ' AS revenue')
            ->groupByRaw("$b, $grp")
            ->get()
            ->map(fn ($r) => [
                'bucket'  => $r->bucket,
                'grp'     => $r->grp,
                'units'   => (float) $r->units,
                'revenue' => (float) $r->revenue,
            ])->all();
    }

    // ───────────────────────── категории ─────────────────────────

    /** Агрегат по листовым категориям (category_id может быть null — удалённый товар). Фильтр категорий здесь не действует, поиск — да. */
    public function categoryRows(): array
    {
        $self = $this->mergeFilters(['category_ids' => []]);
        $cur  = $this->cur();
        $prev = $this->prev();
        $ss   = "$cur AND o.channel = '" . self::CH_SELF . "'";

        return $self->lines($this->channel(), true)
            ->selectRaw(implode(', ', [
                'p.category_id AS category_id',
                $this->sumIf($cur, self::unitsSql()) . ' AS units',
                $this->sumIf($prev, self::unitsSql()) . ' AS prev_units',
                $this->sumIf($cur, self::revenueSql()) . ' AS revenue',
                $this->sumIf($prev, self::revenueSql()) . ' AS prev_revenue',
                $this->sumIf($ss, self::unitsSql()) . ' AS ss_units',
                $this->sumIf($ss, self::revenueSql()) . ' AS ss_revenue',
                "COUNT(DISTINCT CASE WHEN $cur AND (" . self::unitsSql() . ") > 0 THEN oi.product_id END) AS products_sold",
            ]))
            ->groupByRaw('p.category_id')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    /** Лидеры листовых категорий: самый продаваемый товар и самый продаваемый на самообслуживании. */
    public function categoryLeaders(): array
    {
        $self = $this->mergeFilters(['category_ids' => []]);
        $agg  = $self->productAggregate($this->channel(), true, false);

        $ranked = DB::query()->fromSub($agg, 'a')
            ->selectRaw('a.category_id, a.product_id, a.name, a.units, a.ss_units, a.unit, '
                . 'ROW_NUMBER() OVER (PARTITION BY a.category_id ORDER BY a.units DESC, a.product_id) AS rn, '
                . 'ROW_NUMBER() OVER (PARTITION BY a.category_id ORDER BY a.ss_units DESC, a.product_id) AS rn_ss')
            ->where('a.units', '>', 0);

        return DB::query()->fromSub($ranked, 'r')
            ->where(function ($w) {
                $w->where('r.rn', 1)->orWhere(function ($x) {
                    $x->where('r.rn_ss', 1)->where('r.ss_units', '>', 0);
                });
            })
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    // ───────────────────────── списки (один проход по данным на несколько рейтингов) ─────────────────────────

    /**
     * «Быстрее всего», «Растут», «Падают» — одним запросом: агрегат считается
     * один раз, три рейтинга строятся оконными функциями поверх него.
     *
     * @return array{fastest: array, growing: array, falling: array}
     */
    public function quickLists(int $size): array
    {
        $grows = 'v.prev_units > 0 AND v.units > v.prev_units';
        $falls = 'v.prev_units > 0 AND v.units < v.prev_units';

        $ranked = DB::query()->fromSub($this->productList(true), 'v')->selectRaw(implode(', ', [
            'v.*',
            'ROW_NUMBER() OVER (ORDER BY v.velocity DESC, v.units DESC, v.product_id) AS rn_fast',
            "ROW_NUMBER() OVER (ORDER BY (CASE WHEN $grows THEN 0 ELSE 1 END), v.change_pct DESC, v.units DESC, v.product_id) AS rn_grow",
            "ROW_NUMBER() OVER (ORDER BY (CASE WHEN $falls THEN 0 ELSE 1 END), v.change_pct ASC, v.units DESC, v.product_id) AS rn_fall",
        ]));

        $rows = DB::query()->fromSub($ranked, 'r')
            ->where(function ($w) use ($size) {
                $w->where('r.rn_fast', '<=', $size)
                    ->orWhere(fn ($x) => $x->where('r.rn_grow', '<=', $size)->whereColumn('r.units', '>', 'r.prev_units')->where('r.prev_units', '>', 0))
                    ->orWhere(fn ($x) => $x->where('r.rn_fall', '<=', $size)->whereColumn('r.units', '<', 'r.prev_units')->where('r.prev_units', '>', 0));
            })->get()->map(fn ($r) => (array) $r);

        $pick = fn (string $rn, ?\Closure $filter = null) => $rows
            ->filter(fn ($r) => (int) $r[$rn] <= $size && ($filter ? $filter($r) : true))
            ->sortBy(fn ($r) => (int) $r[$rn])->values()->all();

        return [
            'fastest' => $pick('rn_fast'),
            'growing' => $pick('rn_grow', fn ($r) => $r['prev_units'] > 0 && $r['units'] > $r['prev_units']),
            'falling' => $pick('rn_fall', fn ($r) => $r['prev_units'] > 0 && $r['units'] < $r['prev_units']),
        ];
    }

    /**
     * Списки предпочтения канала одним запросом: наибольшая и наименьшая доля
     * самообслуживания среди товаров с объёмом продаж от $minVolume (оба канала,
     * без фильтров товара). Порядок по доле самообслуживания совпадает с порядком
     * по индексу предпочтения: общая доля в знаменателе у всех одна.
     *
     * @return array{self: array, cashier: array}
     */
    public function preferenceLists(int $minVolume, int $limit): array
    {
        $base = (new self($this->period, ['channel' => 'all']))->productList(true, null, false)->where('u.units', '>=', $minVolume);

        $ranked = DB::query()->fromSub($base, 'v')->selectRaw(implode(', ', [
            'v.*',
            'ROW_NUMBER() OVER (ORDER BY (CASE WHEN v.ss_units > 0 THEN 0 ELSE 1 END), v.ss_share_ratio DESC, v.units DESC, v.product_id) AS rn_self',
            'ROW_NUMBER() OVER (ORDER BY (CASE WHEN v.pos_units > 0 THEN 0 ELSE 1 END), v.ss_share_ratio ASC, v.units DESC, v.product_id) AS rn_pos',
        ]));

        $rows = DB::query()->fromSub($ranked, 'r')
            ->where(fn ($w) => $w->where(fn ($x) => $x->where('r.rn_self', '<=', $limit)->where('r.ss_units', '>', 0))
                ->orWhere(fn ($x) => $x->where('r.rn_pos', '<=', $limit)->where('r.pos_units', '>', 0)))
            ->get()->map(fn ($r) => (array) $r);

        return [
            'self'    => $rows->filter(fn ($r) => (int) $r['rn_self'] <= $limit && $r['ss_units'] > 0)->sortBy(fn ($r) => (int) $r['rn_self'])->values()->all(),
            'cashier' => $rows->filter(fn ($r) => (int) $r['rn_pos'] <= $limit && $r['pos_units'] > 0)->sortBy(fn ($r) => (int) $r['rn_pos'])->values()->all(),
        ];
    }
}
