<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Кассовые смены на сервере: открытие, внесения и изъятия, X/Z-отчёты.
// Раньше смена жила только в файле на компьютере кассы, а таблица pos_shifts
// была пустой заготовкой (id + timestamps, никто в неё не писал) — создаём
// её заново с нужными колонками.
return new class extends Migration
{
    public function up()
    {
        Schema::dropIfExists('pos_shifts');

        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            // Чей это денежный ящик: «terminal:5» (касса, вход бейджем) или
            // «user:12» (вход паролем). На одной кассе кассиры меняются,
            // а смена остаётся — деньги в ящике те же.
            $table->string('register_key', 40);
            // Заполнено только у открытой смены: уникальный индекс не даёт
            // открыть вторую смену на том же ящике при одновременных запросах
            $table->string('open_register_key', 40)->nullable()->unique();
            $table->string('register', 20)->default('wpf'); // wpf | web
            $table->foreignId('terminal_id')->nullable()->constrained('pos_terminals')->nullOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_cash', 12, 2)->default(0);
            // Заполняются при закрытии (Z-отчёт)
            $table->decimal('expected_cash', 12, 2)->nullable();
            $table->decimal('counted_cash', 12, 2)->nullable();
            $table->decimal('cash_difference', 12, 2)->nullable();
            $table->json('z_report')->nullable();
            $table->timestamps();

            $table->index(['register_key', 'opened_at']);
            $table->index(['opened_at']);
        });

        Schema::create('pos_cash_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_shift_id')->constrained('pos_shifts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20); // deposit | withdrawal
            $table->decimal('amount', 12, 2);
            $table->string('comment', 255)->nullable();
            $table->timestamps();

            $table->index(['type', 'created_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('pos_shift_id')->nullable()->constrained('pos_shifts')->nullOnDelete();
        });

        // Наличные, прошедшие через ящик смены: продажи, оплаты долгов, возвраты
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->foreignId('pos_shift_id')->nullable()->constrained('pos_shifts')->nullOnDelete();
        });
    }

    public function down()
    {
        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_shift_id');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_shift_id');
        });
        Schema::dropIfExists('pos_cash_operations');
        Schema::dropIfExists('pos_shifts');

        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
    }
};
