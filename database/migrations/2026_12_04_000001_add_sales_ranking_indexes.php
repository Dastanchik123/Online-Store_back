<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Индексы под страницу «Рейтинг продаж»: отчёт всегда режет заказы по каналу и
// диапазону дат. Одиночный индекс по channel уже есть (его создала миграция
// add_channel_and_terminal_id), по created_at — нет; составной покрывает оба
// условия. order_items.order_id/product_id и products.category_id проиндексированы
// исходными миграциями.
return new class extends Migration
{
    public function up()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['channel', 'created_at'], 'orders_channel_created_at_idx');
            $table->index('terminal_id', 'orders_terminal_id_idx');
        });
    }

    public function down()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_channel_created_at_idx');
            $table->dropIndex('orders_terminal_id_idx');
        });
    }
};
