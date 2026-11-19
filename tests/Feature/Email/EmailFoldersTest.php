<?php

namespace Tests\Feature\Email;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Nested folders, moving/copying campaigns and the data behind the PowerPoint report. */
class EmailFoldersTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['email_marketing.from_email' => 'no-reply@medcon-me.com', 'email_marketing.reply_to' => 'info@medcon-me.com']);
        $this->admin = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->admin);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/email/'.$uri, $data);
    }

    private function folder(string $name, ?int $parentId = null): int
    {
        return $this->api('POST', 'folders', ['name' => $name, 'parent_id' => $parentId])->assertCreated()->json('data.id');
    }

    private function campaign(array $overrides = []): EmailCampaign
    {
        return EmailCampaign::create(array_merge([
            'name' => 'Webinar '.Str::random(5), 'subject' => 'We are live', 'from_name' => 'Medcon',
            'from_email' => 'no-reply@medcon-me.com', 'html' => '<p>Hi</p>', 'status' => 'sent',
            'created_by' => $this->admin->id, 'recipient_count' => 10, 'sent_at' => now(),
        ], $overrides));
    }

    private function recipient(EmailCampaign $campaign, string $status, array $times = []): EmailCampaignRecipient
    {
        return EmailCampaignRecipient::create(array_merge([
            'email_campaign_id' => $campaign->id, 'email' => Str::random(8).'@example.test',
            'status' => $status, 'unsubscribe_token' => Str::random(48), 'sent_at' => now(),
        ], $times));
    }

    public function test_folders_nest_with_paths_and_counts(): void
    {
        $client = $this->folder('Saja '.($suffix = Str::random(5)));
        $event = $this->folder('Revert 6', $client);
        $this->campaign(['folder_id' => $client]);
        $this->campaign(['folder_id' => $event]);
        $this->campaign(['folder_id' => $event]);

        $folders = collect($this->api('GET', 'folders')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame("Saja {$suffix} / Revert 6", $folders[$event]['path']);
        $this->assertSame($client, $folders[$event]['parent_id']);
        $this->assertSame(1, $folders[$client]['campaigns_count']);
        $this->assertSame(3, $folders[$client]['total_campaigns_count']); // itself + sub-folder
        $meta = $this->api('GET', 'folders')->json('meta');
        $this->assertSame(EmailCampaign::count(), $meta['total_campaigns']);
        $this->assertSame(EmailCampaign::whereNull('folder_id')->count(), $meta['unfiled_campaigns']);
        $this->assertSame(2, $folders[$event]['total_campaigns_count']);
    }

    public function test_names_are_unique_among_siblings_only_and_depth_is_limited(): void
    {
        $a = $this->folder('Client '.Str::random(5));
        $b = $this->folder('Other '.Str::random(5));
        $this->folder('Event', $a);
        $this->api('POST', 'folders', ['name' => ' event ', 'parent_id' => $a])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->folder('Event', $b); // same name under another parent is fine
        $this->api('POST', 'folders', ['name' => 'A/B'])->assertStatus(422);

        $parent = null;
        foreach (range(1, 5) as $level) {
            $parent = $this->folder("Level {$level} ".Str::random(4), $parent);
        }
        $this->api('POST', 'folders', ['name' => 'Too deep', 'parent_id' => $parent])->assertStatus(422)->assertJsonValidationErrors('parent_id');
    }

    public function test_rename_move_and_cycle_prevention(): void
    {
        $a = $this->folder('A '.Str::random(5));
        $b = $this->folder('B', $a);
        $c = $this->folder('C', $b);

        $this->api('PATCH', "folders/{$c}", ['name' => 'C renamed'])->assertOk()->assertJsonPath('data.name', 'C renamed');
        $this->api('PATCH', "folders/{$a}", ['parent_id' => $c])->assertStatus(422)->assertJsonValidationErrors('parent_id'); // into its own descendant
        $this->api('PATCH', "folders/{$a}", ['parent_id' => $a])->assertStatus(422);
        $this->api('PATCH', "folders/{$c}", ['parent_id' => null])->assertOk()->assertJsonPath('data.parent_id', null)->assertJsonPath('data.path', 'C renamed');
    }

    public function test_deleting_a_folder_moves_its_contents_up(): void
    {
        $client = $this->folder('Client '.Str::random(5));
        $event = $this->folder('Event', $client);
        $sub = $this->folder('Sub', $event);
        $inEvent = $this->campaign(['folder_id' => $event]);
        $inSub = $this->campaign(['folder_id' => $sub]);

        $this->api('DELETE', "folders/{$event}", [])->assertOk()->assertJsonPath('data.moved_campaigns', 1)->assertJsonPath('data.moved_folders', 1);

        $this->assertSame($client, $inEvent->fresh()->folder_id);
        $this->assertSame($sub, $inSub->fresh()->folder_id);
        $folders = collect($this->api('GET', 'folders')->json('data'))->keyBy('id');
        $this->assertArrayNotHasKey($event, $folders->all());
        $this->assertSame($client, $folders[$sub]['parent_id']);
        $this->assertNotNull(EmailCampaign::find($inEvent->id)); // nothing but the folder is deleted
    }

    public function test_listing_can_filter_by_folder_unfiled_and_subfolders(): void
    {
        $client = $this->folder('Client '.Str::random(5));
        $event = $this->folder('Event', $client);
        $direct = $this->campaign(['folder_id' => $client]);
        $nested = $this->campaign(['folder_id' => $event]);
        $loose = $this->campaign();

        $ids = fn (string $query) => collect($this->api('GET', 'campaigns?per_page=100&'.$query)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$direct->id], $ids("folder_id={$client}"));
        $this->assertEqualsCanonicalizing([$direct->id, $nested->id], $ids("folder_id={$client}&include_subfolders=1"));
        $this->assertContains($loose->id, $ids('folder_id=none'));
        $this->assertNotContains($direct->id, $ids('folder_id=none'));
        $this->assertSame($client, $this->api('GET', 'campaigns?per_page=100&folder_id='.$client)->json('data.0.folder_id'));
        $this->assertStringEndsWith('Event', collect($this->api('GET', 'campaigns?per_page=100&folder_id='.$event)->json('data'))->first()['folder_path']);
        $this->api('GET', 'campaigns?folder_id=abc')->assertStatus(422);
    }

    public function test_campaigns_can_be_created_inside_a_folder_and_moved_in_bulk(): void
    {
        $folder = $this->folder('Saja '.Str::random(5));
        $other = $this->folder('Other '.Str::random(5));

        $created = $this->api('POST', 'campaigns', ['name' => 'In folder', 'folder_id' => $folder])->assertCreated()->assertJsonPath('data.folder_id', $folder);
        $sent = $this->campaign(['status' => 'sent']);
        $draft = $this->campaign(['status' => 'draft']);

        // Any status can be moved (sent campaigns are not editable otherwise).
        $this->api('POST', 'campaigns/move', ['campaign_ids' => [$sent->id, $draft->id], 'folder_id' => $other])->assertOk()->assertJsonPath('data.moved', 2);
        $this->assertSame($other, $sent->fresh()->folder_id);
        $this->assertSame($other, $draft->fresh()->folder_id);

        $this->api('POST', 'campaigns/move', ['campaign_ids' => [$sent->id], 'folder_id' => null])->assertOk();
        $this->assertNull($sent->fresh()->folder_id);
        $this->api('POST', 'campaigns/move', ['campaign_ids' => [$sent->id]])->assertStatus(422); // folder_id must be present
        $this->api('PATCH', 'campaigns/'.$created->json('data.id'), ['folder_id' => $other])->assertOk()->assertJsonPath('data.folder_id', $folder); // not changed by PATCH
    }

    public function test_copy_goes_next_to_the_original_or_into_the_chosen_folder(): void
    {
        $client = $this->folder('Client '.Str::random(5));
        $target = $this->folder('Target '.Str::random(5));
        $source = $this->campaign(['folder_id' => $client]);

        $this->api('POST', "campaigns/{$source->id}/clone")->assertCreated()->assertJsonPath('data.folder_id', $client);
        $this->api('POST', "campaigns/{$source->id}/clone", ['folder_id' => $target])->assertCreated()->assertJsonPath('data.folder_id', $target)->assertJsonPath('data.status', 'draft');
        $this->api('POST', "campaigns/{$source->id}/clone", ['folder_id' => null])->assertCreated()->assertJsonPath('data.folder_id', null);
    }

    public function test_report_data_covers_a_folder_with_its_subfolders_and_chosen_campaigns(): void
    {
        $client = $this->folder('Saja '.Str::random(5));
        $event = $this->folder('Revert 6', $client);
        $first = $this->campaign(['name' => 'Revert 6 / A', 'folder_id' => $event, 'sent_at' => now()->subDay(), 'recipient_count' => 4]);
        $second = $this->campaign(['name' => 'Revert 6 / B', 'folder_id' => $client, 'sent_at' => now(), 'recipient_count' => 2]);
        $draft = $this->campaign(['name' => 'Draft', 'folder_id' => $client, 'status' => 'draft', 'sent_at' => null]);
        $outside = $this->campaign(['name' => 'Elsewhere']);

        $opened = $this->recipient($first, 'clicked', ['delivered_at' => now(), 'opened_at' => now(), 'open_count' => 3, 'clicked_at' => now(), 'click_count' => 2]);
        $this->recipient($first, 'delivered', ['delivered_at' => now()]);
        $this->recipient($first, 'bounced', ['bounced_at' => now()]);
        $this->recipient($second, 'delivered', ['delivered_at' => now()]);
        foreach (['https://example.test/a', 'https://example.test/a', 'https://example.test/b'] as $link) {
            EmailEvent::create(['sns_message_id' => Str::uuid(), 'event_type' => 'click', 'email_campaign_id' => $first->id, 'email_campaign_recipient_id' => $opened->id, 'link_url' => $link, 'link_hash' => hash('sha256', $link), 'payload' => [], 'occurred_at' => now()]);
        }

        $report = $this->api('GET', 'reports/campaigns?folder_id='.$client)->assertOk();
        $data = $report->json('data');
        $this->assertSame('folder', $data['scope']['type']);
        $this->assertStringStartsWith('Saja', $data['scope']['folder']['path']);
        $this->assertSame([$first->id, $second->id], collect($data['campaigns'])->pluck('id')->all()); // sent only, oldest first, no drafts / outside
        $this->assertSame(1, $data['skipped_unsent']);
        $this->assertStringEndsWith('Revert 6', $data['campaigns'][0]['folder_path']);

        $stats = $data['campaigns'][0]['stats'];
        $this->assertSame(3, $stats['sent']);
        $this->assertSame(2, $stats['delivered']);
        $this->assertSame(1, $stats['unique_opened']);
        $this->assertSame(3, $stats['opened']);
        $this->assertSame(1, $stats['unique_clicked']);
        $this->assertSame(1, $stats['bounced']);
        $this->assertSame([['url' => 'https://example.test/a', 'clicks' => 2, 'unique_clicks' => 1], ['url' => 'https://example.test/b', 'clicks' => 1, 'unique_clicks' => 1]], $data['campaigns'][0]['top_links']);

        // Chosen campaigns, from different places.
        $chosen = $this->api('GET', "reports/campaigns?campaign_ids[]={$first->id}&campaign_ids[]={$outside->id}")->assertOk()->json('data');
        $this->assertSame('campaigns', $chosen['scope']['type']);
        $this->assertSame([$first->id], collect($chosen['campaigns'])->pluck('id')->all()); // "Elsewhere" has no sent emails

        $this->api('GET', 'reports/campaigns')->assertStatus(422)->assertJsonPath('code', 'EMAIL_REPORT_EMPTY');
    }

    public function test_viewers_cannot_manage_folders_or_export_reports(): void
    {
        $viewer = User::factory()->create(['access_type' => 'R']);

        $this->withToken(JWTAuth::fromUser($viewer))->getJson('/api/email/folders')->assertForbidden();
    }
}
