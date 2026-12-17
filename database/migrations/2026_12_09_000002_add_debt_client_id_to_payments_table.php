<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// QR на общую сумму клиента: платёж привязан к самому старому долгу (customer_debt_id),
// а debt_client_id говорит, что после оплаты сумма распределяется на все долги клиента.
class AddDebtClientIdToPaymentsTable extends Migration
{
    public function up()
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('debt_client_id')->nullable()->after('customer_debt_id');
        });
    }

    public function down()
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('debt_client_id');
        });
    }
}
