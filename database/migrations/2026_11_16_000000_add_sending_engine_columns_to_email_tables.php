<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_campaigns', function (Blueprint $table) {
            // Why a campaign stopped (account paused, unverified sender, ...).
            $table->text('last_error')->nullable()->after('cancelled_at');
        });
        Schema::table('email_campaign_recipients', function (Blueprint $table) {
            // Rolling 24h count for the optional daily cap.
            $table->index('sent_at', 'email_recipient_sent_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('email_campaign_recipients', function (Blueprint $table) {
            $table->dropIndex('email_recipient_sent_at_index');
        });
        Schema::table('email_campaigns', function (Blueprint $table) {
            $table->dropColumn('last_error');
        });
    }
};
