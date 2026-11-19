<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailDomain extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_FAILED = 'failed';

    protected $table = 'email_domains';

    protected $fillable = ['domain', 'status', 'dkim_status', 'dkim_tokens', 'configuration_set', 'last_checked_at', 'verified_at', 'created_by'];

    protected $casts = ['dkim_tokens' => 'array', 'last_checked_at' => 'datetime', 'verified_at' => 'datetime'];

    public function profiles()
    {
        return $this->hasMany(EmailSenderProfile::class, 'domain_id');
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }
}
