<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailApiKey;
use App\Services\Email\EmailApiKeyService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmailApiKeyController extends Controller
{
    use EmailApiResponses;

    public function __construct(private EmailApiKeyService $keys) {}

    public function index()
    {
        $items = EmailApiKey::with(['domains:id,domain', 'creator:id,name'])->orderByRaw('revoked_at is not null')->orderByDesc('id')->get()
            ->map(fn (EmailApiKey $key) => $this->serialize($key))->all();

        return $this->ok($items, 'API keys retrieved successfully.');
    }

    /** The only response that ever contains the full key. */
    public function store(Request $request)
    {
        $input = $this->validated($request);
        [$key, $plain] = $this->keys->create($input, $request->user()->id);

        return $this->ok($this->serialize($key->load('creator:id,name')) + ['key' => $plain], 'API key created. Copy it now: it will not be shown again.', 201);
    }

    public function update(Request $request, EmailApiKey $apiKey)
    {
        $input = $this->validated($request, true);

        return $this->ok($this->serialize($this->keys->update($apiKey, $input)->load('creator:id,name')), 'API key updated successfully.');
    }

    public function revoke(EmailApiKey $apiKey)
    {
        return $this->ok($this->serialize($this->keys->revoke($apiKey)->load(['domains:id,domain', 'creator:id,name'])), 'API key revoked. It stopped working immediately.');
    }

    /** Removes a revoked key from the list (it can no longer be used anyway). */
    public function destroy(EmailApiKey $apiKey)
    {
        if (! $apiKey->isRevoked()) {
            throw ValidationException::withMessages(['key' => 'Revoke the key first.']);
        }
        $apiKey->delete();

        return $this->ok(null, 'API key deleted successfully.');
    }

    private function validated(Request $request, bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';
        $input = $request->validate([
            'name' => [$required, 'string', 'max:100'],
            'domain_ids' => [$required, 'array', 'min:1', 'max:50'],
            'domain_ids.*' => ['integer', Rule::exists('email_domains', 'id')],
            'per_minute_limit' => ['sometimes', 'integer', 'min:1', 'max:6000'],
            'daily_limit' => ['sometimes', 'integer', 'min:1', 'max:50000'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now', 'before:+5 years'],
        ]);
        if (! empty($input['expires_at'])) {
            // Stored as app.timezone wall time, like every other date in this system.
            $input['expires_at'] = Carbon::parse($input['expires_at'])->setTimezone(config('app.timezone'));
        }

        return $input;
    }

    private function serialize(EmailApiKey $key): array
    {
        $status = $key->isRevoked() ? 'revoked' : ($key->isExpired() ? 'expired' : 'active');

        return [
            'id' => $key->id,
            'name' => $key->name,
            'key_prefix' => $key->key_prefix,
            'status' => $status,
            'domains' => $key->domains->map(fn ($d) => ['id' => $d->id, 'domain' => $d->domain])->values()->all(),
            'per_minute_limit' => $key->per_minute_limit,
            'daily_limit' => $key->daily_limit,
            'expires_at' => $key->expires_at?->toIso8601String(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'last_used_ip' => $key->last_used_ip,
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'created_by' => $key->creator?->name,
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }
}
