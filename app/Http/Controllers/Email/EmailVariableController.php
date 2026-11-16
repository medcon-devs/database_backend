<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Services\Email\EmailVariableService;
use Illuminate\Http\Request;

/** Reads pasted HTML and returns the {{placeholders}} table the user fills in. */
class EmailVariableController extends Controller
{
    use EmailApiResponses;

    public function extract(Request $request, EmailVariableService $variables)
    {
        $input = $request->validate([
            'html' => ['required', 'string', 'max:1000000'],
            'subject' => ['nullable', 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->ok([
            'placeholders' => $variables->extract($input['subject'] ?? null, $input['preheader'] ?? null, $input['html']),
            'contact_fields' => collect(EmailVariableService::CONTACT_FIELDS)
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'system_placeholders' => EmailVariableService::SYSTEM_PLACEHOLDERS,
        ], 'Placeholders extracted successfully.');
    }
}
