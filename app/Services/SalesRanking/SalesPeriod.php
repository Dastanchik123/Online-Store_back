<?php

namespace App\Services\SalesRanking;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Выбранный период + предыдущий такой же длины, правила группировки графика.
 * Границы считаются по часовому поясу отчёта; конец текущего периода обрезан
 * «сейчас» — иначе текущий месяц делился бы на все 31 день, а сравнивался с
 * полным прошлым.
 */
class SalesPeriod
{
    public const PRESETS = ['today', 'yesterday', '7d', '30d', 'month', 'last_month', 'quarter', 'year', 'custom'];

    public Carbon $start;
    public Carbon $end;
    public Carbon $prevStart;
    public Carbon $prevEnd;
    public int $days;

    public function __construct(public string $preset, Carbon $start, Carbon $end, ?Carbon $now = null)
    {
        $now ??= Carbon::now($start->getTimezone());

        $this->start = $start->copy()->startOfDay();
        $end         = $end->copy()->endOfDay();
        // Будущее в отчёте бессмысленно: период, ещё не закончившийся, считаем до «сейчас»
        $this->end = $end->gt($now) ? $now->copy() : $end;
        if ($this->end->lt($this->start)) {
            $this->end = $this->start->copy()->endOfDay();
        }

        $this->days      = SalesRankingCalculator::daysBetween($this->start, $this->end);
        $this->prevStart = $this->start->copy()->subDays($this->days);
        $this->prevEnd   = $this->start->copy()->subSecond();
    }

    public static function make(string $preset, ?string $from = null, ?string $to = null, ?CarbonInterface $now = null): self
    {
        $tz  = config('sales_ranking.timezone', 'Asia/Bishkek');
        $now = $now ? Carbon::instance($now)->setTimezone($tz) : Carbon::now($tz);

        switch ($preset) {
            case 'today':
                [$s, $e] = [$now->copy(), $now->copy()];
                break;
            case 'yesterday':
                [$s, $e] = [$now->copy()->subDay(), $now->copy()->subDay()];
                break;
            case '7d':
                [$s, $e] = [$now->copy()->subDays(6), $now->copy()];
                break;
            case '30d':
                [$s, $e] = [$now->copy()->subDays(29), $now->copy()];
                break;
            case 'last_month':
                $m       = $now->copy()->subMonthNoOverflow();
                [$s, $e] = [$m->copy()->startOfMonth(), $m->copy()->endOfMonth()];
                break;
            case 'quarter':
                [$s, $e] = [$now->copy()->startOfQuarter(), $now->copy()];
                break;
            case 'year':
                [$s, $e] = [$now->copy()->startOfYear(), $now->copy()];
                break;
            case 'custom':
                $s = Carbon::parse($from ?: $now->toDateString(), $tz);
                $e = Carbon::parse($to ?: $from ?: $now->toDateString(), $tz);
                break;
            case 'month':
            default:
                [$s, $e] = [$now->copy()->startOfMonth(), $now->copy()];
        }

        return new self($preset, $s->copy()->setTimezone($tz), $e->copy()->setTimezone($tz), $now);
    }

    /** Группировка основного графика: до 1 дня — часы, до 3 мес. — дни, до года — недели, дальше — месяцы. */
    public function chartBucket(): string
    {
        if ($this->days <= 1) {
            return 'hour';
        }
        if ($this->days <= 92) {
            return 'day';
        }
        if ($this->days <= 366) {
            return 'week';
        }

        return 'month';
    }

    /** Группировка сравнения каналов и тепловой карты: недели или месяцы (дни — для совсем коротких периодов). */
    public function comparisonBucket(): string
    {
        if ($this->days < 14) {
            return 'day';
        }

        return $this->days <= 366 ? 'week' : 'month';
    }

    /** Ключи корзин в том же формате, что отдаёт SQL (см. SalesRankingQuery::bucketSql). */
    public function bucketKeys(string $bucket): array
    {
        $keys = [];
        $cur  = match ($bucket) {
            'hour'  => $this->start->copy()->startOfHour(),
            'week'  => $this->start->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $this->start->copy()->startOfMonth(),
            default => $this->start->copy()->startOfDay(),
        };

        while ($cur->lte($this->end)) {
            $keys[] = self::keyOf($cur, $bucket);
            $cur = match ($bucket) {
                'hour'  => $cur->copy()->addHour(),
                'week'  => $cur->copy()->addWeek(),
                'month' => $cur->copy()->addMonthNoOverflow()->startOfMonth(),
                default => $cur->copy()->addDay(),
            };
        }

        return $keys;
    }

    public static function keyOf(CarbonInterface $d, string $bucket): string
    {
        return match ($bucket) {
            'hour'  => $d->format('Y-m-d H:00'),
            'month' => $d->format('Y-m'),
            default => $d->format('Y-m-d'),
        };
    }

    public function sqlStart(): string
    {
        return $this->start->format('Y-m-d H:i:s');
    }

    public function sqlEnd(): string
    {
        return $this->end->format('Y-m-d H:i:s');
    }

    public function sqlPrevStart(): string
    {
        return $this->prevStart->format('Y-m-d H:i:s');
    }

    public function toArray(): array
    {
        return [
            'preset'     => $this->preset,
            'date_from'  => $this->start->toDateString(),
            'date_to'    => $this->end->toDateString(),
            'prev_from'  => $this->prevStart->toDateString(),
            'prev_to'    => $this->prevEnd->toDateString(),
            'days'       => $this->days,
            'bucket'     => $this->chartBucket(),
            'comparison_bucket' => $this->comparisonBucket(),
        ];
    }
}
