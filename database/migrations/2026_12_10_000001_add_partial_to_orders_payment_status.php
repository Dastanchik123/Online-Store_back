<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddPartialToOrdersPaymentStatus extends Migration
{
    // enum в Postgres — CHECK-ограничение; пересоздаём его с 'partial'.
    // В sqlite (тесты) значение добавлено прямо в create_orders_table.
    public function up()
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_payment_status_check');
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_status_check CHECK (payment_status::text IN ('pending','paid','partial','failed','refunded'))");
        }
    }

    public function down()
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("UPDATE orders SET payment_status = 'pending' WHERE payment_status = 'partial'");
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_payment_status_check');
            DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_status_check CHECK (payment_status::text IN ('pending','paid','failed','refunded'))");
        }
    }
}
