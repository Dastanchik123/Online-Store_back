<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Журнал работы с должником: звонок, SMS, визит, заметка и обещание оплатить.
// По нему страница «Взыскание» показывает, кому уже звонили и кто не сдержал слово.
return new class extends Migration
{
    public function up()
    {
        Schema::create('debt_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_debt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // кто связывался
            $table->string('type', 20);              // call | sms | whatsapp | visit | note
            $table->string('outcome', 20)->nullable(); // reached | no_answer | promised | refused | wrong_number
            $table->text('note')->nullable();
            $table->date('promise_date')->nullable();
            $table->decimal('promise_amount', 15, 2)->nullable();
            $table->timestamps();

            $table->index(['customer_debt_id', 'created_at']);
            $table->index('promise_date');
        });
    }

    public function down()
    {
        Schema::dropIfExists('debt_contacts');
    }
};
