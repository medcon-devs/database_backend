<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailDomain;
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
            'last_checked_at' => $domain->last_checked_at?->toIso8601String(),
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'created_at' => $domain->created_at?->toIso8601String(),
        ];
    }
}
