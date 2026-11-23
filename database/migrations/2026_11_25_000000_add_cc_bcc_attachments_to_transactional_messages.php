<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_transactional_messages', function (Blueprint $table) {
            $table->json('cc')->nullable()->after('to_email');
            $table->json('bcc')->nullable()->after('cc');
            // [{name, type, size, path}] of files kept on disk only until the email is sent.
            $table->json('attachments')->nullable()->after('text');
        });
    }

    public function down(): void
    {
        Schema::table('email_transactional_messages', fn (Blueprint $table) => $table->dropColumn(['cc', 'bcc', 'attachments']));
    }
};
