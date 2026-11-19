<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailDomain extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_FAILED = 'failed';

    protected $table = 'email_domains';

    protected $fillable = ['domain', 'status', 'dkim_status', 'dkim_tokens', 'configuration_set', 'daily_limit', 'paused_at', 'pause_reason', 'paused_automatically', 'last_checked_at', 'verified_at', 'created_by'];

    protected $casts = ['dkim_tokens' => 'array', 'last_checked_at' => 'datetime', 'paused_at' => 'datetime', 'paused_automatically' => 'boolean', 'verified_at' => 'datetime'];

    public function profiles()
    {
        return $this->hasMany(EmailSenderProfile::class, 'domain_id');
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }
}
