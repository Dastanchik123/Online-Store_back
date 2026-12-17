<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Скидка по товару (цена со скидкой в карточке) раньше терялась: в позиции
// хранилась только цена продажи. Теперь рядом лежит цена до скидки, а в
// заказе — сумма таких скидок в сомах, чтобы показать её на чеке.
// orders.discount (купон + ручная скидка) не меняется, subtotal по-прежнему
// считается по ценам продажи — отчёты и возвраты работают как раньше.
return new class extends Migration
{
    public function up()
    {
        if (! Schema::hasColumn('order_items', 'original_price')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->decimal('original_price', 10, 2)->nullable()->after('price');
            });
        }

        if (! Schema::hasColumn('orders', 'items_discount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('items_discount', 12, 2)->default(0)->after('manual_discount');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('order_items', 'original_price')) {
            Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('original_price'));
        }
        if (Schema::hasColumn('orders', 'items_discount')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('items_discount'));
        }
    }
};
