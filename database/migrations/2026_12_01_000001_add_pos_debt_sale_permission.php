<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Продажа в долг стала правом роли pos.debt_sale (страница «Права доступа»);
// настройка pos_allow_debt по-прежнему включает долги для магазина целиком.
// Чтобы после обновления ничего не сломалось, выдаём право всем ролям кассы:
// раньше продавать в долг мог любой кассир. Лишним ролям админ его снимет.
return new class extends Migration
{
    public function up()
    {
        $posRoles = DB::table('role_permissions')
            ->whereIn('permission', ['pos.access', 'cashier.access'])
            ->where('role', '!=', 'admin')
            ->distinct()
            ->pluck('role');

        foreach ($posRoles as $role) {
            DB::table('role_permissions')->updateOrInsert(
                ['role' => $role, 'permission' => 'pos.debt_sale'],
                ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down()
    {
        DB::table('role_permissions')->where('permission', 'pos.debt_sale')->delete();
    }
};
