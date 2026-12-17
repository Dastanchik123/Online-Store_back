<?php

namespace App\Http\Controllers\Api;

use App\Support\TextSearch;
use App\Http\Controllers\Controller;
use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentItem;
use App\Models\StockBatch;
use App\Services\Inventory\FifoCostService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Партии товара (ФИФО): отчёт по партиям и ввод начальных остатков
class StockBatchController extends Controller
{
    public function __construct(private FifoCostService $fifo)
    {
    }

    /**
     * Партии с итогами продаж из каждой: сколько продано, выручка этой
     * части продаж (после скидки, без возвращённого), себестоимость, прибыль.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search'     => 'nullable|string|max:100',
            'product_id' => 'nullable|integer',
            'only_left'  => 'nullable|boolean',
            'per_page'   => 'nullable|integer|min:1|max:200',
        ]);

        // Выручка части строки, списанной из партии: сумма строки со скидкой
        // чека × доля партии в строке (в базовых единицах)
        $units = '(oi.quantity * (CASE WHEN oi.is_package AND COALESCE(p.package_size, 0) > 0 THEN p.package_size ELSE 1 END))';
        $sales = DB::table('order_item_batches as ob')
            ->join('order_items as oi', 'oi.id', '=', 'ob.order_item_id')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('products as p', 'p.id', '=', 'oi.product_id')
            ->whereNull('o.deleted_at')
            ->whereNotIn('o.status', ['cancelled', 'failed', 'refunded'])
            ->whereNotNull('ob.stock_batch_id')
            ->groupBy('ob.stock_batch_id')
            ->select('ob.stock_batch_id')
            ->selectRaw('SUM(ob.quantity - ob.returned_quantity) AS sold')
            ->selectRaw('SUM((ob.quantity - ob.returned_quantity) * ob.unit_cost) AS sold_cost')
            ->selectRaw("SUM(oi.total * (1 - COALESCE(o.discount * 1.0 / NULLIF(o.subtotal, 0), 0))"
                . " * (ob.quantity - ob.returned_quantity) * 1.0 / NULLIF({$units}, 0)) AS revenue");

        $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        $page = StockBatch::query()
            ->from('stock_batches as b')
            ->join('products as pr', 'pr.id', '=', 'b.product_id')
            ->leftJoin('purchase_items as pi', 'pi.id', '=', 'b.purchase_item_id')
            ->leftJoinSub($sales, 's', 's.stock_batch_id', '=', 'b.id')
            ->when($validated['product_id'] ?? null, fn ($q, $id) => $q->where('b.product_id', $id))
            ->when(trim((string) ($validated['search'] ?? '')), fn ($q, $s) => $q->whereIn('pr.id', TextSearch::productIds($s)))
            ->when($request->boolean('only_left'), fn ($q) => $q->where('b.remaining', '>', 0))
            ->orderByDesc('b.received_at')->orderByDesc('b.id')
            ->select('b.id', 'b.product_id', 'b.source', 'b.received_at', 'b.quantity', 'b.remaining', 'b.unit_cost',
                'pi.purchase_id', 'pr.name as product_name', 'pr.sku as product_sku', 'pr.unit')
            ->selectRaw('COALESCE(s.sold, 0) AS sold, COALESCE(s.sold_cost, 0) AS sold_cost, COALESCE(s.revenue, 0) AS revenue')
            ->paginate((int) ($validated['per_page'] ?? 25));

        $page->getCollection()->transform(fn ($b) => [
            'id'           => $b->id,
            'product_id'   => $b->product_id,
            'product_name' => $b->product_name,
            'product_sku'  => $b->product_sku,
            'unit'         => $b->unit,
            'source'       => $b->source,
            'purchase_id'  => $b->purchase_id,
            'received_at'  => $b->received_at?->toIso8601String(),
            'quantity'     => (float) $b->quantity,
            'remaining'    => (float) $b->remaining,
            'unit_cost'    => (float) $b->unit_cost,
            'sold'         => round((float) $b->sold, 3),
            'revenue'      => round((float) $b->revenue, 2),
            'sold_cost'    => round((float) $b->sold_cost, 2),
            'profit'       => round((float) $b->revenue - (float) $b->sold_cost, 2),
        ]);

        return $page;
    }

    // Товары для ввода начальных остатков: остаток без партии (цена закупки неизвестна)
    // или товар, у которого партий ещё нет совсем (в том числе с нулевым остатком).
    // mode=all — вообще все товары, чтобы можно было найти любой по названию.
    public function openingIndex(Request $request)
    {
        $validated = $request->validate([
            'search'   => 'nullable|string|max:100',
            'mode'     => 'nullable|in:need,all',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $batched = DB::table('stock_batches')->groupBy('product_id')
            ->select('product_id', DB::raw('SUM(remaining) AS batched'), DB::raw('COUNT(*) AS batches_count'));
        $like = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        $page = Product::query()
            ->leftJoinSub($batched, 'sb', 'sb.product_id', '=', 'products.id')
            ->when(($validated['mode'] ?? 'need') === 'need', fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw('products.stock_quantity - COALESCE(sb.batched, 0) > 0.0005')
                ->orWhereRaw('COALESCE(sb.batches_count, 0) = 0')))
            ->when(trim((string) ($validated['search'] ?? '')), fn ($q, $s) => $q->whereIn('products.id', TextSearch::productIds($s)))
            ->orderBy('products.name')
            ->select('products.id', 'products.name', 'products.sku', 'products.unit', 'products.price',
                'products.sale_price', 'products.purchase_price', 'products.stock_quantity')
            ->selectRaw('products.stock_quantity - COALESCE(sb.batched, 0) AS unbatched')
            ->selectRaw('COALESCE(sb.batches_count, 0) AS batches_count')
            ->paginate((int) ($validated['per_page'] ?? 50));

        $page->getCollection()->transform(fn ($p) => [
            'id'             => $p->id,
            'name'           => $p->name,
            'sku'            => $p->sku,
            'unit'           => $p->unit,
            'price'          => (float) $p->price,
            'sale_price'     => (float) $p->sale_price,
            'purchase_price' => (float) $p->purchase_price,
            'stock_quantity' => (float) $p->stock_quantity,
            'unbatched'      => max(0.0, round((float) $p->unbatched, 3)),
            'has_batches'    => (int) $p->batches_count > 0,
        ]);

        return $page;
    }

    /**
     * Ввод начальных остатков. Для каждого товара:
     *  - quantity (необязательно) — сколько товара есть на самом деле; остаток
     *    приводится к этому числу документом «Начальный остаток». Без него
     *    берётся тот остаток без партии, что уже числится на складе;
     *  - unit_cost — закупочная цена, из остатка получается партия;
     *  - price (необязательно) — цена продажи;
     *  - expected_stock (необязательно) — остаток, который видел человек, вводя
     *    quantity. Если товар с тех пор продали, ввод отклоняется: иначе
     *    проданное вернулось бы в остаток.
     * Количество можно задавать только товару, у которого ещё нет партий:
     * так повторная отправка формы не удвоит остаток.
     */
    public function openingStore(Request $request)
    {
        $validated = $request->validate([
            'items'              => 'required|array|min:1|max:500',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_cost'  => 'required|numeric|min:0.01|max:99999999',
            'items.*.quantity'   => 'nullable|numeric|min:0.001|max:99999999',
            'items.*.price'      => 'nullable|numeric|min:0.01|max:99999999',
            'items.*.expected_stock' => 'nullable|numeric',
        ], [
            'items.*.unit_cost.min' => 'Себестоимость должна быть больше 0.',
            'items.*.quantity.min'  => 'Количество должно быть больше 0.',
            'items.*.price.min'     => 'Цена продажи должна быть больше 0.',
        ]);

        $userId     = $request->user()->id;
        $promoReset = [];

        $created = DB::transaction(function () use ($validated, $userId, &$promoReset) {
            $created = 0;
            $promoReset = [];
            foreach (collect($validated['items'])->sortBy('product_id') as $row) {
                $product    = Product::whereKey($row['product_id'])->lockForUpdate()->firstOrFail();
                $hasBatches = StockBatch::where('product_id', $product->id)->exists();

                if (isset($row['quantity'])) {
                    if ($hasBatches) {
                        throw ValidationException::withMessages(['items' => [
                            "У товара «{$product->name}» уже есть партии — начальное количество ему не задать. Оформите закупку или инвентаризацию.",
                        ]]);
                    }
                    if (isset($row['expected_stock'])
                        && abs((float) $row['expected_stock'] - (float) $product->stock_quantity) >= 0.0005) {
                        $now = (float) $product->stock_quantity;
                        throw ValidationException::withMessages(['items' => [
                            "Остаток «{$product->name}» изменился, пока вы вводили данные: сейчас {$now}. Проверьте количество и сохраните ещё раз.",
                        ]]);
                    }
                    $this->setOpeningQuantity($product, round((float) $row['quantity'], 3), $userId);
                    $product->refresh();
                }

                try {
                    $this->fifo->openingBalance($product, (float) $row['unit_cost']);
                } catch (\DomainException $e) {
                    throw ValidationException::withMessages(['items' => [$e->getMessage()]]);
                }

                // Закупочная цена товара: по ней касса не даёт продать ниже
                // себестоимости, её же показывает отчёт по товарам. В карточке её
                // не правят, поэтому старое значение заменяем. Если партии уже
                // были — там цена последней закупки, она новее начального остатка.
                $changes = [];
                if (! $hasBatches || (float) $product->purchase_price <= 0) {
                    $changes['purchase_price'] = round((float) $row['unit_cost'], 2);
                    if ($product->package_unit && (float) $product->package_size > 0) {
                        $changes['package_purchase_price'] = round((float) $row['unit_cost'] * (float) $product->package_size, 2);
                    }
                }
                if (isset($row['price'])) {
                    $price = round((float) $row['price'], 2);
                    $changes['price'] = $price;
                    // Как и в закупке: акция не может быть дороже обычной цены
                    if ($product->sale_price !== null && (float) $product->sale_price >= $price) {
                        $changes['sale_price'] = null;
                        $promoReset[] = $product->name;
                    }
                }
                if ($changes) {
                    $product->update($changes);
                }
                $created++;
            }

            return $created;
        });

        return response()->json(['created' => $created, 'promo_reset' => $promoReset], 201);
    }

    // Привести остаток к начальному количеству документом прихода или списания
    private function setOpeningQuantity(Product $product, float $quantity, int $userId): void
    {
        $old        = (float) $product->stock_quantity;
        $difference = round($quantity - $old, 3);
        $reason     = 'Начальный остаток';

        if (abs($difference) >= 0.0005) {
            $document = StockDocument::create([
                'type'    => $difference > 0 ? StockDocument::TYPE_RECEIPT : StockDocument::TYPE_WRITE_OFF,
                'user_id' => $userId,
                'notes'   => $reason,
            ]);
            StockDocumentItem::create([
                'stock_document_id' => $document->id,
                'product_id'        => $product->id,
                'quantity'          => abs($difference),
            ]);
            InventoryAdjustment::create([
                'product_id'     => $product->id,
                'old_quantity'   => $old,
                'new_quantity'   => $quantity,
                'difference'     => $difference,
                'reason'         => $reason,
                'user_id'        => $userId,
                'reference_type' => StockDocument::class,
                'reference_id'   => $document->id,
            ]);
        }

        $product->update(['stock_quantity' => $quantity, 'in_stock' => $quantity > 0]);
    }
}
