<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailCampaignRecipient extends Model
{
    protected $table = 'email_campaign_recipients';

    protected $fillable = [
        'email_campaign_id', 'csv_data_id', 'email', 'firstname', 'lastname', 'merge_values',
        'status', 'ses_message_id', 'unsubscribe_token', 'open_count', 'click_count',
        'bounce_type', 'error_message', 'sent_at', 'delivered_at', 'opened_at', 'clicked_at',
        'bounced_at', 'complained_at', 'unsubscribed_at', 'failed_at',
    ];

    protected $hidden = ['unsubscribe_token'];

    protected $casts = [
        'merge_values' => 'array',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'opened_at' => 'datetime',
        'clicked_at' => 'datetime',
        'bounced_at' => 'datetime',
        'complained_at' => 'datetime',
        'unsubscribed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function campaign()
    {
        return $this->belongsTo(EmailCampaign::class, 'email_campaign_id');
    }

    public function contact()
    {
        return $this->belongsTo(CSVData::class, 'csv_data_id')->withTrashed();
    }
}
