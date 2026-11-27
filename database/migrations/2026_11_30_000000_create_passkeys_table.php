<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100)->nullable();
            $table->string('credential_id', 512)->unique(); // base64url
            $table->text('public_key');                      // base64 of the COSE key (public part only)
            $table->unsignedBigInteger('counter')->default(0);
            $table->string('user_handle', 128);
            $table->string('aaguid', 64)->nullable();
            $table->json('transports')->nullable();
            $table->string('attestation_type', 30)->default('none');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
