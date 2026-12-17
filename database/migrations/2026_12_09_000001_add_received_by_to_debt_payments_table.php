<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Кто из сотрудников принял деньги по долгу (для оплаты по QR пусто — платит банк).
class AddReceivedByToDebtPaymentsTable extends Migration
{
    public function up()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('received_by')->nullable()->after('payment_method');
        });

        // Старые наличные оплаты: сотрудник записан в приходе кассы
        DB::table('financial_transactions')
            ->where('trackable_type', 'App\Models\DebtPayment')
            ->where('category', 'debt_payment')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->each(function ($tx) {
                DB::table('debt_payments')
                    ->where('id', $tx->trackable_id)
                    ->where('payment_method', '!=', 'qr')
                    ->update(['received_by' => $tx->user_id]);
            });
    }

    public function down()
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->dropColumn('received_by');
        });
    }
}
