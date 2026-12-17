<?php

namespace App\Services\Reports;

use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Выручка и прибыль для главной страницы, аналитики и отчёта «Прибыль по чекам» —
// один расчёт на всех: сумма прибыли по чекам обязана совпасть с валовой
// прибылью в сводке за тот же период.
//
// Продажи берутся из заказов, а не из денежных операций. Из операций — только
// внесённые вручную (trackable_id пуст): всё, что система записала сама
// (оплата чека, долга, закупка, возврат), уже учтено в заказах и себестоимости.
class ProfitReport
{
    // Покупка товара — не расход прибыли: его стоимость вычитается при продаже
    // (себестоимость). refund — это возврат, он уменьшает выручку
    private const NOT_EXPENSES = ['refund', 'stock', 'purchase', 'purchase_payment'];

    public function summary(?Carbon $from, ?Carbon $to, ?int $userId = null): array
    {
        $debts = $this->openDebts();

        $sales = $returns = $cogs = $paid = 0.0;
        $byDay = [];
        $orders = $missingCost = 0;

        foreach ($this->ordersQuery($from, $to, $userId)->cursor() as $order) {
            $f = $this->figures($order);

            $sales   += $f['total'];
            $returns += $f['returned'];
            $cogs    += $f['cost'];
            $orders++;
            if ($f['lines_without_cost'] > 0) {
                $missingCost++;
            }

            $day         = substr((string) $order->created_at, 0, 10);
            $byDay[$day] = round(($byDay[$day] ?? 0) + $f['net'], 2);

            $paid += $this->paidPart($order, $f['net'], $debts);
        }

        $manual = fn (string $type) => FinancialTransaction::where('type', $type)
            ->whereNull('trackable_id')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->when($userId, fn ($q) => $q->where('user_id', $userId));

        $returns += (float) $manual('expense')->where('category', 'refund')->sum('amount');
        $expenses = (float) $manual('expense')->whereNotIn('category', self::NOT_EXPENSES)->sum('amount');
        $other    = (float) $manual('income')->sum('amount');

        $breakdown = $manual('expense')
            ->whereNotIn('category', self::NOT_EXPENSES)
            ->select('category', DB::raw('SUM(amount) as total'))
            ->groupBy('category')
            ->get();

        $gross = $sales - $returns - $cogs;

        return [
            'total_revenue'     => round($sales, 2),
            'refunds'           => round($returns, 2),
            'net_revenue'       => round($sales - $returns, 2),
            'paid_revenue'      => round($paid, 2),
            'cogs'              => round($cogs, 2),
            'gross_profit'      => round($gross, 2),
            'expenses'          => round($expenses, 2),
            'expense_breakdown' => $breakdown,
            'other_income'      => round($other, 2),
            'net_profit'        => round($gross - $expenses + $other, 2),
            // Чеки, где у части товаров нет закупочной цены: их прибыль завышена
            'orders_count'              => $orders,
            'orders_without_cost_count' => $missingCost,
            'by_day'            => $byDay,
        ];
    }

    /**
     * Прибыль по каждому чеку (P-… касса, S-… самообслуживание, ORD-… онлайн).
     *
     * @param array{channel?:?string,search?:?string,sort?:?string,cost?:?string} $filters
     * @return array{data:array,totals:array,current_page:int,last_page:int,per_page:int,total:int}
     */
    public function invoices(?Carbon $from, ?Carbon $to, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $debts = $this->openDebts();
        $query = $this->ordersQuery($from, $to)
            ->when($filters['channel'] ?? null, fn ($q, $channel) => $q->where('orders.channel', $channel))
            ->when(trim((string) ($filters['search'] ?? '')), function ($q, $search) {
                $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $q->where('orders.order_number', $like, '%' . $search . '%');
            });

        $rows   = [];
        $totals = ['orders' => 0, 'revenue' => 0.0, 'returned' => 0.0, 'net' => 0.0, 'cost' => 0.0,
            'gross_profit' => 0.0, 'paid' => 0.0, 'without_cost' => 0];

        foreach ($query->cursor() as $order) {
            $f = $this->figures($order);

            if (($filters['cost'] ?? null) === 'missing' && $f['lines_without_cost'] === 0) {
                continue;
            }

            $paid = $this->paidPart($order, $f['net'], $debts);

            $rows[] = [
                'id'                 => (int) $order->id,
                'order_number'       => $order->order_number,
                'channel'            => $order->channel ?: Order::CHANNEL_ONLINE,
                'status'             => $order->status,
                'payment_status'     => $order->payment_status,
                'created_at'         => Carbon::parse($order->created_at)->toIso8601String(),
                'staff_id'           => $order->staff_id ? (int) $order->staff_id : null,
                'items_count'        => (int) $order->lines_count,
                'revenue'            => round($f['total'], 2),
                'returned'           => round($f['returned'], 2),
                'net'                => round($f['net'], 2),
                'cost'               => round($f['cost'], 2),
                'gross_profit'       => round($f['gross'], 2),
                // Наценку от выручки без себестоимости не считаем — она была бы «100%»
                'margin'             => $f['net'] > 0 && $f['lines_without_cost'] === 0
                    ? round($f['gross'] / $f['net'] * 100, 1) : null,
                'paid'               => round($paid, 2),
                'lines_without_cost' => $f['lines_without_cost'],
            ];

            $totals['orders']++;
            $totals['revenue']      += $f['total'];
            $totals['returned']     += $f['returned'];
            $totals['net']          += $f['net'];
            $totals['cost']         += $f['cost'];
            $totals['gross_profit'] += $f['gross'];
            $totals['paid']         += $paid;
            if ($f['lines_without_cost'] > 0) {
                $totals['without_cost']++;
            }
        }

        foreach (['revenue', 'returned', 'net', 'cost', 'gross_profit', 'paid'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }
        $totals['margin'] = $totals['net'] > 0 && $totals['without_cost'] === 0 ? round($totals['gross_profit'] / $totals['net'] * 100, 1) : null;

        $sort = $filters['sort'] ?? 'date';
        usort($rows, match ($sort) {
            'profit_desc' => fn ($a, $b) => [$b['gross_profit'], $b['id']] <=> [$a['gross_profit'], $a['id']],
            'profit_asc'  => fn ($a, $b) => [$a['gross_profit'], $b['id']] <=> [$b['gross_profit'], $a['id']],
            'revenue_desc'=> fn ($a, $b) => [$b['net'], $b['id']] <=> [$a['net'], $a['id']],
            default       => fn ($a, $b) => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']],
        });

        $total    = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page     = min(max($page, 1), $lastPage);
        $data     = array_slice($rows, ($page - 1) * $perPage, $perPage);

        // Имена кассиров — одним запросом на страницу
        $names = User::whereIn('id', array_filter(array_column($data, 'staff_id')))->pluck('name', 'id');
        foreach ($data as &$row) {
            $row['staff_name'] = $row['staff_id'] ? ($names[$row['staff_id']] ?? null) : null;
        }
        unset($row);

        return [
            'data'         => $data,
            'totals'       => $totals,
            'current_page' => $page,
            'last_page'    => $lastPage,
            'per_page'     => $perPage,
            'total'        => $total,
        ];
    }

    // Что считается продажей — одно условие на сводку и отчёт по чекам
    private function ordersQuery(?Carbon $from, ?Carbon $to, ?int $userId = null)
    {
        // Заказ в долг ждёт не оплаты, а выплат по долгу: продажа уже состоялась
        $debtOrders = CustomerDebt::where('status', '!=', 'cancelled')->whereNotNull('order_id')->select('order_id');

        return Order::query()
            ->leftJoin('order_items as oi', 'oi.order_id', '=', 'orders.id')
            ->leftJoin('products as p', 'p.id', '=', 'oi.product_id')
            ->whereNotIn('orders.status', ['cancelled', 'failed'])
            // Ждёт оплаты — продажи ещё не было
            ->where(fn ($q) => $q->where('orders.status', '!=', 'pending')
                ->orWhere('orders.payment_status', 'paid')
                ->orWhereIn('orders.id', $debtOrders))
            ->when($from, fn ($q) => $q->where('orders.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('orders.created_at', '<=', $to))
            // Продажи сотрудника — те, что он пробил. Покупки, где он сам
            // покупатель, к нему не относятся
            ->when($userId, fn ($q) => $q->where(fn ($s) => $s->where('orders.staff_id', $userId)
                ->orWhere(fn ($o) => $o->whereNull('orders.staff_id')->where('orders.user_id', $userId))))
            ->groupBy('orders.id', 'orders.order_number', 'orders.channel', 'orders.status', 'orders.payment_status',
                'orders.total', 'orders.subtotal', 'orders.staff_id', 'orders.created_at')
            ->select('orders.id', 'orders.order_number', 'orders.channel', 'orders.status', 'orders.payment_status',
                'orders.total', 'orders.subtotal', 'orders.staff_id', 'orders.created_at')
            ->selectRaw('COUNT(oi.id) AS lines_count')
            ->selectRaw('COALESCE(SUM(oi.refunded_quantity * oi.price), 0) AS returned_items')
            // Себестоимость строки списана из партий по ФИФО (cost_amount);
            // возвращённая часть уходит обратно в партии своей долей
            ->selectRaw('COALESCE(SUM(' . self::costSql() . '), 0) AS cost')
            // Проданные (не возвращённые) позиции, где часть товара ушла без партии
            ->selectRaw('COUNT(CASE WHEN ' . self::noCostSql() . ' THEN 1 END) AS no_cost_lines')
            ->orderBy('orders.id')
            ->toBase();
    }

    /** Себестоимость непроданной обратно части строки (oi — order_items). */
    public static function costSql(): string
    {
        return 'COALESCE(oi.cost_amount, 0) * (oi.quantity - oi.refunded_quantity) * 1.0 / NULLIF(oi.quantity, 0)';
    }

    /** Строка продана (хотя бы частично) без партии — себестоимость неизвестна. */
    public static function noCostSql(): string
    {
        return '(COALESCE(oi.uncovered_quantity, 0) > 0 AND oi.quantity > oi.refunded_quantity)';
    }

    // Цифры одного чека: выручка, возвраты, себестоимость, прибыль
    private function figures(object $order): array
    {
        $total = (float) $order->total;

        if ($order->status === 'refunded') {
            $returned = $total;
            $cost     = 0.0;
            $noCost   = 0;
        } else {
            // Скидка чека распределена по позициям — так же, как при возврате денег
            $ratio    = (float) $order->subtotal > 0 ? $total / (float) $order->subtotal : 1.0;
            $returned = min($total, round((float) $order->returned_items * $ratio, 2));
            $cost     = (float) $order->cost;
            $noCost   = (int) $order->no_cost_lines;
        }

        $net = $total - $returned;

        return [
            'total'              => $total,
            'returned'           => $returned,
            'net'                => $net,
            'cost'               => $cost,
            'gross'              => $net - $cost,
            'lines_without_cost' => $noCost,
        ];
    }

    private function openDebts()
    {
        return CustomerDebt::where('status', '!=', 'cancelled')
            ->whereNotNull('order_id')
            ->groupBy('order_id')
            ->select('order_id', DB::raw('SUM(remaining_amount) AS remaining'))
            ->pluck('remaining', 'order_id');
    }

    // Сколько по чеку реально получено деньгами (без непогашенного долга)
    private function paidPart(object $order, float $net, $debts): float
    {
        if (in_array($order->payment_status, ['paid', 'refunded'], true)) {
            return $net;
        }
        if (isset($debts[$order->id])) {
            return max(0, $net - (float) $debts[$order->id]);
        }

        return 0.0;
    }
}
