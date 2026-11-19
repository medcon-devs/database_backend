<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailCampaignFolder extends Model
{
    /** Deepest allowed nesting (client > event > ... ). */
    public const MAX_DEPTH = 5;

    protected $table = 'email_campaign_folders';

    protected $fillable = ['name', 'parent_id', 'created_by'];

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function campaigns()
    {
        return $this->hasMany(EmailCampaign::class, 'folder_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
