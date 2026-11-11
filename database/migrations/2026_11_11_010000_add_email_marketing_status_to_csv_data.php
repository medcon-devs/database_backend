<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Business decision (2026-11-11): every existing and newly imported contact
        // starts as "subscribed". Unsubscribes, bounces and complaints move a contact
        // out of this state automatically.
        Schema::table('csv_data', function (Blueprint $table) {
            // subscribed | unsubscribed | bounced | complained | pending
            $table->string('email_marketing_status', 20)->default('subscribed')->after('email')->index();
            $table->timestamp('email_marketing_status_updated_at')->nullable()->after('email_marketing_status');
        });
    }

    public function down(): void
    {
        Schema::table('csv_data', function (Blueprint $table) {
            $table->dropIndex(['email_marketing_status']);
            $table->dropColumn(['email_marketing_status', 'email_marketing_status_updated_at']);
        });
    }
};
