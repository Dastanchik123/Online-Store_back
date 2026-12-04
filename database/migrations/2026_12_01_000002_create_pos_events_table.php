<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Журнал действий на кассе: убранные позиции, очищенные и отменённые чеки,
// отложенные чеки. Кассир только пишет (молча), читает администратор.
return new class extends Migration
{
    public function up()
    {
        Schema::create('pos_events', function (Blueprint $table) {
            $table->id();
            // Идентификатор события с кассы: повторная отправка после обрыва
            // связи не создаёт дубль
            $table->uuid('uuid')->unique();
            // Кто действовал на кассе и под чьим входом запись пришла (касса
            // могла отправить накопленное уже после смены кассира)
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 40);
            $table->string('register', 20)->default('web'); // web | wpf
            // Связывает «отложил → вернул → удалил» одного чека
            $table->string('receipt_uid', 64)->nullable();
            $table->unsignedInteger('receipt_number')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->json('items')->nullable();
            $table->timestamp('occurred_at');
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['occurred_at']);
            $table->index(['user_id', 'type']);
            $table->index(['receipt_uid']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('pos_events');
    }
};
