<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('invoice_number', 100);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3)->default('AED');
            $table->string('status', 20)->default('unpaid'); // unpaid | paid | cancelled ("overdue" is worked out from the due date)
            $table->date('paid_at')->nullable();
            $table->text('notes')->nullable();
            // One private file per invoice (kept on the server, never a public link).
            $table->string('file_path')->nullable();
            $table->string('file_name', 190)->nullable();
            $table->string('file_mime', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['supplier_id', 'invoice_number']);
            $table->index(['supplier_id', 'status']);
        });

        foreach (config('permissions.groups.supplier_invoices.permissions') as $name => $label) {
            DB::table('permissions')->updateOrInsert(['name' => $name], ['label' => $label, 'group' => 'supplier_invoices', 'subgroup' => null]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'like', 'supplier_invoices.%')->delete();
        Schema::dropIfExists('supplier_invoices');
    }
};
