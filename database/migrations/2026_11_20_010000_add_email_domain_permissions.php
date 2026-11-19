<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Inserts the new "domains" permissions (same approach as add_email_permissions). */
    public function up(): void
    {
        $set = config('permissions.groups.email.subgroups.domains');
        foreach ($set['permissions'] as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['label' => $label, 'group' => 'email', 'subgroup' => 'domains']
            );
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', ['email.domains.view', 'email.domains.manage'])->delete();
    }
};
