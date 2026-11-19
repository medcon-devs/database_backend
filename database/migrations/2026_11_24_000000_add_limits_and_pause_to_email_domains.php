<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_domains', function (Blueprint $table) {
            $table->unsignedInteger('daily_limit')->nullable()->after('configuration_set'); // API emails per day; null = no domain cap
            $table->timestamp('paused_at')->nullable()->after('daily_limit');
            $table->string('pause_reason', 255)->nullable()->after('paused_at');
            $table->boolean('paused_automatically')->default(false)->after('pause_reason');
        });
    }

    public function down(): void
    {
        Schema::table('email_domains', fn (Blueprint $table) => $table->dropColumn(['daily_limit', 'paused_at', 'pause_reason', 'paused_automatically']));
    }
};
