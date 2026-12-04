<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Зарегистрированные кассы (WPF). Кассир входит бейджем + PIN только на кассе,
// которую один раз зарегистрировал администратор: бейдж — напечатанный
// штрихкод, и без привязки к кассе его фото + подсмотренный PIN давали бы
// вход откуда угодно (API доступен через публичный туннель).
//   token_hash — sha256 секрета кассы; сам секрет хранится только на кассе
return new class extends Migration
{
    public function up()
    {
        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('token_hash', 64)->unique();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('pos_terminals');
    }
};
