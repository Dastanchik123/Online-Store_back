<?php

namespace App\Services\SalesRanking;

use Carbon\CarbonInterface;

/**
 * Чистая арифметика страницы «Рейтинг продаж» — без обращений к БД.
 * Всё, что можно посчитать из уже агрегированных чисел, считается здесь,
 * чтобы правила (деление на ноль, товар «родился» внутри периода и т.д.)
 * жили в одном месте и покрывались unit-тестами.
 */
class SalesRankingCalculator
{
    /**
     * Календарных дней в периоде включительно (1 день = сегодня).
     */
    public static function daysBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        if ($to->lt($from)) {
            return 1;
        }

        return max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
    }

    /**
     * Сколько дней товар «жил» в периоде: если он создан позже начала периода,
     * считаем с даты создания, иначе — весь период.
     */
    public static function effectiveDays(int $periodDays, CarbonInterface $periodStart, CarbonInterface $periodEnd, ?CarbonInterface $productCreatedAt): int
    {
        if ($productCreatedAt !== null && $productCreatedAt->gt($periodStart)) {
            return min($periodDays, self::daysBetween($productCreatedAt, $periodEnd));
        }

        return max(1, $periodDays);
    }

    /** Скорость продаж, ед./день. */
    public static function velocity(float $sold, float $days): float
    {
        if ($days <= 0 || $sold <= 0) {
            return 0.0;
        }

        return $sold / $days;
    }

    /** Изменение к предыдущему периоду, %. null — сравнивать не с чем (в прошлом ноль). */
    public static function changePercent(float $current, float $previous): ?float
    {
        if ($previous == 0.0) {
            return null;
        }

        return ($current - $previous) / $previous * 100;
    }

    /** Доля part в total, %. */
    public static function sharePercent(float $part, float $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return $part / $total * 100;
    }

    /** «Хватит на N дней»: остаток / скорость. null — не считается (нет скорости или остатка). */
    public static function daysOfStock(?float $stock, float $velocity): ?float
    {
        if ($stock === null || $velocity <= 0) {
            return null;
        }

        return max(0.0, $stock) / $velocity;
    }

    /**
     * Индекс предпочтения канала: доля самообслуживания в продажах товара,
     * делённая на долю самообслуживания во всех продажах. > 1 — товар берут на
     * самообслуживании чаще среднего. null — индекс не определён (нет продаж
     * товара или нет продаж на самообслуживании вообще).
     */
    public static function preferenceIndex(float $productSelfUnits, float $productTotalUnits, float $overallSelfUnits, float $overallTotalUnits): ?float
    {
        if ($productTotalUnits <= 0 || $overallTotalUnits <= 0 || $overallSelfUnits <= 0) {
            return null;
        }

        $productShare = $productSelfUnits / $productTotalUnits;
        $overallShare = $overallSelfUnits / $overallTotalUnits;

        return $productShare / $overallShare;
    }

    /** Средний чек. */
    public static function averageCheck(float $revenue, int $orders): float
    {
        return $orders > 0 ? $revenue / $orders : 0.0;
    }

    /** Прибыль; null, если себестоимости нет совсем. */
    public static function profit(float $revenue, float $cost, bool $hasCost): ?float
    {
        return $hasCost ? $revenue - $cost : null;
    }
}
