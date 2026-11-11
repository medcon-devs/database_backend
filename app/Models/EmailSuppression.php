<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailSuppression extends Model
{
    public const REASON_UNSUBSCRIBED = 'unsubscribed';
    public const REASON_BOUNCE = 'bounce';
    public const REASON_COMPLAINT = 'complaint';
    public const REASON_MANUAL = 'manual';

    protected $table = 'email_suppressions';

    protected $fillable = ['email', 'reason', 'note', 'email_campaign_id', 'csv_data_id', 'created_by'];

    /** Suppressed addresses are always stored lower-cased and trimmed. */
    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = $value === null ? null : mb_strtolower(trim($value));
    }

    public function campaign()
    {
        return $this->belongsTo(EmailCampaign::class, 'email_campaign_id');
    }

    public function contact()
    {
        return $this->belongsTo(CSVData::class, 'csv_data_id')->withTrashed();
    }
}
