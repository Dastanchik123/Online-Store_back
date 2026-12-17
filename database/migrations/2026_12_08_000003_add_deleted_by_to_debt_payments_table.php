<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Кто удалил оплату долга (когда — в deleted_at от мягкого удаления).
class AddDeletedByToDebtPaymentsTable extends Migration
{
    public function up()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('deleted_by')->nullable();
        });
    }

    public function down()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropColumn('deleted_by');
        });
    }
}
