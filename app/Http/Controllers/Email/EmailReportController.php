<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailCampaign;
use App\Models\EmailEvent;
use App\Services\Email\EmailCampaignService;
use App\Services\Email\EmailFolderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Data behind the PowerPoint report (the .pptx itself is built by the Next.js server). */
class EmailReportController extends Controller
{
    use EmailApiResponses;

    private const MAX_CAMPAIGNS = 100;

    public function campaigns(Request $request, EmailCampaignService $campaigns, EmailFolderService $folderService)
    {
        $input = $request->validate([
            'campaign_ids' => ['nullable', 'array', 'max:200'],
            'campaign_ids.*' => ['integer'],
            'folder_id' => ['nullable', 'integer', Rule::exists('email_campaign_folders', 'id')],
        ]);
        if (empty($input['campaign_ids']) && empty($input['folder_id'])) {
            return $this->failure('EMAIL_REPORT_EMPTY', 'Choose campaigns or a folder for the report.', 422);
        }

        $folders = $folderService->all();
        $query = EmailCampaign::query();
        $scope = ['type' => 'campaigns', 'folder' => null];
        $query->where(function ($query) use ($input, $folderService, $folders, &$scope) {
            if (! empty($input['folder_id'])) {
                // A folder report covers the folder and every folder below it.
                $query->orWhereIn('folder_id', $folderService->withDescendants((int) $input['folder_id'], $folders));
                $scope = ['type' => 'folder', 'folder' => ['id' => (int) $input['folder_id'], 'name' => $folders[$input['folder_id']]->name, 'path' => $folderService->path((int) $input['folder_id'], $folders)]];
            }
            if (! empty($input['campaign_ids'])) {
                $query->orWhereIn('id', $input['campaign_ids']);
            }
        });

        $all = $query->orderByRaw('COALESCE(sent_at, started_at, created_at)')->orderBy('id')->get();
        $stats = $campaigns->stats($all->pluck('id'));
        // Only campaigns that actually went out have results to report.
        $sent = $all->filter(fn (EmailCampaign $campaign) => ($stats[$campaign->id]['sent'] ?? 0) > 0)->values();
        $skipped = $all->count() - $sent->count();
        $included = $sent->take(self::MAX_CAMPAIGNS);

        $links = EmailEvent::query()
            ->whereIn('email_campaign_id', $included->pluck('id'))
            ->where('event_type', 'click')
            ->whereNotNull('link_hash')
            ->groupBy('email_campaign_id', 'link_hash')
            ->selectRaw('email_campaign_id, MIN(link_url) as url, COUNT(*) as clicks, COUNT(DISTINCT email_campaign_recipient_id) as unique_clicks')
            ->orderByDesc('clicks')
            ->get()
            ->groupBy('email_campaign_id');

        return $this->ok([
            'scope' => $scope,
            'skipped_unsent' => $skipped,
            'truncated' => $sent->count() > $included->count(),
            'campaigns' => $included->map(fn (EmailCampaign $campaign) => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'subject' => $campaign->subject,
                'preheader' => $campaign->preheader,
                'status' => $campaign->status,
                'folder_path' => $folderService->path($campaign->folder_id, $folders),
                'sent_at' => ($campaign->sent_at ?? $campaign->started_at)?->toIso8601String(),
                'recipient_count' => (int) $campaign->recipient_count,
                'stats' => $stats[$campaign->id] ?? [],
                'top_links' => $links->get($campaign->id, collect())->take(5)->map(fn ($row) => [
                    'url' => $row->url, 'clicks' => (int) $row->clicks, 'unique_clicks' => (int) $row->unique_clicks,
                ])->values(),
            ])->values(),
        ], 'Email report data retrieved successfully.');
    }
}
