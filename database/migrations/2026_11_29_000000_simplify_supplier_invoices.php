<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Invoices get a client (SAJA, NOVO, Lilly...) and lose the payment status and paid date. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->string('client', 100)->nullable()->after('supplier_id');
        });
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->dropIndex(['supplier_id', 'status']);
            $table->dropColumn(['status', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->string('status', 20)->default('unpaid');
            $table->date('paid_at')->nullable();
            $table->index(['supplier_id', 'status']);
        });
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->dropColumn('client');
        });
    }
};
