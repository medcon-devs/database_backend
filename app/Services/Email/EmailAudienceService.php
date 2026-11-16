<?php

namespace App\Services\Email;

use App\Models\CSVData;
use App\Models\EmailSuppression;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves a campaign audience: (selected contacts ∪ contacts in selected tags)
 * minus contacts in excluded tags, then removes addresses that must not be emailed.
 */
class EmailAudienceService
{
    /** Contact columns needed to build a recipient snapshot and resolve placeholders. */
    public const CONTACT_COLUMNS = ['id', 'firstname', 'lastname', 'email', 'phone', 'country', 'speciality', 'status', 'email_marketing_status'];

    /**
     * Audience numbers shown before sending (matches the frontend EmailAudiencePreview).
     */
    public function preview(array $contactIds, array $tagIds, array $excludeTagIds): array
    {
        $result = $this->evaluate($contactIds, $tagIds, $excludeTagIds);
        $result['tag_breakdown'] = $this->tagBreakdown($tagIds);

        return $result;
    }

    /**
     * Walk the audience once. $onEligible receives every contact that may be emailed
     * (one per unique address, lowest contact id first).
     *
     * @param  callable(CSVData, string):void|null  $onEligible  receives the contact and its normalised email
     */
    public function evaluate(array $contactIds, array $tagIds, array $excludeTagIds, ?callable $onEligible = null): array
    {
        $suppressed = EmailSuppression::query()->pluck('reason', 'email')->all();
        $seen = [];
        $counts = [
            'selected' => 0, 'valid_unique' => 0, 'eligible' => 0,
            'invalid' => 0, 'duplicate' => 0, 'archived' => 0, 'unsubscribed' => 0,
            'bounce' => 0, 'complaint' => 0, 'manual' => 0, 'no_consent' => 0,
        ];

        foreach ($this->query($contactIds, $tagIds, $excludeTagIds)->lazyById(1000) as $contact) {
            $counts['selected']++;
            if ($contact->status === 'archived') {
                $counts['archived']++;

                continue;
            }
            $email = $this->normalizeEmail($contact->email);
            if ($email === null) {
                $counts['invalid']++;

                continue;
            }
            if (isset($seen[$email])) {
                $counts['duplicate']++;

                continue;
            }
            $seen[$email] = true;
            $counts['valid_unique']++;

            $reason = $this->exclusionReason($contact->email_marketing_status, $suppressed[$email] ?? null);
            if ($reason !== null) {
                $counts[$reason]++;

                continue;
            }

            $counts['eligible']++;
            if ($onEligible) {
                $onEligible($contact, $email);
            }
        }

        return [
            'selected_contact_count' => $counts['selected'],
            'unique_valid_email_count' => $counts['valid_unique'],
            'eligible_recipient_count' => $counts['eligible'],
            'excluded' => [
                'invalid_or_missing_email_count' => $counts['invalid'],
                'duplicate_email_count' => $counts['duplicate'],
                'archived_contact_count' => $counts['archived'],
                'unsubscribed_count' => $counts['unsubscribed'],
                'suppressed_bounce_count' => $counts['bounce'],
                'suppressed_complaint_count' => $counts['complaint'],
                'suppressed_manual_count' => $counts['manual'],
                'no_consent_count' => $counts['no_consent'],
            ],
        ];
    }

    /** Lower-cased valid address, or null when missing/invalid. */
    public function normalizeEmail(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $email;
    }

    /**
     * Which exclusion bucket an address falls into, or null when it may be emailed.
     * The suppression list wins over the contact status because it is address-based.
     */
    private function exclusionReason(?string $marketingStatus, ?string $suppressionReason): ?string
    {
        if ($suppressionReason !== null) {
            return match ($suppressionReason) {
                EmailSuppression::REASON_BOUNCE => 'bounce',
                EmailSuppression::REASON_COMPLAINT => 'complaint',
                EmailSuppression::REASON_UNSUBSCRIBED => 'unsubscribed',
                default => 'manual',
            };
        }

        return match ($marketingStatus) {
            'subscribed', null => null,
            'unsubscribed' => 'unsubscribed',
            'bounced' => 'bounce',
            'complained' => 'complaint',
            default => 'no_consent',
        };
    }

    private function query(array $contactIds, array $tagIds, array $excludeTagIds): Builder
    {
        $contactIds = array_values(array_unique(array_map('intval', $contactIds)));
        $tagIds = array_values(array_unique(array_map('intval', $tagIds)));
        $excludeTagIds = array_values(array_unique(array_map('intval', $excludeTagIds)));

        $query = CSVData::query()->select(self::CONTACT_COLUMNS);
        if ($contactIds === [] && $tagIds === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $query) use ($contactIds, $tagIds) {
            if ($contactIds !== []) {
                $query->whereIn('id', $contactIds);
            }
            if ($tagIds !== []) {
                $method = $contactIds !== [] ? 'orWhereHas' : 'whereHas';
                $query->{$method}('tags', fn (Builder $tags) => $tags->whereIn('tags.id', $tagIds));
            }
        });

        if ($excludeTagIds !== []) {
            $query->whereDoesntHave('tags', fn (Builder $tags) => $tags->whereIn('tags.id', $excludeTagIds));
        }

        return $query;
    }

    /** Per-tag counts. Totals must not be summed: a contact can belong to several tags. */
    private function tagBreakdown(array $tagIds): array
    {
        return collect(array_values(array_unique(array_map('intval', $tagIds))))->map(function (int $tagId) {
            $emails = CSVData::query()
                ->whereHas('tags', fn (Builder $tags) => $tags->where('tags.id', $tagId))
                ->pluck('email');

            return [
                'tag_id' => $tagId,
                'contact_count' => $emails->count(),
                'unique_valid_email_count' => $emails->map(fn ($email) => $this->normalizeEmail($email))
                    ->filter()->unique()->count(),
            ];
        })->all();
    }
}
