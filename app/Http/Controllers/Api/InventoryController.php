<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public function index(Request $request)
    {
        $query = InventoryAdjustment::with('product', 'user');

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('reason')) {
            $query->where('reason', 'like', "%{$request->reason}%");
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            // Без учёта регистра и для кириллицы: обычный LIKE его различает
            // и с опечатками: «сместитель» найдёт «Смеситель»
            $query->whereIn('product_id', \App\Support\TextSearch::productIds((string) $search));
        }

        return $query->latest()->paginate(min(max((int) $request->get('per_page', 15), 1), 200));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'product_id'   => 'required|exists:products,id',
            'new_quantity' => 'required|numeric|min:0',
            'reason'       => 'required|string',
        ]);

        return DB::transaction(function () use ($validated, $request) {
            $product     = Product::whereKey($validated['product_id'])->lockForUpdate()->firstOrFail();
            $oldQuantity = $product->stock_quantity;
            $newQuantity = round((float) $validated['new_quantity'], 2);
            $difference  = round($newQuantity - $oldQuantity, 2);

            // Любое ручное изменение остатка сразу попадает в журнал документов:
            // приход (+) или списание (−) с причиной в примечании
            $document = null;
            if (abs($difference) >= 0.0005) {
                $document = StockDocument::create([
                    'type'    => $difference > 0 ? StockDocument::TYPE_RECEIPT : StockDocument::TYPE_WRITE_OFF,
                    'user_id' => $request->user()->id,
                    'notes'   => $validated['reason'],
                ]);

                StockDocumentItem::create([
                    'stock_document_id' => $document->id,
                    'product_id'        => $product->id,
                    'quantity'          => abs($difference),
                ]);
            }

            $adjustment = InventoryAdjustment::create([
                'product_id'     => $product->id,
                'old_quantity'   => $oldQuantity,
                'new_quantity'   => $newQuantity,
                'difference'     => $difference,
                'reason'         => $validated['reason'],
                'user_id'        => $request->user()->id,
                'reference_type' => $document ? StockDocument::class : null,
                'reference_id'   => $document?->id,
            ]);

            // Недостача списывается из партий по ФИФО; излишек — остаток без партии
            if ($difference < 0) {
                app(\App\Services\Inventory\FifoCostService::class)->consume($product, abs($difference));
            }

            $product->update([
                'stock_quantity' => $newQuantity,
                'in_stock'       => $newQuantity > 0,
            ]);

            return response()->json($adjustment->load('product'), 201);
        });
    }

    
    public function show(InventoryAdjustment $adjustment)
    {
        return $adjustment->load('product', 'user');
    }

    
    public function update(Request $request, InventoryAdjustment $adjustment)
    {
        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        $adjustment->update($validated);
        return response()->json($adjustment);
    }

    
    public function destroy(InventoryAdjustment $adjustment)
    {
        // Это удаляет только запись из журнала корректировок — текущий
        // stock_quantity товара НЕ откатывается к old_quantity (после этой
        // корректировки могли пройти другие движения товара, слепой откат
        // был бы небезопасен). См. аудит удаления.
        $adjustment->delete();

        return response()->json([
            'message' => 'Запись корректировки удалена из истории. Текущий остаток товара не изменился.',
        ]);
    }
}
