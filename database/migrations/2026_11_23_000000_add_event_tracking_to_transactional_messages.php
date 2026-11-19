<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_transactional_messages', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable()->after('sent_at');
            $table->timestamp('bounced_at')->nullable()->after('delivered_at');
            $table->timestamp('complained_at')->nullable()->after('bounced_at');
            $table->string('bounce_type', 40)->nullable()->after('complained_at');
            $table->index(['domain_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::table('email_events', function (Blueprint $table) {
            $table->unsignedBigInteger('transactional_message_id')->nullable()->after('email_campaign_recipient_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('email_events', fn (Blueprint $table) => $table->dropColumn('transactional_message_id'));
        Schema::table('email_transactional_messages', function (Blueprint $table) {
            $table->dropIndex(['domain_id', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['delivered_at', 'bounced_at', 'complained_at', 'bounce_type']);
        });
    }
};
