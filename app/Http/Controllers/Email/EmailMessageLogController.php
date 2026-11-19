<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailTransactionalMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Log of emails other systems sent through the API (no bodies are stored). */
class EmailMessageLogController extends Controller
{
    use EmailApiResponses;

    public function index(Request $request)
    {
        $input = $this->filters($request);
        $page = $this->query($input)->with(['domain:id,domain', 'apiKey:id,name'])->latest('id')->paginate((int) ($input['per_page'] ?? 25));

        return $this->paginated($page, collect($page->items())->map(fn (EmailTransactionalMessage $m) => [
            'id' => $m->public_id,
            'status' => $m->status,
            'from_email' => $m->from_email,
            'to_email' => $m->to_email,
            'subject' => $m->subject,
            'reference' => $m->reference,
            'domain' => $m->domain?->domain,
            'domain_id' => $m->domain_id,
            'api_key' => $m->apiKey?->name,
            'api_key_id' => $m->api_key_id,
            'bounce_type' => $m->bounce_type,
            'error_code' => $m->error_code,
            'error' => $m->error,
            'attempts' => $m->attempts,
            'created_at' => $m->created_at?->toDateTimeString(),
            'sent_at' => $m->sent_at?->toDateTimeString(),
            'delivered_at' => $m->delivered_at?->toDateTimeString(),
        ])->all(), 'Messages retrieved successfully.');
    }

    /** Totals by status, overall and per domain, for the same filters (status filter ignored). */
    public function stats(Request $request)
    {
        $input = $this->filters($request);
        unset($input['status']);
        $rows = $this->query($input)->selectRaw('domain_id, status, COUNT(*) as total')->groupBy('domain_id', 'status')->get();
        $domains = \App\Models\EmailDomain::whereIn('id', $rows->pluck('domain_id')->unique())->pluck('domain', 'id');

        $totals = array_fill_keys(['queued', 'sent', 'delivered', 'bounced', 'complained', 'failed'], 0);
        $byDomain = [];
        foreach ($rows as $row) {
            $totals[$row->status] = ($totals[$row->status] ?? 0) + $row->total;
            $byDomain[$row->domain_id] ??= ['domain_id' => $row->domain_id, 'domain' => $domains[$row->domain_id] ?? 'Unknown', 'total' => 0] + array_fill_keys(array_keys($totals), 0);
            $byDomain[$row->domain_id][$row->status] = $row->total;
            $byDomain[$row->domain_id]['total'] += $row->total;
        }

        return $this->ok(['total' => array_sum($totals), 'by_status' => $totals, 'by_domain' => array_values($byDomain)], 'Message statistics retrieved successfully.');
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'status' => 'nullable|in:queued,sent,delivered,bounced,complained,failed',
            'domain_id' => 'nullable|integer',
            'api_key_id' => 'nullable|integer',
            'search' => 'nullable|string|max:190',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
    }

    private function query(array $input)
    {
        return EmailTransactionalMessage::query()
            ->when($input['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($input['domain_id'] ?? null, fn ($q, $v) => $q->where('domain_id', $v))
            ->when($input['api_key_id'] ?? null, fn ($q, $v) => $q->where('api_key_id', $v))
            ->when($input['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($input['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($input['search'] ?? null, function ($q, $v) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%';
                $q->where(fn ($w) => $w->where('to_email', 'like', $like)->orWhere('subject', 'like', $like)->orWhere('reference', 'like', $like)->orWhere('public_id', $v));
            });
    }
}
