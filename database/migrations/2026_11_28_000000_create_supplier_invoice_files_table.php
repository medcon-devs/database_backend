<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An invoice can have several files (invoice, payment proof, contract...). Replaces the single-file columns. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoice_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->string('file_path');
            $table->string('file_name', 190);
            $table->string('file_mime', 100);
            $table->unsignedInteger('file_size');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Keep any file already attached with the old single-file columns.
        DB::table('supplier_invoices')->whereNotNull('file_path')->orderBy('id')->each(function ($invoice) {
            DB::table('supplier_invoice_files')->insert([
                'supplier_invoice_id' => $invoice->id, 'file_path' => $invoice->file_path, 'file_name' => $invoice->file_name ?? 'invoice',
                'file_mime' => $invoice->file_mime ?? 'application/octet-stream', 'file_size' => (int) $invoice->file_size,
                'created_by' => $invoice->created_by, 'created_at' => $invoice->updated_at ?? now(), 'updated_at' => $invoice->updated_at ?? now(),
            ]);
        });

        Schema::table('supplier_invoices', fn (Blueprint $table) => $table->dropColumn(['file_path', 'file_name', 'file_mime', 'file_size']));
    }

    public function down(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $table) {
            $table->string('file_path')->nullable();
            $table->string('file_name', 190)->nullable();
            $table->string('file_mime', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
        });
        Schema::dropIfExists('supplier_invoice_files');
    }
};
