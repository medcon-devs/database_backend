<?php

namespace App\Http\Controllers\Email;

use App\Exports\EmailSuppressionsExport;
use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\CSVData;
use App\Models\EmailSuppression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class EmailSuppressionController extends Controller
{
    use EmailApiResponses;

    private const REASONS = [EmailSuppression::REASON_UNSUBSCRIBED, EmailSuppression::REASON_BOUNCE, EmailSuppression::REASON_COMPLAINT, EmailSuppression::REASON_MANUAL];

    public function index(Request $request)
    {
        $input = $request->validate($this->filterRules() + ['per_page' => ['nullable', 'integer', 'between:1,100']]);
        $page = $this->query($input)->latest('id')->paginate((int) ($input['per_page'] ?? 50));

        return $this->paginated($page, collect($page->items())->map(fn ($row) => $this->serialize($row))->all(), 'Email suppressions retrieved successfully.');
    }

    public function store(Request $request)
    {
        $input = $request->validate([
            'email' => ['required', 'email:filter', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $email = mb_strtolower(trim($input['email']));
        if (EmailSuppression::where('email', $email)->exists()) {
            return $this->failure('EMAIL_ALREADY_SUPPRESSED', 'This address is already on the suppression list.', 409);
        }
        $suppression = EmailSuppression::create([
            'email' => $email,
            'reason' => EmailSuppression::REASON_MANUAL,
            'note' => $input['note'] ?? null,
            'csv_data_id' => CSVData::whereRaw('LOWER(email) = ?', [$email])->value('id'),
            'created_by' => $request->user()->id,
        ]);

        return $this->ok($this->serialize($suppression), 'Address added to the suppression list.', 201);
    }

    /**
     * Bounces and complaints cannot be lifted from here: sending to them again harms the
     * domain reputation (Amazon also keeps its own suppression list for them).
     */
    public function destroy(EmailSuppression $suppression)
    {
        if (in_array($suppression->reason, [EmailSuppression::REASON_BOUNCE, EmailSuppression::REASON_COMPLAINT], true)) {
            return $this->failure('EMAIL_SUPPRESSION_LOCKED', 'Bounced and complained addresses cannot be removed from the suppression list.', 409);
        }

        DB::transaction(function () use ($suppression) {
            if ($suppression->reason === EmailSuppression::REASON_UNSUBSCRIBED) {
                CSVData::whereRaw('LOWER(email) = ?', [$suppression->email])
                    ->where('email_marketing_status', 'unsubscribed')
                    ->update(['email_marketing_status' => 'subscribed', 'email_marketing_status_updated_at' => now()]);
            }
            $suppression->delete();
        });

        return $this->ok(null, 'Address removed from the suppression list.');
    }

    public function export(Request $request)
    {
        $input = $request->validate($this->filterRules());

        return Excel::download(new EmailSuppressionsExport($this->query($input)->orderBy('id')), 'email-suppressions-'.now()->format('Y-m-d').'.xlsx');
    }

    private function query(array $input)
    {
        return EmailSuppression::query()
            ->when($input['reason'] ?? null, fn ($query, $reason) => $query->where('reason', $reason))
            ->when($input['search'] ?? null, fn ($query, $search) => $query->where('email', 'like', '%'.mb_strtolower($search).'%'));
    }

    private function filterRules(): array
    {
        return [
            'reason' => ['nullable', Rule::in(self::REASONS)],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function serialize(EmailSuppression $suppression): array
    {
        return [
            'id' => $suppression->id,
            'email' => $suppression->email,
            'reason' => $suppression->reason,
            'note' => $suppression->note,
            'campaign_id' => $suppression->email_campaign_id,
            'created_at' => $suppression->created_at?->toIso8601String(),
        ];
    }
}
