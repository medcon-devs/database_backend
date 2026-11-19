<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sending domain registered in Amazon SES (Easy DKIM). Sender addresses must belong to a verified one.
        Schema::create('email_domains', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 190)->unique();
            $table->string('status', 20)->default('pending'); // pending | verified | failed
            $table->string('dkim_status', 30)->nullable();
            $table->json('dkim_tokens')->nullable();
            $table->string('configuration_set', 100)->nullable(); // per-domain SES configuration set (later phases)
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // A "from" identity on a domain: what campaigns (and later API keys) choose from.
        Schema::create('email_sender_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained('email_domains')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('from_name', 150);
            $table->string('from_email', 190)->unique();
            $table->string('reply_to', 190)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::table('email_campaigns', function (Blueprint $table) {
            $table->foreignId('sender_profile_id')->nullable()->after('reply_to')
                ->constrained('email_sender_profiles')->nullOnDelete();
        });

        $this->seedExistingSender();
    }

    /** The domain and sender campaigns already use (config) become the first, default profile. */
    private function seedExistingSender(): void
    {
        $email = mb_strtolower(trim((string) config('email_marketing.from_email', 'no-reply@medcon-me.com')));
        $domain = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        if ($domain === '') {
            return;
        }
        $now = now();
        $domainId = DB::table('email_domains')->insertGetId([
            'domain' => $domain, 'status' => 'verified', 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('email_sender_profiles')->insert([
            'domain_id' => $domainId,
            'name' => (string) config('email_marketing.from_name', 'Medcon'),
            'from_name' => (string) config('email_marketing.from_name', 'Medcon'),
            'from_email' => $email,
            'reply_to' => config('email_marketing.reply_to') ?: null,
            'is_default' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::table('email_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sender_profile_id');
        });
        Schema::dropIfExists('email_sender_profiles');
        Schema::dropIfExists('email_domains');
    }
};
