<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (config('permissions.groups.email.subgroups.api_keys.permissions') as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['label' => $label, 'group' => 'email', 'subgroup' => 'api_keys']
            );
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', ['email.api_keys.view', 'email.api_keys.manage'])->delete();
    }
};
