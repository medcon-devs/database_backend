<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

/** Reads an .xlsx/.xls/.csv of suppliers. Rows that are invalid or already exist are skipped and reported. */
class SupplierImportService
{
    public const MAX_ROWS = 5000;

    private const ALIASES = [
        'service' => ['service', 'services'],
        'company' => ['company', 'companyname', 'supplier'],
        'contact_person' => ['contactperson', 'contact', 'person', 'contactname'],
        'contact_number' => ['contactno', 'contactnumber', 'phone', 'phonenumber', 'mobile', 'tel', 'telephone'],
        'email' => ['email', 'emailaddress', 'mail'],
        'country' => ['country'],
    ];

    /**
     * @return array{total_rows: int, created: int, skipped: int, errors: list<array{row: int, message: string}>}
     *
     * @throws \InvalidArgumentException when the file cannot be used at all
     */
    public function import(UploadedFile $file, User $user): array
    {
        // Read every cell as text: a CSV phone like "+971500000001" must not turn into a number.
        $reader = new class extends StringValueBinder implements WithCustomValueBinder {};
        $sheets = Excel::toArray($reader, $file);
        $rows = $sheets[0] ?? [];
        if (count($rows) < 2) {
            throw new \InvalidArgumentException('The file has no supplier rows.');
        }

        $columns = $this->columns(array_shift($rows));
        $missing = array_values(array_diff(['service', 'company', 'country'], array_keys($columns)));
        if ($missing) {
            throw new \InvalidArgumentException('Missing column(s): '.implode(', ', array_map(fn ($name) => ucfirst($name), $missing)).'. Download the template to see the expected columns.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.');
        }

        $tenant = $user->microsoft_tenant_id;
        $emails = Supplier::query()->whereNotNull('email')->pluck('email')->mapWithKeys(fn ($email) => [mb_strtolower($email) => true])->all();
        $keys = Supplier::forTenant($tenant)->get(['company', 'service', 'country'])->mapWithKeys(fn ($s) => [$this->key($s->company, $s->service, $s->country) => true])->all();

        $toInsert = [];
        $errors = [];
        $skipped = 0;
        $total = 0;
        foreach ($rows as $index => $row) {
            $line = $index + 2; // header is line 1
            $values = [];
            foreach (array_keys(self::ALIASES) as $field) {
                $values[$field] = isset($columns[$field]) ? $this->cell($row[$columns[$field]] ?? null) : null;
            }
            if (collect($values)->every(fn ($value) => $value === null)) {
                continue; // blank line
            }
            $total++;

            $validator = Validator::make($values, [
                'service' => 'required|string|max:255', 'company' => 'required|string|max:255', 'country' => 'required|string|max:255',
                'contact_person' => 'nullable|string|max:255', 'contact_number' => 'nullable|string|max:50', 'email' => 'nullable|email:rfc|max:255',
            ]);
            if ($validator->fails()) {
                $skipped++;
                $errors[] = ['row' => $line, 'message' => $validator->errors()->first()];

                continue;
            }

            $email = $values['email'] ? mb_strtolower($values['email']) : null;
            $values['email'] = $email;
            $key = $this->key($values['company'], $values['service'], $values['country']);
            if ($email && isset($emails[$email])) {
                $skipped++;
                $errors[] = ['row' => $line, 'message' => "A supplier with the email {$email} already exists."];

                continue;
            }
            if (isset($keys[$key])) {
                $skipped++;
                $errors[] = ['row' => $line, 'message' => "{$values['company']} ({$values['service']}, {$values['country']}) already exists."];

                continue;
            }
            if ($email) {
                $emails[$email] = true;
            }
            $keys[$key] = true;
            $toInsert[] = $values + [
                'status' => Supplier::STATUS_ACTIVE, 'microsoft_tenant_id' => $tenant,
                'created_by' => $user->id, 'updated_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ];
        }

        DB::transaction(function () use ($toInsert) {
            foreach (array_chunk($toInsert, 500) as $chunk) {
                Supplier::insert($chunk);
            }
        });

        return ['total_rows' => $total, 'created' => count($toInsert), 'skipped' => $skipped, 'errors' => array_slice($errors, 0, 100)];
    }

    /** @return array<string, int> field => column index */
    private function columns(array $header): array
    {
        $found = [];
        foreach ($header as $position => $title) {
            $normalized = preg_replace('/[^a-z0-9]/', '', mb_strtolower(preg_replace('/^\xEF\xBB\xBF/', '', (string) $title)));
            foreach (self::ALIASES as $field => $aliases) {
                if (! isset($found[$field]) && in_array($normalized, $aliases, true)) {
                    $found[$field] = $position;
                }
            }
        }

        return $found;
    }

    private function cell(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_float($value) || is_int($value)) { // spreadsheet numbers (phone numbers) without "1.0E+9"
            $value = number_format((float) $value, 0, '', '');
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function key(string $company, string $service, string $country): string
    {
        return mb_strtolower(trim($company)).'|'.mb_strtolower(trim($service)).'|'.mb_strtolower(trim($country));
    }
}
