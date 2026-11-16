<?php

namespace Tests\Feature\Email;

use App\Models\CSVData;
use App\Models\EmailSuppression;
use App\Models\Tag;
use App\Models\User;
use App\Services\Email\EmailAudienceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Runs inside a transaction on the local database and is rolled back afterwards. */
class EmailAudienceServiceTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['access_type' => 'FULL']);
    }

    private function contact(?string $email, array $attributes = []): CSVData
    {
        return CSVData::withoutSyncingToSearch(fn () => CSVData::create(array_merge([
            'firstname' => 'Test', 'lastname' => 'Contact',
            'email' => $email ?? 'missing-'.Str::uuid(),
            'country' => 'UAE', 'speciality' => 'Cardiology', 'user_id' => $this->user->id,
        ], $attributes)));
    }

    private function tag(array $contacts): Tag
    {
        $name = 'Email audience '.Str::random(10);
        $tag = Tag::create(['name' => $name, 'slug' => Str::slug($name), 'color' => '#1AABE3', 'created_by' => $this->user->id]);
        $tag->contacts()->attach(collect($contacts)->pluck('id')->all());

        return $tag;
    }

    public function test_it_builds_the_union_minus_excluded_tags_and_counts_every_exclusion(): void
    {
        $suffix = Str::lower(Str::random(8));
        $eligibleA = $this->contact("a-{$suffix}@example.test");
        $eligibleB = $this->contact("b-{$suffix}@example.test");
        $invalid = $this->contact("not-an-email-{$suffix}");
        $unsubscribed = $this->contact("u-{$suffix}@example.test", ['email_marketing_status' => 'unsubscribed']);
        $bounced = $this->contact("x-{$suffix}@example.test");
        $archived = $this->contact("arch-{$suffix}@example.test", ['status' => 'archived']);
        $excluded = $this->contact("ex-{$suffix}@example.test");
        $onlyById = $this->contact("id-{$suffix}@example.test");
        EmailSuppression::create(['email' => "X-{$suffix}@EXAMPLE.test", 'reason' => EmailSuppression::REASON_BOUNCE]);

        $included = $this->tag([$eligibleA, $eligibleB, $invalid, $unsubscribed, $bounced, $archived, $excluded]);
        $excludedTag = $this->tag([$excluded]);

        $collected = [];
        $result = app(EmailAudienceService::class)->evaluate(
            [$onlyById->id, $eligibleA->id],
            [$included->id],
            [$excludedTag->id],
            function (CSVData $contact, string $email) use (&$collected) {
                $collected[] = $email;
            }
        );

        // 7 in the tag + 1 extra by id (the other id is already in the tag) - 1 in the excluded tag.
        $this->assertSame(7, $result['selected_contact_count']);
        $this->assertSame(3, $result['eligible_recipient_count']);
        $this->assertEqualsCanonicalizing(
            ["a-{$suffix}@example.test", "b-{$suffix}@example.test", "id-{$suffix}@example.test"],
            $collected
        );
        $this->assertSame(1, $result['excluded']['invalid_or_missing_email_count']);
        $this->assertSame(1, $result['excluded']['unsubscribed_count']);
        $this->assertSame(1, $result['excluded']['suppressed_bounce_count']);
        $this->assertSame(1, $result['excluded']['archived_contact_count']);
        $this->assertSame(0, $result['excluded']['duplicate_email_count']);
    }

    public function test_empty_selection_returns_nothing_and_preview_has_a_tag_breakdown(): void
    {
        $service = app(EmailAudienceService::class);
        $this->assertSame(0, $service->evaluate([], [], [])['selected_contact_count']);

        $suffix = Str::lower(Str::random(8));
        $tag = $this->tag([$this->contact("p-{$suffix}@example.test"), $this->contact("q-{$suffix}@example.test")]);
        $preview = $service->preview([], [$tag->id], []);

        $this->assertSame(2, $preview['eligible_recipient_count']);
        $this->assertSame([['tag_id' => $tag->id, 'contact_count' => 2, 'unique_valid_email_count' => 2]], $preview['tag_breakdown']);
    }
}
