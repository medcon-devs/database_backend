<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (config('permissions.groups.email.subgroups.messages.permissions') as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['label' => $label, 'group' => 'email', 'subgroup' => 'messages']
            );
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'email.messages.view')->delete();
    }
};
