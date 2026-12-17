<?php

namespace App\Services\Inventory;

use App\Models\OrderItem;
use App\Models\OrderItemBatch;
use App\Models\Product;
use App\Models\StockBatch;
use Carbon\Carbon;

/**
 * Себестоимость по ФИФО: товар списывается сначала из самой старой партии.
 *
 * Остаток товара (products.stock_quantity) состоит из партий (stock_batches.remaining)
 * и «остатка без партии» = остаток − сумма партий. Это товар, у которого
 * неизвестна закупочная цена: заведённый без прихода, излишек инвентаризации,
 * возвращённый покупателем товар, проданный без партии. Он считается самым
 * старым слоем и списывается первым, с себестоимостью 0 — такая продажа
 * помечается «без себестоимости». Чтобы указать его цену, есть ввод начальных
 * остатков (opening).
 *
 * Все количества — в базовых единицах товара (кг, метр, штука). Методы
 * вызываются внутри транзакции, при заблокированной строке товара и ДО
 * изменения stock_quantity: расчёт «остатка без партии» опирается на остаток
 * до движения.
 */
class FifoCostService
{
    private const EPS = 0.0005;

    /** Сумма остатков партий товара. */
    public function batchedQuantity(int $productId): float
    {
        return (float) StockBatch::where('product_id', $productId)->sum('remaining');
    }

    /** Остаток без партии (неизвестная себестоимость). */
    public function unbatchedQuantity(Product $product): float
    {
        return max(0.0, round((float) $product->stock_quantity - $this->batchedQuantity($product->id), 3));
    }

    /**
     * Приход партии. Если остаток был в минусе (продали больше, чем было),
     * партия сначала покрывает недостачу: эти единицы уже проданы без партии.
     */
    public function receive(Product $product, float $quantity, float $unitCost, ?int $purchaseItemId = null,
        string $source = StockBatch::SOURCE_PURCHASE, ?Carbon $at = null): ?StockBatch
    {
        if ($quantity <= self::EPS) {
            return null;
        }

        $deficit = max(0.0, -(float) $product->stock_quantity);

        return StockBatch::create([
            'product_id'       => $product->id,
            'purchase_item_id' => $purchaseItemId,
            'source'           => $source,
            'received_at'      => $at ?? now(),
            'quantity'         => round($quantity, 3),
            'remaining'        => round(max(0.0, $quantity - $deficit), 3),
            'unit_cost'        => round(max(0.0, $unitCost), 4),
            'user_id'          => auth()->id(),
        ]);
    }

    /**
     * Списание проданной строки чека. Повторное списание (восстановленный
     * заказ) заменяет прежнюю раскладку, уже полностью возвращённую на склад.
     */
    public function consumeForItem(OrderItem $item, Product $product): void
    {
        $units = $this->itemUnits($item, $product);

        $item->batches()->delete();

        $cost      = 0.0;
        $uncovered = 0.0;

        foreach ($this->take($product, $units) as [$batch, $qty]) {
            $unitCost = $batch ? (float) $batch->unit_cost : 0.0;

            OrderItemBatch::create([
                'order_item_id'  => $item->id,
                'stock_batch_id' => $batch?->id,
                'quantity'       => round($qty, 3),
                'unit_cost'      => $unitCost,
            ]);

            $cost += $qty * $unitCost;
            if (! $batch) {
                $uncovered += $qty;
            }
        }

        $item->forceFill([
            'cost_amount'        => round($cost, 2),
            'uncovered_quantity' => round($uncovered, 3),
            // Средняя себестоимость единицы в этой строке — для просмотра заказа
            'purchase_price'     => $units > self::EPS ? round($cost / $units, 2) : null,
        ])->save();
    }

    /** Списание без продажи (недостача, инвентаризация). Возвращает себестоимость списанного. */
    public function consume(Product $product, float $quantity): float
    {
        $cost = 0.0;
        foreach ($this->take($product, $quantity) as [$batch, $qty]) {
            $cost += $batch ? $qty * (float) $batch->unit_cost : 0.0;
        }

        return round($cost, 2);
    }

    /**
     * Возврат покупателем $orderQuantity единиц строки (в единицах заказа).
     * Каждая партия, из которой списана строка, получает обратно свою долю:
     * себестоимость оставшейся части строки не меняется.
     */
    public function restoreForItem(OrderItem $item, float $orderQuantity): void
    {
        $lineQty = (float) $item->quantity;
        if ($orderQuantity <= self::EPS || $lineQty <= self::EPS) {
            return;
        }
        $ratio = min(1.0, $orderQuantity / $lineQty);

        foreach ($item->batches()->lockForUpdate()->get() as $alloc) {
            $left = (float) $alloc->quantity - (float) $alloc->returned_quantity;
            $back = round(min($left, (float) $alloc->quantity * $ratio), 3);
            if ($back <= self::EPS) {
                continue;
            }

            $alloc->increment('returned_quantity', $back);

            if ($alloc->stock_batch_id) {
                $batch = StockBatch::whereKey($alloc->stock_batch_id)->lockForUpdate()->first();
                if ($batch) {
                    $batch->remaining = round(min((float) $batch->quantity, (float) $batch->remaining + $back), 3);
                    $batch->save();
                }
            }
            // Без партии — возвращённое просто пополняет остаток без партии
        }
    }

    /** Партия позиции закупки не тронута: из неё ничего не продано и не возвращено. */
    public function purchaseItemsUntouched(iterable $purchaseItemIds): bool
    {
        $ids = collect($purchaseItemIds)->all();

        return ! StockBatch::whereIn('purchase_item_id', $ids)
            ->whereColumn('remaining', '<', 'quantity')
            ->exists();
    }

    /** Удалить партии позиций закупки (закупку удалили или переписали). */
    public function removePurchaseItems(iterable $purchaseItemIds): void
    {
        StockBatch::whereIn('purchase_item_id', collect($purchaseItemIds)->all())->delete();
    }

    /**
     * Возврат поставщику: товар уходит из той партии, по которой его купили.
     * Если из неё уже продано — вернуть нельзя (возвращать пришлось бы товар
     * другой партии по чужой цене).
     *
     * @throws \DomainException
     */
    public function returnToSupplier(int $purchaseItemId, float $quantity, string $productName): void
    {
        $batch = StockBatch::where('purchase_item_id', $purchaseItemId)->lockForUpdate()->first();
        if (! $batch) {
            // Закупка до учёта по партиям — партии нет, остаток без партии
            return;
        }

        if ((float) $batch->remaining + self::EPS < $quantity) {
            throw new \DomainException(
                "Нельзя вернуть поставщику «{$productName}»: из этой закупки на складе осталось {$batch->remaining}, остальное уже продано."
            );
        }

        $batch->remaining = round((float) $batch->remaining - $quantity, 3);
        $batch->save();
    }

    /** Отмена возврата поставщику: товар снова в своей партии. */
    public function cancelReturnToSupplier(int $purchaseItemId, float $quantity): void
    {
        $batch = StockBatch::where('purchase_item_id', $purchaseItemId)->lockForUpdate()->first();
        if ($batch) {
            $batch->remaining = round(min((float) $batch->quantity, (float) $batch->remaining + $quantity), 3);
            $batch->save();
        }
    }

    /**
     * Ввод начальных остатков: товару на складе без партии назначается
     * себестоимость — из него получается партия.
     *
     * @throws \DomainException
     */
    public function openingBalance(Product $product, float $unitCost): StockBatch
    {
        $qty = $this->unbatchedQuantity($product);
        if ($qty <= self::EPS) {
            throw new \DomainException("У товара «{$product->name}» нет остатка без партии — себестоимость уже известна.");
        }

        return $this->receive($product, $qty, $unitCost, null, StockBatch::SOURCE_OPENING);
    }

    /** Количество строки в базовых единицах (упаковка × размер упаковки). */
    public function itemUnits(OrderItem $item, Product $product): float
    {
        return ($item->is_package && (float) $product->package_size > 0)
            ? (float) $item->quantity * (float) $product->package_size
            : (float) $item->quantity;
    }

    /**
     * Разложить $quantity по слоям: сначала остаток без партии, затем партии
     * от старой к новой; чего не хватило — без партии.
     *
     * @return array<int, array{0: ?StockBatch, 1: float}>
     */
    private function take(Product $product, float $quantity): array
    {
        $quantity = round($quantity, 3);
        if ($quantity <= self::EPS) {
            return [];
        }

        $batches = StockBatch::where('product_id', $product->id)
            ->where('remaining', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $parts     = [];
        $unbatched = max(0.0, round((float) $product->stock_quantity - (float) $batches->sum('remaining'), 3));
        $left      = $quantity;

        $fromUnknown = min($left, $unbatched);
        if ($fromUnknown > self::EPS) {
            $parts[] = [null, $fromUnknown];
            $left    = round($left - $fromUnknown, 3);
        }

        foreach ($batches as $batch) {
            if ($left <= self::EPS) {
                break;
            }
            $qty = min($left, (float) $batch->remaining);
            $batch->remaining = round((float) $batch->remaining - $qty, 3);
            $batch->save();

            $parts[] = [$batch, $qty];
            $left    = round($left - $qty, 3);
        }

        // Продали больше, чем есть по учёту
        if ($left > self::EPS) {
            if ($parts && $parts[0][0] === null) {
                $parts[0][1] = round($parts[0][1] + $left, 3);
            } else {
                $parts[] = [null, $left];
            }
        }

        return $parts;
    }
}
