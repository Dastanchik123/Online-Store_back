<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Reports\ProfitReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    public function dashboard(Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => ['nullable', 'date', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ], [
            'date_to.after_or_equal' => 'Дата «до» раньше даты «от».',
        ]);

        $period    = $request->get('period', 'month');
        $startDate = $this->getStartDate($period, $request);
        $endDate   = $request->filled('date_to') ? Carbon::parse($request->date_to)->endOfDay() : now()->endOfDay();
        $report    = app(ProfitReport::class)->summary($startDate, $endDate);

        return response()->json([
            'summary'             => $this->getSummaryData($report),
            'inventory'           => $this->getInventoryData(),
            'clients'             => $this->getClientData(),
            'chart_data'          => $this->getChartData($startDate, $endDate, $report['by_day']),
            'recent_transactions' => FinancialTransaction::with('user')->latest()->limit(5)->get(),
        ]);
    }

    // Отчёт «Прибыль по чекам»: валовая прибыль каждого проданного чека
    // (P-… касса, S-… самообслуживание, ORD-… онлайн) тем же расчётом, что сводка
    public function invoices(Request $request)
    {
        $validated = $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => ['nullable', 'date', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'channel'   => 'nullable|in:' . implode(',', Order::CHANNELS),
            'search'    => 'nullable|string|max:50',
            'sort'      => 'nullable|in:date,profit_desc,profit_asc,revenue_desc',
            'cost'      => 'nullable|in:missing',
            'page'      => 'nullable|integer|min:1',
            'per_page'  => 'nullable|integer|min:1|max:200',
        ], [
            'date_to.after_or_equal' => 'Дата «до» раньше даты «от».',
        ]);

        $period = $request->get('period', 'month');
        $from   = $this->getStartDate($period, $request);
        $to     = $request->filled('date_to') ? Carbon::parse($request->date_to)->endOfDay() : now()->endOfDay();

        return response()->json(app(ProfitReport::class)->invoices(
            $from,
            $to,
            $validated,
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 25),
        ) + [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    private function getStartDate($period, Request $request)
    {
        // Страница шлёт обе даты, даже пустые
        if ($request->filled('date_from')) {
            return Carbon::parse($request->date_from)->startOfDay();
        }
        if ($request->filled('date_to')) {
            return Carbon::parse($request->date_to)->subMonth()->startOfDay();
        }

        switch ($period) {
            case 'today':return now()->startOfDay();
            case 'week':return now()->subDays(7)->startOfDay();
            case 'year':return now()->subYear()->startOfDay();
            default: return now()->subMonth()->startOfDay();
        }
    }

    private function getSummaryData(array $report)
    {
        // Остатки кассы и банка — за всё время, по всем денежным операциям
        $ftIncomeCash = FinancialTransaction::where('type', 'income')->where('payment_method', 'cash')->sum('amount');
        $ftIncomeBank = FinancialTransaction::where('type', 'income')->where('payment_method', '!=', 'cash')->sum('amount');

        $ftExpenseCash = FinancialTransaction::where('type', 'expense')->where('payment_method', 'cash')->sum('amount');
        $ftExpenseBank = FinancialTransaction::where('type', 'expense')->where('payment_method', '!=', 'cash')->sum('amount');

        unset($report['by_day']);

        return $report + [
            'sales_revenue' => $report['total_revenue'],
            'cash_balance'  => (float) ($ftIncomeCash - $ftExpenseCash),
            'bank_balance'  => (float) ($ftIncomeBank - $ftExpenseBank),
        ];
    }

    private function getInventoryData()
    {
        $stock           = \App\Support\StockValue::totals();
        $totalValue      = $stock['market'];
        $totalCost       = $stock['cost'];
        $lowStockCount   = Product::where('stock_quantity', '<=', 5)->count();
        $outOfStockCount = Product::where('stock_quantity', '<=', 0)->count();

        return [
            'total_market_value' => (float) $totalValue,
            'total_cost_value'   => (float) $totalCost,
            'low_stock_count'    => $lowStockCount,
            'out_of_stock_count' => $outOfStockCount,
        ];
    }

    private function getClientData()
    {
        $totalUsers  = User::count();
        $activeUsers = Order::whereNotNull('user_id')->distinct()->count('user_id');
        $debtsTotal  = CustomerDebt::whereIn('status', ['active', 'partial'])->sum('remaining_amount');

        return [
            'total_count'          => $totalUsers,
            'active_shopper_count' => $activeUsers,
            'total_debts'          => (float) $debtsTotal,
        ];
    }

    private function getChartData($start, $end, array $salesByDay)
    {
        $chartData = [];
        $days      = $start->diffInDays($end) + 1;

        for ($i = 0; $i < $days; $i++) {
            $d           = $start->copy()->addDays($i);
            $dateStr     = $d->format('Y-m-d');
            $chartData[] = [
                'date'  => $d->format('d.m'),
                'total' => (float) ($salesByDay[$dateStr] ?? 0),
            ];
        }

        return $chartData;
    }
}
