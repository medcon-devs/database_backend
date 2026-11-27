<?php

namespace App\Http\Controllers;

use App\Models\Passkey;
use App\Models\RefreshToken;
use App\Services\ReauthService;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Fingerprint / laptop-password re-verification for the Contacts pages (Passkeys). */
class ReauthController extends Controller
{
    public function __construct(private readonly ReauthService $reauth)
    {
    }

    public function status(Request $request)
    {
        $user = $request->user();
        $until = $this->reauth->verifiedUntil($user);

        return response()->json(['data' => [
            'enforced' => (bool) config('webauthn.enforce'),
            'registered' => $this->reauth->hasPasskey($user),
            'verified' => $until !== null,
            'verified_until' => $until, // unix seconds
            'minutes' => config('webauthn.reauth_minutes'),
            'server_time' => time(),
            'passkeys' => Passkey::where('user_id', $user->id)->orderBy('id')->get(['id', 'name', 'last_used_at', 'created_at']),
        ]]);
    }

    public function registerOptions(Request $request)
    {
        return response()->json(['data' => $this->reauth->creationOptions($request->user())]);
    }

    public function register(Request $request)
    {
        $input = $request->validate(['credential' => ['required', 'array'], 'name' => ['nullable', 'string', 'max:100']]);
        try {
            $this->reauth->register($request->user(), $input['credential'], $input['name'] ?? null);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The device could not be registered. Please try again.', 'code' => 'PASSKEY_REGISTER_FAILED'], 422);
        }
        // Registering proves the person is at the keyboard, so start the clock.
        $until = $this->reauth->markVerified($request->user());

        return response()->json(['data' => ['verified_until' => $until, 'server_time' => time()], 'message' => 'Device registered.'], 201);
    }

    public function verifyOptions(Request $request)
    {
        if (! $this->reauth->hasPasskey($request->user())) {
            return response()->json(['message' => 'Register this device first.', 'code' => 'REAUTH_ENROLL_REQUIRED'], 423);
        }

        return response()->json(['data' => $this->reauth->requestOptions($request->user())]);
    }

    public function verify(Request $request)
    {
        $input = $request->validate(['credential' => ['required', 'array']]);
        try {
            $until = $this->reauth->verify($request->user(), $input['credential']);
        } catch (\Throwable $e) {
            return $this->failed($request, $e->getMessage());
        }

        return response()->json(['data' => ['verified_until' => $until, 'server_time' => time()], 'message' => 'Verified.']);
    }

    /** The browser reports a cancelled or timed-out prompt, which counts as a failed attempt. */
    public function fail(Request $request)
    {
        return $this->failed($request, 'The verification was cancelled.');
    }

    private function failed(Request $request, string $reason)
    {
        $user = $request->user();
        $left = $this->reauth->recordFailure($user);
        if ($left > 0) {
            return response()->json(['message' => 'Verification failed. '.$left.' attempt'.($left === 1 ? '' : 's').' left.', 'code' => 'REAUTH_FAILED', 'attempts_left' => $left], 422);
        }

        // Too many failures: end every session of this user.
        RefreshToken::where('user_id', $user->id)->delete();
        $this->reauth->clear($user);
        try {
            JWTAuth::invalidate(JWTAuth::getToken());
        } catch (\Throwable) {
            // already invalid
        }

        return response()->json(['message' => 'Verification failed too many times. You have been signed out.', 'code' => 'REAUTH_LOCKOUT'], 401);
    }

    public function destroy(Request $request, int $passkey)
    {
        Passkey::where('user_id', $request->user()->id)->findOrFail($passkey)->delete();

        return response()->json(['message' => 'Device removed.']);
    }
}
