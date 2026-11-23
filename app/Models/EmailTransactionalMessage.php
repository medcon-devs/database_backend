<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EmailTransactionalMessage extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_COMPLAINED = 'complained';
    public const STATUS_FAILED = 'failed';

    protected $table = 'email_transactional_messages';

    protected $guarded = [];

    protected $hidden = ['html', 'text'];

    protected $casts = ['cc' => 'array', 'bcc' => 'array', 'attachments' => 'array', 'sent_at' => 'datetime', 'delivered_at' => 'datetime', 'bounced_at' => 'datetime', 'complained_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $message) {
            $message->public_id ??= (string) Str::ulid();
        });
    }

    public function apiKey()
    {
        return $this->belongsTo(EmailApiKey::class, 'api_key_id');
    }

    public function domain()
    {
        return $this->belongsTo(EmailDomain::class, 'domain_id');
    }
}
