<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryCount;
use App\Models\InventoryCountItem;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Черновик инвентаризации. Фактические количества сохраняются по товарам сразу,
 * но остатки товаров не меняются до «Применить». Применение создаёт документы:
 * списание (фактически меньше, чем в системе) и приход без поставщика (фактически
 * больше), после чего черновик закрывается и второй раз применить нельзя.
 */
class InventoryCountController extends Controller
{
    public function show(Request $request)
    {
        return response()->json($this->draftWithItems($request));
    }

    public function upsertItem(Request $request)
    {
        $validated = $request->validate([
            'product_id'       => 'required|exists:products,id',
            'counted_quantity' => 'nullable|numeric|min:0',
        ]);

        $draft = $this->draft($request);

        if ($validated['counted_quantity'] === null) {
            InventoryCountItem::where('inventory_count_id', $draft->id)
                ->where('product_id', $validated['product_id'])
                ->delete();
        } else {
            InventoryCountItem::updateOrCreate(
                ['inventory_count_id' => $draft->id, 'product_id' => $validated['product_id']],
                ['counted_quantity' => $validated['counted_quantity']],
            );
        }

        return response()->json($this->draftWithItems($request));
    }

    public function apply(Request $request)
    {
        $validated = $request->validate([
            'notes' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($request, $validated) {
            // Блокируем черновик: два одновременных «Применить» не должны
            // создать два комплекта документов
            $draft = InventoryCount::where('status', InventoryCount::STATUS_DRAFT)
                ->lockForUpdate()
                ->first();

            if (! $draft) {
                throw ValidationException::withMessages([
                    'inventory' => ['Нет открытого черновика инвентаризации.'],
                ]);
            }

            $items = InventoryCountItem::where('inventory_count_id', $draft->id)->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'inventory' => ['В инвентаризации не введён ни один товар.'],
                ]);
            }

            $writeOffItems = [];
            $receiptItems  = [];

            foreach ($items as $item) {
                // Разница считается от остатка на момент применения: продажи, которые
                // прошли во время подсчёта, уже учтены и не дают ложной недостачи
                $product = Product::whereKey($item->product_id)->lockForUpdate()->first();
                if (! $product) {
                    continue;
                }

                $current = (float) $product->stock_quantity;
                $counted = round((float) $item->counted_quantity, 3);
                $delta   = round($counted - $current, 3);

                if (abs($delta) < 0.0005) {
                    continue;
                }

                if ($delta < 0) {
                    // Недостача — из партий по ФИФО; излишек — остаток без партии
                    app(\App\Services\Inventory\FifoCostService::class)->consume($product, abs($delta));
                    $writeOffItems[] = ['product_id' => $product->id, 'quantity' => abs($delta)];
                } else {
                    $receiptItems[] = ['product_id' => $product->id, 'quantity' => $delta];
                }

                $product->update([
                    'stock_quantity' => $counted,
                    'in_stock'       => $counted > 0,
                ]);
            }

            $documents = [];
            $notes     = $validated['notes'] ?? null;

            foreach ([
                StockDocument::TYPE_WRITE_OFF => $writeOffItems,
                StockDocument::TYPE_RECEIPT   => $receiptItems,
            ] as $type => $rows) {
                if (empty($rows)) {
                    continue;
                }

                $document = StockDocument::create([
                    'type'                => $type,
                    'user_id'             => $request->user()->id,
                    'inventory_count_id'  => $draft->id,
                    'notes'               => $notes,
                ]);

                foreach ($rows as $row) {
                    StockDocumentItem::create([
                        'stock_document_id' => $document->id,
                        'product_id'        => $row['product_id'],
                        'quantity'          => $row['quantity'],
                    ]);
                }

                $documents[] = $document->load('items.product');
            }

            $draft->update([
                'status'     => InventoryCount::STATUS_APPLIED,
                'applied_at' => now(),
            ]);

            return response()->json([
                'message'   => empty($documents)
                    ? 'Расхождений не найдено, остатки не изменились.'
                    : 'Инвентаризация применена.',
                'documents' => $documents,
            ]);
        });
    }

    private function draft(Request $request): InventoryCount
    {
        return InventoryCount::firstOrCreate(
            ['status' => InventoryCount::STATUS_DRAFT],
            ['user_id' => $request->user()->id],
        );
    }

    private function draftWithItems(Request $request): InventoryCount
    {
        return $this->draft($request)->load('items.product:id,name,sku,unit,stock_quantity');
    }
}
