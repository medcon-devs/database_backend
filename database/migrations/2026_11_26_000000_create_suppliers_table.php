<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('service', 255)->index();
            $table->string('company', 255)->index();
            $table->string('contact_person', 255)->nullable();
            $table->string('contact_number', 50)->nullable();
            $table->string('email', 255)->nullable()->index();
            $table->string('country', 255)->index();
            $table->string('status', 20)->default('active')->index(); // active | archived
            $table->string('microsoft_tenant_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        foreach (config('permissions.groups.suppliers.permissions') as $name => $label) {
            DB::table('permissions')->updateOrInsert(['name' => $name], ['label' => $label, 'group' => 'suppliers', 'subgroup' => null]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'like', 'suppliers.%')->delete();
        Schema::dropIfExists('suppliers');
    }
};
