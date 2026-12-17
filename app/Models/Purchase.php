<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Purchase extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'supplier_id',
        'total_amount',
        'paid_amount',
        'status',
        'notes',
    ];

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    // Сколько по закупке вернули поставщику (проведённые возвраты) — на эту
    // сумму долг по закупке меньше, и платить её уже не нужно
    public static function returnedTotals(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('supplier_return_items as sri')
            ->join('supplier_returns as sr', 'sr.id', '=', 'sri.supplier_return_id')
            ->join('purchase_items as pi', 'pi.id', '=', 'sri.purchase_item_id')
            ->where('sr.status', 'confirmed')
            ->whereNull('sr.deleted_at')
            ->whereNull('sri.deleted_at')
            ->whereIn('pi.purchase_id', $ids)
            ->groupBy('pi.purchase_id')
            ->selectRaw('pi.purchase_id, SUM(sri.total) AS total')
            ->pluck('total', 'pi.purchase_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    public function returnedAmount(): float
    {
        return self::returnedTotals([$this->id])[$this->id] ?? 0.0;
    }

    // Осталось заплатить поставщику по этой закупке
    public function amountDue(): float
    {
        return round(max(0, (float) $this->total_amount - (float) $this->paid_amount - $this->returnedAmount()), 2);
    }
}
