<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailSenderProfile;
use Illuminate\Http\Request;

/** Endpoints for OTHER systems, authenticated with an email API key (no user login). */
class TransactionalController extends Controller
{
    use EmailApiResponses;

    /** Lets a system check its key and see what it may send from. */
    public function ping(Request $request)
    {
        $key = $request->attributes->get('email_api_key');
        $domainIds = $key->domains()->where('status', 'verified')->pluck('email_domains.id');
        $senders = EmailSenderProfile::whereIn('domain_id', $domainIds)->orderBy('from_email')->get(['name', 'from_name', 'from_email', 'reply_to']);

        return $this->ok([
            'key' => ['name' => $key->name, 'prefix' => $key->key_prefix, 'expires_at' => $key->expires_at?->toIso8601String()],
            'domains' => $key->domains()->where('status', 'verified')->pluck('domain')->values(),
            'senders' => $senders,
            'limits' => ['per_minute' => $key->per_minute_limit, 'per_day' => $key->daily_limit],
        ], 'API key is valid.');
    }
}
