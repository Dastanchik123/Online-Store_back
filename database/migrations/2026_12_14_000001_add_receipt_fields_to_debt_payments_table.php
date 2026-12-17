<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Квитанция об оплате долга: цифры запоминаются на момент оплаты, чтобы
// повторная печать не менялась от более поздних платежей и возвратов.
// operation_id связывает выплаты одной оплаты (сумма клиента на несколько долгов).
class AddReceiptFieldsToDebtPaymentsTable extends Migration
{
    public function up()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->string('operation_id', 40)->nullable()->index();
            $table->decimal('debt_total', 12, 2)->nullable();
            $table->decimal('remaining_after', 12, 2)->nullable();
            $table->decimal('client_remaining_after', 12, 2)->nullable();
        });
    }

    public function down()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropIndex(['operation_id']);
            $table->dropColumn(['operation_id', 'debt_total', 'remaining_after', 'client_remaining_after']);
        });
    }
}
