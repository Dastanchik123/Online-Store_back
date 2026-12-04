<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Право labels.print_weighted — печать весовых этикеток на /admin/print-labels.
// Раньше штрихкод генерировали по праву products.edit, поэтому такие роли
// получают новое право сразу; остальным (кассирам) админ выдаёт его сам.
return new class extends Migration
{
    public function up()
    {
        $roles = DB::table('role_permissions')
            ->where('permission', 'products.edit')
            ->where('role', '!=', 'admin')
            ->distinct()
            ->pluck('role');

        foreach ($roles as $role) {
            DB::table('role_permissions')->updateOrInsert(
                ['role' => $role, 'permission' => 'labels.print_weighted'],
                ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down()
    {
        DB::table('role_permissions')->where('permission', 'labels.print_weighted')->delete();
    }
};
