<?php

namespace Tests\Unit;

use App\Services\SalesRanking\SalesPeriod;
use App\Services\SalesRanking\SalesRankingCalculator as C;
use Carbon\Carbon;
use Tests\TestCase;

class SalesRankingCalculatorTest extends TestCase
{
    public function test_zero_sales_give_zero_velocity_and_no_division_errors(): void
    {
        $this->assertSame(0.0, C::velocity(0, 30));
        $this->assertSame(0.0, C::velocity(10, 0));
        $this->assertSame(0.0, C::sharePercent(5, 0));
        $this->assertSame(0.0, C::averageCheck(100, 0));
        $this->assertNull(C::daysOfStock(10, 0.0));
        $this->assertNull(C::daysOfStock(null, 2.0));
    }

    public function test_velocity_is_units_per_day(): void
    {
        $this->assertEqualsWithDelta(2.5, C::velocity(75, 30), 1e-9);
    }

    public function test_days_of_stock(): void
    {
        $this->assertEqualsWithDelta(10.0, C::daysOfStock(25, 2.5), 1e-9);
        $this->assertSame(0.0, C::daysOfStock(-3, 2.5));
    }

    public function test_change_percent_is_null_without_previous_sales(): void
    {
        $this->assertNull(C::changePercent(10, 0));
        $this->assertEqualsWithDelta(50.0, C::changePercent(15, 10), 1e-9);
        $this->assertEqualsWithDelta(-100.0, C::changePercent(0, 10), 1e-9);
    }

    public function test_share_percent(): void
    {
        $this->assertEqualsWithDelta(25.0, C::sharePercent(25, 100), 1e-9);
    }

    public function test_preference_index_above_and_below_one(): void
    {
        // Во всех продажах 20% самообслуживания; у товара 40% → индекс 2
        $this->assertEqualsWithDelta(2.0, C::preferenceIndex(4, 10, 20, 100), 1e-9);
        // у товара 10% → 0.5
        $this->assertEqualsWithDelta(0.5, C::preferenceIndex(1, 10, 20, 100), 1e-9);
    }

    public function test_preference_index_when_no_self_service_sales_at_all(): void
    {
        $this->assertNull(C::preferenceIndex(0, 10, 0, 100));
        $this->assertNull(C::preferenceIndex(0, 0, 20, 100));
    }

    public function test_product_sold_only_on_one_channel(): void
    {
        // Только самообслуживание: доля 100%, индекс = 1 / 0.2 = 5
        $this->assertEqualsWithDelta(5.0, C::preferenceIndex(10, 10, 20, 100), 1e-9);
        // Только обычная касса: индекс 0
        $this->assertEqualsWithDelta(0.0, C::preferenceIndex(0, 10, 20, 100), 1e-9);
    }

    public function test_profit_is_hidden_without_cost(): void
    {
        $this->assertNull(C::profit(100, 0, false));
        $this->assertEqualsWithDelta(40.0, C::profit(100, 60, true), 1e-9);
    }

    public function test_period_days_are_calendar_inclusive(): void
    {
        $tz = 'Asia/Bishkek';
        $this->assertSame(1, C::daysBetween(Carbon::parse('2026-12-02 00:00', $tz), Carbon::parse('2026-12-02 23:59:59', $tz)));
        $this->assertSame(7, C::daysBetween(Carbon::parse('2026-11-26', $tz), Carbon::parse('2026-12-02 10:00', $tz)));
    }

    public function test_product_created_inside_period_uses_days_since_creation(): void
    {
        $tz    = 'Asia/Bishkek';
        $start = Carbon::parse('2026-11-03 00:00', $tz);
        $end   = Carbon::parse('2026-12-02 12:00', $tz);   // 30 дней
        $days  = C::daysBetween($start, $end);
        $this->assertSame(30, $days);

        // Создан раньше периода — весь период
        $this->assertSame(30, C::effectiveDays($days, $start, $end, Carbon::parse('2026-01-01', $tz)));
        // Создан 28 ноября: 28, 29, 30 ноября, 1 и 2 декабря — 5 дней
        $this->assertSame(5, C::effectiveDays($days, $start, $end, Carbon::parse('2026-11-28 09:00', $tz)));
        // Скорость 10 шт за 5 дней = 2/день (а не 10/30)
        $this->assertEqualsWithDelta(2.0, C::velocity(10, 5), 1e-9);
        // Нет даты создания — весь период
        $this->assertSame(30, C::effectiveDays($days, $start, $end, null));
    }

    public function test_previous_period_has_same_length_for_different_periods(): void
    {
        $now = Carbon::parse('2026-12-02 15:00', 'Asia/Bishkek');
        foreach (['today' => 1, 'yesterday' => 1, '7d' => 7, '30d' => 30, 'month' => 2, 'year' => 336] as $preset => $days) {
            $p = SalesPeriod::make($preset, null, null, $now);
            $this->assertSame($days, $p->days, $preset);
            $this->assertSame($days, C::daysBetween($p->prevStart, $p->prevEnd), "prev $preset");
            $this->assertTrue($p->prevEnd->lt($p->start));
        }

        $lm = SalesPeriod::make('last_month', null, null, $now);
        $this->assertSame('2026-11-01', $lm->start->toDateString());
        $this->assertSame('2026-11-30', $lm->end->toDateString());
        $this->assertSame(30, $lm->days);
        $this->assertSame('2026-10-02', $lm->prevStart->toDateString());
    }

    public function test_period_end_is_clipped_to_now_and_custom_range_works(): void
    {
        $now = Carbon::parse('2026-12-02 15:00', 'Asia/Bishkek');
        $p   = SalesPeriod::make('custom', '2026-11-20', '2026-12-31', $now);
        $this->assertSame('2026-12-02', $p->end->toDateString());
        $this->assertSame(13, $p->days);
    }

    public function test_chart_bucket_depends_on_period_length(): void
    {
        $now = Carbon::parse('2026-12-02 15:00', 'Asia/Bishkek');
        $this->assertSame('hour', SalesPeriod::make('today', null, null, $now)->chartBucket());
        $this->assertSame('day', SalesPeriod::make('30d', null, null, $now)->chartBucket());
        $this->assertSame('week', SalesPeriod::make('custom', '2026-01-01', '2026-12-01', $now)->chartBucket());
        $this->assertSame('month', SalesPeriod::make('custom', '2024-01-01', '2026-12-01', $now)->chartBucket());
    }

    public function test_bucket_keys_cover_the_period(): void
    {
        $now = Carbon::parse('2026-12-02 15:00', 'Asia/Bishkek');
        $p   = SalesPeriod::make('7d', null, null, $now);
        $this->assertCount(7, $p->bucketKeys('day'));
        $this->assertSame('2026-11-26', $p->bucketKeys('day')[0]);
        $this->assertSame('2026-11-26 00:00', $p->bucketKeys('hour')[0]);
        $this->assertSame('2026-11', $p->bucketKeys('month')[0]);
        // Недели начинаются с понедельника
        $this->assertSame('2026-11-23', $p->bucketKeys('week')[0]);
    }
}
