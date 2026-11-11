<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reusable pasted-HTML templates.
        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('subject', 255);
            $table->string('preheader', 255)->nullable();
            $table->longText('html');
            // Default placeholder mapping, copied into a campaign when the template is used.
            $table->json('variables')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('email_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('subject', 255);
            $table->string('preheader', 255)->nullable();
            $table->string('from_name', 150);
            $table->string('from_email', 255);
            $table->string('reply_to', 255)->nullable();
            $table->foreignId('template_id')->nullable()->constrained('email_templates')->nullOnDelete();
            $table->longText('html');
            // {"name": {"source": "field", "field": "firstname", "fallback": ""}, "link": {"source": "text", "value": "https://..."}}
            $table->json('variables')->nullable();
            // Audience selectors (union of contacts + tags, minus excluded tags).
            $table->json('contact_ids')->nullable();
            $table->json('tag_ids')->nullable();
            $table->json('exclude_tag_ids')->nullable();
            // draft | scheduled | sending | sent | cancelled | failed
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('excluded_invalid_email_count')->default(0);
            $table->unsignedInteger('excluded_duplicate_email_count')->default(0);
            $table->unsignedInteger('excluded_unsubscribed_count')->default(0);
            $table->unsignedInteger('excluded_suppressed_count')->default(0);
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Immutable per-recipient snapshot taken when the campaign starts sending.
        Schema::create('email_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('email_campaign_id')->constrained('email_campaigns')->cascadeOnDelete();
            $table->foreignId('csv_data_id')->nullable()->constrained('csv_data')->nullOnDelete();
            $table->string('email', 255);
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            // Resolved placeholder values for this recipient (audit of what was sent).
            $table->json('merge_values')->nullable();
            // pending | queued | sent | delivered | opened | clicked | bounced | complained | unsubscribed | failed | suppressed
            $table->string('status', 20)->default('pending');
            $table->string('ses_message_id', 100)->nullable()->unique();
            $table->string('unsubscribe_token', 64)->unique();
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->string('bounce_type', 30)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('bounced_at')->nullable();
            $table->timestamp('complained_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['email_campaign_id', 'email'], 'email_recipient_campaign_email_unique');
            $table->index(['email_campaign_id', 'status'], 'email_recipient_campaign_status_index');
        });

        // Addresses that must never receive marketing email again.
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 255)->unique();
            // unsubscribed | bounce | complaint | manual
            $table->string('reason', 20)->index();
            $table->string('note', 500)->nullable();
            $table->foreignId('email_campaign_id')->nullable()->constrained('email_campaigns')->nullOnDelete();
            $table->foreignId('csv_data_id')->nullable()->constrained('csv_data')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Raw SES events received through SNS (deduplicated by SNS MessageId).
        Schema::create('email_events', function (Blueprint $table) {
            $table->id();
            $table->string('sns_message_id', 100)->unique();
            // send | delivery | open | click | bounce | complaint | reject | rendering_failure | delivery_delay
            $table->string('event_type', 30)->index();
            $table->string('ses_message_id', 100)->nullable()->index();
            $table->foreignId('email_campaign_id')->nullable()->constrained('email_campaigns')->nullOnDelete();
            $table->foreignId('email_campaign_recipient_id')->nullable()->constrained('email_campaign_recipients')->nullOnDelete();
            $table->string('email', 255)->nullable();
            // Click events only: used for per-link statistics.
            $table->text('link_url')->nullable();
            $table->char('link_hash', 64)->nullable();
            $table->json('payload');
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['email_campaign_id', 'event_type', 'link_hash'], 'email_events_campaign_link_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_events');
        Schema::dropIfExists('email_suppressions');
        Schema::dropIfExists('email_campaign_recipients');
        Schema::dropIfExists('email_campaigns');
        Schema::dropIfExists('email_templates');
    }
};
