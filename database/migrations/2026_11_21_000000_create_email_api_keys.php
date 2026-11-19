<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keys that let other systems send email through this one. Only a SHA-256 hash is stored:
        // the full key is shown once, when it is created.
        Schema::create('email_api_keys', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('key_prefix', 16); // first characters, so people can recognise a key
            $table->char('key_hash', 64)->unique();
            $table->unsignedInteger('per_minute_limit')->default(120);
            $table->unsignedInteger('daily_limit')->default(5000);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A key may only send from the domains it is attached to.
        Schema::create('email_api_key_domains', function (Blueprint $table) {
            $table->foreignId('api_key_id')->constrained('email_api_keys')->cascadeOnDelete();
            $table->foreignId('domain_id')->constrained('email_domains')->cascadeOnDelete();
            $table->primary(['api_key_id', 'domain_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_api_key_domains');
        Schema::dropIfExists('email_api_keys');
    }
};
