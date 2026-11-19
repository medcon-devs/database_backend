<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailDomain;
use App\Models\EmailSenderProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmailSenderProfileController extends Controller
{
    use EmailApiResponses;

    public function index()
    {
        $items = EmailSenderProfile::with('domain')->withCount('campaigns')->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn (EmailSenderProfile $p) => $this->serialize($p))->all();

        return $this->ok($items, 'Sender profiles retrieved successfully.');
    }

    public function store(Request $request)
    {
        $input = $request->validate($this->rules());
        $domain = EmailDomain::findOrFail($input['domain_id']);
        $email = $this->addressOnDomain($input['local_part'], $domain);

        $profile = DB::transaction(function () use ($input, $domain, $email) {
            $first = ! EmailSenderProfile::where('is_default', true)->exists();
            $profile = EmailSenderProfile::create([
                'domain_id' => $domain->id,
                'name' => $input['name'],
                'from_name' => $input['from_name'],
                'from_email' => $email,
                'reply_to' => $input['reply_to'] ?? null,
                'is_default' => $first && $domain->isVerified(),
            ]);

            return $profile;
        });

        return $this->ok($this->serialize($profile->load('domain')->loadCount('campaigns')), 'Sender profile created successfully.', 201);
    }

    public function update(Request $request, EmailSenderProfile $profile)
    {
        $input = $request->validate(array_merge($this->rules($profile), ['domain_id' => ['prohibited']]));
        $profile->update([
            'name' => $input['name'],
            'from_name' => $input['from_name'],
            'from_email' => $this->addressOnDomain($input['local_part'], $profile->domain),
            'reply_to' => $input['reply_to'] ?? null,
        ]);

        return $this->ok($this->serialize($profile->refresh()->load('domain')->loadCount('campaigns')), 'Sender profile updated successfully.');
    }

    public function makeDefault(EmailSenderProfile $profile)
    {
        if (! $profile->load('domain')->domain->isVerified()) {
            throw ValidationException::withMessages(['profile' => 'Only a profile on a verified domain can be the default.']);
        }
        DB::transaction(function () use ($profile) {
            EmailSenderProfile::where('is_default', true)->update(['is_default' => false]);
            $profile->update(['is_default' => true]);
        });

        return $this->ok($this->serialize($profile->refresh()->load('domain')->loadCount('campaigns')), 'Default sender profile changed.');
    }

    public function destroy(EmailSenderProfile $profile)
    {
        if ($profile->is_default) {
            throw ValidationException::withMessages(['profile' => 'Choose another default profile before deleting this one.']);
        }
        // Campaigns that used it fall back to the default profile (sender_profile_id becomes null).
        $profile->delete();

        return $this->ok(null, 'Sender profile deleted successfully.');
    }

    private function rules(?EmailSenderProfile $ignore = null): array
    {
        return [
            'domain_id' => ['required', 'integer', Rule::exists('email_domains', 'id')],
            'name' => ['required', 'string', 'max:100'],
            'from_name' => ['required', 'string', 'max:150'],
            // Only the part before the "@": the domain comes from the chosen domain.
            'local_part' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9._+-]+$/i'],
            'reply_to' => ['nullable', 'email:rfc', 'max:190'],
        ];
    }

    /** @throws ValidationException when the address is already used by another profile */
    private function addressOnDomain(string $localPart, EmailDomain $domain): string
    {
        $email = mb_strtolower($localPart.'@'.$domain->domain);
        $route = request()->route('profile');
        $taken = EmailSenderProfile::where('from_email', $email)->when($route, fn ($q) => $q->where('id', '!=', $route->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['local_part' => 'A sender profile with this address already exists.']);
        }

        return $email;
    }

    private function serialize(EmailSenderProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'from_name' => $profile->from_name,
            'from_email' => $profile->from_email,
            'reply_to' => $profile->reply_to,
            'is_default' => $profile->is_default,
            'domain_id' => $profile->domain_id,
            'domain' => $profile->domain?->domain,
            'domain_status' => $profile->domain?->status,
            'usable' => $profile->domain?->isVerified() === true,
            'campaigns_count' => (int) ($profile->campaigns_count ?? 0),
        ];
    }
}
