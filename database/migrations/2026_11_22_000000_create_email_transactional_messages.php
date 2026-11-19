<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per email sent for another system through the API (one-to-one, not campaigns).
        Schema::create('email_transactional_messages', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique(); // ULID returned to the caller
            $table->foreignId('api_key_id')->nullable()->constrained('email_api_keys')->nullOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained('email_domains')->nullOnDelete();
            $table->string('from_name', 150)->nullable();
            $table->string('from_email', 190);
            $table->string('reply_to', 190)->nullable();
            $table->string('to_email', 190)->index();
            $table->string('subject', 255);
            // The rendered body is kept only while the message waits to be sent, then erased
            // (it can contain one-time codes or personal links).
            $table->longText('html')->nullable();
            $table->longText('text')->nullable();
            $table->string('reference', 100)->nullable(); // the caller's own id (order number, ...)
            $table->string('idempotency_key', 100)->nullable();
            $table->string('status', 20)->default('queued')->index(); // queued|sent|delivered|bounced|complained|failed
            $table->string('provider_message_id', 100)->nullable()->index();
            $table->string('error_code', 100)->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['api_key_id', 'created_at']);
            $table->unique(['api_key_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_transactional_messages');
    }
};
