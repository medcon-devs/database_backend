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

    public const LABELS = [
        'service' => 'Service', 'company' => 'Company', 'contact_person' => 'Contact person',
        'contact_number' => 'Contact no.', 'email' => 'Email address', 'country' => 'Country',
    ];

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
    public function import(UploadedFile $file, User $user, ?array $mapping = null): array
    {
        [$header, $rows] = $this->read($file);
        if (count($rows) < 1) {
            throw new \InvalidArgumentException('The file has no supplier rows.');
        }

        // The user's choice wins; without one, columns are matched by their title.
        $columns = $mapping === null ? $this->columns($header) : $this->checkedMapping($mapping, count($header));
        $missing = array_values(array_diff(['service', 'company', 'country'], array_keys($columns)));
        if ($missing) {
            throw new \InvalidArgumentException('Choose a column for: '.implode(', ', array_map(fn ($name) => self::LABELS[$name], $missing)).'.');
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

    /**
     * What the mapping screen shows: every column of the file with a few sample values,
     * and the field each one most likely belongs to.
     *
     * @return array{columns: list<array{index: int, name: string, samples: list<string>, suggested: ?string}>, total_rows: int}
     */
    public function preview(UploadedFile $file): array
    {
        [$header, $rows] = $this->read($file);
        $suggested = array_flip($this->columns($header));
        $columns = [];
        foreach ($header as $index => $title) {
            $samples = [];
            foreach ($rows as $row) {
                $value = $this->cell($row[$index] ?? null);
                if ($value !== null) {
                    $samples[] = mb_substr($value, 0, 60);
                    if (count($samples) === 3) {
                        break;
                    }
                }
            }
            $columns[] = [
                'index' => $index,
                'name' => mb_substr($this->cell($title) ?? 'Column '.($index + 1), 0, 100),
                'samples' => $samples,
                'suggested' => $suggested[$index] ?? null,
            ];
        }

        return ['columns' => $columns, 'total_rows' => count(array_filter($rows, fn ($row) => collect($row)->contains(fn ($cell) => $this->cell($cell) !== null)))];
    }

    /** @return array{0: list<mixed>, 1: list<list<mixed>>} header row and data rows (first sheet) */
    private function read(UploadedFile $file): array
    {
        // Read every cell as text: a CSV phone like "+971500000001" must not turn into a number.
        $reader = new class extends StringValueBinder implements WithCustomValueBinder {};
        $sheets = Excel::toArray($reader, $file);
        $rows = $sheets[0] ?? [];
        if (count($rows) < 2) {
            throw new \InvalidArgumentException('The file has no supplier rows.');
        }
        $header = array_shift($rows);
        // Drop trailing columns that are empty in every row, so the screen only lists real columns.
        $width = count($header);
        while ($width > 0 && $this->cell($header[$width - 1] ?? null) === null && ! collect($rows)->contains(fn ($row) => $this->cell($row[$width - 1] ?? null) !== null)) {
            $width--;
        }

        return [array_slice($header, 0, min($width, 60)), $rows];
    }

    /**
     * @param  array<string, mixed>  $mapping  field => column index (null = not imported)
     * @return array<string, int>
     */
    private function checkedMapping(array $mapping, int $columnCount): array
    {
        $checked = [];
        $used = [];
        foreach ($mapping as $field => $index) {
            if ($index === null || $index === '') {
                continue;
            }
            if (! array_key_exists($field, self::LABELS) || ! is_int($index) || $index < 0 || $index >= $columnCount) {
                throw new \InvalidArgumentException('The column choice is not valid. Upload the file again.');
            }
            if (isset($used[$index])) {
                throw new \InvalidArgumentException('One column cannot be used for two fields.');
            }
            $used[$index] = true;
            $checked[$field] = $index;
        }

        return $checked;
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
