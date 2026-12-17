<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

use App\Traits\HasUuid;

class Product extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'description',
        'short_description',
        'sku',
        'purchase_price',
        'price',
        'sale_price',
        'stock_quantity',
        'in_stock',
        'is_active',
        'image',
        'images',
        'category_id',
        'weight',
        'dimensions',
        'unit',
        'package_unit',
        'package_size',
        'package_price',
        'package_purchase_price',
        'attributes',
        'views_count',
        'sales_count',
        'is_rentable',
        'rental_price_per_day',
        'security_deposit',
        'is_hot',
        'hot_order',
        'hot_group',
        'is_weighted',
        'min_weight',
        'max_weight',
    ];

    protected $casts = [
        'purchase_price'       => 'decimal:2',
        'price'                => 'decimal:2',
        'sale_price'           => 'decimal:2',
        'stock_quantity'       => 'decimal:3',
        'package_size'         => 'decimal:3',
        'package_price'        => 'decimal:2',
        'package_purchase_price' => 'decimal:2',
        'is_weighted'          => 'boolean',
        'min_weight'           => 'decimal:3',
        'max_weight'           => 'decimal:3',
        'in_stock'             => 'boolean',
        'is_active'            => 'boolean',
        'is_rentable'          => 'boolean',
        'rental_price_per_day' => 'decimal:2',
        'security_deposit'     => 'decimal:2',
        'images'               => 'array',
        'attributes'           => 'array',
        'weight'               => 'decimal:2',
        'is_hot'               => 'boolean',
        'hot_order'            => 'integer',
        'hot_group'            => 'string',
    ];

    protected $appends = ['image_url', 'images_urls'];

    
    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function cartItems()
    {
        return $this->hasMany(CartItem::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function rentals()
    {
        return $this->hasMany(Rental::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    
    public function getFinalPriceAttribute()
    {
        return $this->sale_price ?? $this->price;
    }

    // Штучный товар нельзя продать в количестве 0.001 — дробное количество
    // допустимо только для весовых/метражных единиц.
    public function requiresWholeQuantity(): bool
    {
        if ($this->is_weighted) {
            return false;
        }

        return in_array(mb_strtolower(trim((string) $this->unit), 'UTF-8'), ['', 'шт', 'шт.', 'pcs'], true);
    }

    // Цена до скидки, если товар продан по цене со скидки из карточки.
    // null — скидки нет: цена совпадает с обычной, продана упаковка (у неё
    // нет цены со скидкой) или кассир сам поставил другую цену.
    public function promoOriginalPrice(float $soldPrice, bool $isPackage = false): ?float
    {
        if ($isPackage || $this->sale_price === null) {
            return null;
        }

        $regular = (float) $this->price;
        $promo   = (float) $this->sale_price;

        if ($promo <= 0 || $promo >= $regular || abs($soldPrice - $promo) > 0.01) {
            return null;
        }

        return round($regular, 2);
    }

    public function getDiscountPercentageAttribute()
    {
        if ($this->sale_price && $this->price > $this->sale_price) {
            return round((($this->price - $this->sale_price) / $this->price) * 100);
        }
        return 0;
    }

    public function getAverageRatingAttribute()
    {
        return $this->reviews()->where('is_approved', true)->avg('rating') ?? 0;
    }

    public function getImageUrlAttribute()
    {
        return $this->image ? asset('storage/' . $this->image) : null;
    }

    public function getImagesUrlsAttribute()
    {
        if (empty($this->images)) {
            return [];
        }
        return array_map(function ($path) {
            return asset('storage/' . $path);
        }, $this->images);
    }
}
