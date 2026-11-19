<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailApiKey extends Model
{
    protected $table = 'email_api_keys';

    protected $fillable = ['name', 'key_prefix', 'key_hash', 'per_minute_limit', 'daily_limit', 'expires_at', 'last_used_at', 'last_used_ip', 'revoked_at', 'created_by'];

    protected $hidden = ['key_hash'];

    protected $casts = ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function domains()
    {
        return $this->belongsToMany(EmailDomain::class, 'email_api_key_domains', 'api_key_id', 'domain_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public static function hash(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }
}
