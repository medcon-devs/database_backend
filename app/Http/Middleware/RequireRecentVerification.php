<?php

namespace App\Http\Middleware;

use App\Services\ReauthService;
use Closure;
use Illuminate\Http\Request;

/** Contacts requests are refused unless the user verified with their fingerprint / laptop password in the last few minutes. */
class RequireRecentVerification
{
    public function __construct(private readonly ReauthService $reauth)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! config('webauthn.enforce') || ! $user || ! $request->is(...array_map(fn ($path) => 'api/'.$path, config('webauthn.protected_paths')))) {
            return $next($request);
        }
        if (! $this->reauth->hasPasskey($user)) {
            return response()->json(['message' => 'Register this device to continue.', 'code' => 'REAUTH_ENROLL_REQUIRED'], 423);
        }
        if (! $this->reauth->isFresh($user)) {
            return response()->json(['message' => 'Please verify it is you to continue.', 'code' => 'REAUTH_REQUIRED'], 423);
        }

        return $next($request);
    }
}
