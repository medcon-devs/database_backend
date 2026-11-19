<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailDomain;
use App\Services\Email\EmailDomainHealthService;
use App\Services\Email\EmailDomainService;
use Illuminate\Http\Request;

class EmailDomainController extends Controller
{
    use EmailApiResponses;

    public function __construct(private EmailDomainService $domains) {}

    public function index()
    {
        $items = EmailDomain::withCount('profiles')->orderBy('domain')->get()->map(fn (EmailDomain $d) => $this->serialize($d))->all();

        return $this->ok($items, 'Sending domains retrieved successfully.');
    }

    public function store(Request $request)
    {
        $input = $request->validate([
            'domain' => ['required', 'string', 'max:190', 'regex:/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/i'],
        ], ['domain.regex' => 'Enter only the domain name, for example medcon.ae (no https:// and no @).']);

        $domain = $this->domains->add($input['domain'], $request->user()->id);

        return $this->ok($this->serialize($domain->loadCount('profiles')), 'Domain added. Add the DNS records below, then check again.', 201);
    }

    /** Re-checks the verification status in Amazon SES. */
    public function refresh(EmailDomain $domain)
    {
        return $this->ok($this->serialize($this->domains->refresh($domain)->loadCount('profiles')), 'Domain status updated.');
    }

    public function update(Request $request, EmailDomain $domain)
    {
        $input = $request->validate([
            'daily_limit' => 'nullable|integer|min:1|max:10000000',
            'configuration_set' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);
        $domain->update(['daily_limit' => $input['daily_limit'] ?? null, 'configuration_set' => ($input['configuration_set'] ?? null) ?: null]);
        \Illuminate\Support\Facades\Cache::forget('email-domain-config-set:'.$domain->domain);

        return $this->ok($this->serialize($domain->loadCount('profiles')), 'Domain settings saved.');
    }

    public function pause(Request $request, EmailDomain $domain, EmailDomainHealthService $health)
    {
        $input = $request->validate(['reason' => 'nullable|string|max:200']);
        $health->pause($domain, ($input['reason'] ?? '') ?: 'Paused by '.$request->user()->name.'.');

        return $this->ok($this->serialize($domain->loadCount('profiles')), 'Domain paused. Nothing will be sent from it until you resume it.');
    }

    public function resume(EmailDomain $domain, EmailDomainHealthService $health)
    {
        $health->resume($domain);

        return $this->ok($this->serialize($domain->loadCount('profiles')), 'Domain resumed.');
    }

    public function destroy(EmailDomain $domain)
    {
        $this->domains->remove($domain);

        return $this->ok(null, 'Domain removed successfully.');
    }

    private function serialize(EmailDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'status' => $domain->status,
            'dkim_status' => $domain->dkim_status,
            'profiles_count' => (int) ($domain->profiles_count ?? 0),
            'dns_records' => $domain->isVerified() ? [] : $this->domains->dnsRecords($domain),
            'daily_limit' => $domain->daily_limit,
            'configuration_set' => $domain->configuration_set,
            'paused' => $domain->isPaused(),
            'paused_at' => $domain->paused_at?->toIso8601String(),
            'pause_reason' => $domain->pause_reason,
            'paused_automatically' => (bool) $domain->paused_automatically,
            'health' => $domain->isVerified() ? app(EmailDomainHealthService::class)->stats($domain) : null,
            'last_checked_at' => $domain->last_checked_at?->toIso8601String(),
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'created_at' => $domain->created_at?->toIso8601String(),
        ];
    }
}
