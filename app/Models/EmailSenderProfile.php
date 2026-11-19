<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailSenderProfile extends Model
{
    protected $table = 'email_sender_profiles';

    protected $fillable = ['domain_id', 'name', 'from_name', 'from_email', 'reply_to', 'is_default'];

    protected $casts = ['is_default' => 'boolean'];

    public function domain()
    {
        return $this->belongsTo(EmailDomain::class, 'domain_id');
    }

    public function campaigns()
    {
        return $this->hasMany(EmailCampaign::class, 'sender_profile_id');
    }
}
