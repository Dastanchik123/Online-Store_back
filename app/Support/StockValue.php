<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

// Стоимость склада — один расчёт для главной, аналитики и отчётов.
// Цена — та, по которой товар продаётся сейчас (акционная, если задана).
// Удалённые товары не считаются. Минусовой остаток (продали больше, чем
// оприходовали) считается нулём: товара нет, но и долга склада нет.
class StockValue
{
    public static function totals(): array
    {
        $row = DB::table('products')
            ->whereNull('deleted_at')
            ->where('stock_quantity', '>', 0)
            ->selectRaw('COALESCE(SUM(stock_quantity * (CASE WHEN sale_price IS NOT NULL AND sale_price > 0 THEN sale_price ELSE COALESCE(price, 0) END)), 0) AS market')
            ->first();

        // Себестоимость склада — остатки партий (ФИФО) по их цене. Остаток
        // без партии (цена неизвестна) в себестоимость не входит
        $cost = DB::table('stock_batches')
            ->join('products', 'products.id', '=', 'stock_batches.product_id')
            ->whereNull('products.deleted_at')
            ->where('stock_batches.remaining', '>', 0)
            ->selectRaw('COALESCE(SUM(stock_batches.remaining * stock_batches.unit_cost), 0) AS cost')
            ->value('cost');

        return ['market' => round((float) $row->market, 2), 'cost' => round((float) $cost, 2)];
    }
}
