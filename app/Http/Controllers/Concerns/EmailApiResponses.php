<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/** Response envelopes matching the existing WhatsApp API (and src/lib/api/email.ts). */
trait EmailApiResponses
{
    protected function ok(mixed $data, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data, 'status_code' => $status, 'message' => $message, 'status' => true], $status);
    }

    protected function paginated(LengthAwarePaginator $paginator, array $items, string $message): JsonResponse
    {
        return response()->json([
            'data' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'status_code' => 200,
            'message' => $message,
            'status' => true,
        ]);
    }

    protected function failure(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(array_merge(['code' => $code, 'message' => $message, 'status_code' => $status, 'status' => false], $extra), $status);
    }

    /** Rules shared by campaign and template sender fields. */
    protected function fromEmailRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            $domain = mb_strtolower((string) substr(strrchr((string) $value, '@') ?: '', 1));
            $allowed = array_map('mb_strtolower', config('email_marketing.allowed_from_domains', []));
            if ($domain === '' || ! in_array($domain, $allowed, true)) {
                $fail('The sender must use a verified domain: '.implode(', ', $allowed).'.');
            }
        };
    }
}
