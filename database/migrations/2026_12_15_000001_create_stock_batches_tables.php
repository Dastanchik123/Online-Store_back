<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Учёт себестоимости по партиям (ФИФО).
//
// stock_batches — партии товара: приход по закупке или ввод начальных остатков.
// Количество — в базовых единицах товара (кг, метр, штука), цена — за единицу.
//
// order_item_batches — из каких партий списана строка чека. batch_id = null —
// часть, под которую партии не было (себестоимость 0, чек помечается).
//
// order_items.cost_amount — себестоимость всей строки на момент продажи;
// uncovered_quantity — сколько единиц продано без партии.
return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_item_id')->nullable()->index();
            $table->string('source', 20)->default('purchase'); // purchase | opening
            $table->timestamp('received_at');
            $table->decimal('quantity', 14, 3);
            $table->decimal('remaining', 14, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'received_at', 'id']);
        });

        Schema::create('order_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('stock_batch_id')->nullable()->index();
            $table->decimal('quantity', 14, 3);
            $table->decimal('returned_quantity', 14, 3)->default(0);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->timestamps();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('cost_amount', 14, 2)->nullable()->after('purchase_price');
            $table->decimal('uncovered_quantity', 14, 3)->default(0)->after('cost_amount');
        });

        // Старые продажи: себестоимость — как считалась раньше (закупочная
        // цена в строке × количество в базовых единицах). Без цены — вся
        // строка «без партии».
        $units = '(order_items.quantity * (CASE WHEN order_items.is_package AND COALESCE((SELECT package_size FROM products WHERE products.id = order_items.product_id), 0) > 0'
            . ' THEN (SELECT package_size FROM products WHERE products.id = order_items.product_id) ELSE 1 END))';

        DB::statement("UPDATE order_items SET cost_amount = COALESCE(purchase_price, 0) * {$units}");
        DB::statement("UPDATE order_items SET uncovered_quantity = {$units} WHERE COALESCE(purchase_price, 0) <= 0");
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['cost_amount', 'uncovered_quantity']);
        });
        Schema::dropIfExists('order_item_batches');
        Schema::dropIfExists('stock_batches');
    }
};
