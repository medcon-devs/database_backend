<?php

namespace App\Http\Middleware;

use App\Services\Email\EmailApiKeyService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Authenticates requests from other systems with "Authorization: Bearer mk_...".
 * Wrong keys are throttled per IP; valid keys are limited per minute by their own setting.
 */
class AuthenticateEmailApiKey
{
    public function __construct(private EmailApiKeyService $keys) {}

    public function handle(Request $request, Closure $next)
    {
        $failures = 'email-api-key-failures:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failures, 20)) {
            return $this->error('TOO_MANY_ATTEMPTS', 'Too many invalid API keys. Try again later.', 429, RateLimiter::availableIn($failures));
        }

        $plain = (string) $request->bearerToken();
        $key = $plain !== '' ? $this->keys->authenticate($plain) : null;
        if (! $key) {
            RateLimiter::hit($failures, 60);

            return $this->error('INVALID_API_KEY', 'The API key is missing, invalid, expired or revoked.', 401);
        }

        $limiter = 'email-api-key:'.$key->id;
        if (RateLimiter::tooManyAttempts($limiter, $key->per_minute_limit)) {
            return $this->error('RATE_LIMITED', 'This API key sent too many requests. Slow down.', 429, RateLimiter::availableIn($limiter));
        }
        RateLimiter::hit($limiter, 60);

        // Record usage at most once a minute so a busy key does not write on every request.
        if (! $key->last_used_at || $key->last_used_at->diffInSeconds(now()) >= 60) {
            $key->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->save();
        }
        $request->attributes->set('email_api_key', $key);

        return $next($request);
    }

    private function error(string $code, string $message, int $status, ?int $retryAfter = null)
    {
        $response = response()->json(['code' => $code, 'message' => $message, 'status_code' => $status, 'status' => false], $status);
        if ($retryAfter) {
            $response->header('Retry-After', (string) $retryAfter);
        }

        return $response;
    }
}
