<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FCM-токены устройств мобильного приложения: на них уходят push-уведомления
// о статусе заказа. Один токен — одно устройство; при входе с другого
// аккаунта токен переходит к новому пользователю.
return new class extends Migration
{
    public function up()
    {
        Schema::create('push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 512)->unique();
            $table->string('platform', 16)->default('android'); // android | ios
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('push_tokens');
    }
};
