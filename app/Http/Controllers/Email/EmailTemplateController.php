<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use App\Services\Email\EmailVariableService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmailTemplateController extends Controller
{
    use EmailApiResponses;

    public function __construct(private EmailVariableService $variables) {}

    public function index(Request $request)
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $page = EmailTemplate::query()
            ->when($input['search'] ?? null, fn ($query, $search) => $query->where('name', 'like', '%'.$search.'%'))
            ->latest('updated_at')
            ->paginate((int) ($input['per_page'] ?? 25));

        return $this->paginated($page, collect($page->items())->map(fn ($template) => $this->serialize($template))->all(), 'Email templates retrieved successfully.');
    }

    public function store(Request $request)
    {
        $input = $request->validate($this->rules(false));
        $template = new EmailTemplate($input);
        $template->variables = $this->variables->normalizeMapping($this->placeholders($template), $input['variables'] ?? []);
        $template->created_by = $request->user()->id;
        $template->save();

        return $this->ok($this->serialize($template), 'Email template created successfully.', 201);
    }

    public function show(EmailTemplate $template)
    {
        return $this->ok($this->serialize($template), 'Email template retrieved successfully.');
    }

    public function update(Request $request, EmailTemplate $template)
    {
        $input = $request->validate($this->rules(true));
        $template->fill(collect($input)->except('variables')->all());
        $template->variables = $this->variables->normalizeMapping(
            $this->placeholders($template),
            array_key_exists('variables', $input) ? ($input['variables'] ?? []) : ($template->variables ?? [])
        );
        $template->updated_by = $request->user()->id;
        $template->save();

        return $this->ok($this->serialize($template), 'Email template updated successfully.');
    }

    public function destroy(EmailTemplate $template)
    {
        // Campaigns keep their own copy of the HTML; template_id is set to null.
        $template->delete();

        return $this->ok(null, 'Email template deleted successfully.');
    }

    private function placeholders(EmailTemplate $template): array
    {
        return $this->variables->extract($template->subject, $template->preheader, $template->html);
    }

    private function serialize(EmailTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'subject' => $template->subject,
            'preheader' => $template->preheader,
            'html' => $template->html,
            'variables' => (object) ($template->variables ?? []),
            'placeholders' => $this->placeholders($template),
            'created_at' => $template->created_at?->toIso8601String(),
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }

    private function rules(bool $updating): array
    {
        $required = $updating ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'subject' => [$required, 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'html' => [$required, 'string', 'max:1000000'],
            'variables' => ['nullable', 'array', 'max:100'],
            'variables.*' => ['array'],
            'variables.*.source' => ['required', Rule::in(['field', 'text'])],
            'variables.*.field' => ['nullable', 'string', 'max:50'],
            'variables.*.fallback' => ['nullable', 'string', 'max:500'],
            'variables.*.value' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
