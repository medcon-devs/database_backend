<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailCampaign extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    /** Statuses in which content and audience may still be edited. */
    public const EDITABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_SCHEDULED];

    protected $table = 'email_campaigns';

    protected $fillable = [
        'name', 'subject', 'preheader', 'from_name', 'from_email', 'reply_to', 'sender_profile_id', 'template_id', 'folder_id',
        'html', 'variables', 'contact_ids', 'tag_ids', 'exclude_tag_ids', 'status',
        'recipient_count', 'excluded_invalid_email_count', 'excluded_duplicate_email_count',
        'excluded_unsubscribed_count', 'excluded_suppressed_count',
        'scheduled_at', 'started_at', 'sent_at', 'cancelled_at', 'last_error', 'created_by',
    ];

    protected $casts = [
        'variables' => 'array',
        'contact_ids' => 'array',
        'tag_ids' => 'array',
        'exclude_tag_ids' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'sent_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    public function recipients()
    {
        return $this->hasMany(EmailCampaignRecipient::class, 'email_campaign_id');
    }

    public function events()
    {
        return $this->hasMany(EmailEvent::class, 'email_campaign_id');
    }

    public function senderProfile()
    {
        return $this->belongsTo(EmailSenderProfile::class, 'sender_profile_id');
    }

    public function folder()
    {
        return $this->belongsTo(EmailCampaignFolder::class, 'folder_id');
    }

    public function template()
    {
        return $this->belongsTo(EmailTemplate::class, 'template_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
