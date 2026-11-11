<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Permission rows are only seeded from config/permissions.php by the original
     * roles migration, so new keys must be inserted explicitly. Super administrators
     * already receive every permission through roles.is_super_admin; other roles get
     * email access only when an administrator grants it from the Roles screen.
     */
    public function up(): void
    {
        $definition = config('permissions.groups.email');

        foreach ($definition['subgroups'] as $subgroup => $set) {
            foreach ($set['permissions'] as $name => $label) {
                DB::table('permissions')->updateOrInsert(
                    ['name' => $name],
                    ['label' => $label, 'group' => 'email', 'subgroup' => $subgroup]
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('group', 'email')->delete();
    }
};
