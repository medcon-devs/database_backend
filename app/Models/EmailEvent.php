<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'email_events';

    protected $fillable = [
        'sns_message_id', 'event_type', 'ses_message_id', 'email_campaign_id',
        'email_campaign_recipient_id', 'email', 'link_url', 'link_hash', 'payload', 'occurred_at',
    ];

    protected $casts = ['payload' => 'array', 'occurred_at' => 'datetime'];

    public function campaign()
    {
        return $this->belongsTo(EmailCampaign::class, 'email_campaign_id');
    }

    public function recipient()
    {
        return $this->belongsTo(EmailCampaignRecipient::class, 'email_campaign_recipient_id');
    }
}
