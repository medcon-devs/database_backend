<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Folders can be nested (client > event > campaigns). Deleting a folder is handled in code:
        // its campaigns and sub-folders move up to the parent, nothing else is deleted.
        Schema::create('email_campaign_folders', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->foreignId('parent_id')->nullable()->constrained('email_campaign_folders')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['parent_id', 'name']);
        });

        Schema::table('email_campaigns', function (Blueprint $table) {
            $table->foreignId('folder_id')->nullable()->after('template_id')
                ->constrained('email_campaign_folders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('email_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('folder_id');
        });
        Schema::dropIfExists('email_campaign_folders');
    }
};
