<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCoordinatesToAddressesTable extends Migration
{
    public function up()
    {
        // Точка, выбранная покупателем на карте. Хранится отдельно от
        // текстового адреса; у старых и введённых вручную адресов пусто.
        Schema::table('addresses', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
        });
    }

    public function down()
    {
        // По одной колонке: sqlite (тесты) не удаляет две за один вызов
        foreach (['latitude', 'longitude'] as $column) {
            Schema::table('addresses', function (Blueprint $table) use ($column) {
                $table->dropColumn($column);
            });
        }
    }
}
