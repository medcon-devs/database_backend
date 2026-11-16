<?php

namespace App\Services\Email;

/**
 * Handles the {{placeholders}} written inside pasted HTML, the subject and the preheader.
 *
 * Each placeholder is mapped by the user to either a contact field or a fixed text:
 *   ['name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
 *    'link' => ['source' => 'text',  'value' => 'https://...']]
 * An empty fallback is allowed on purpose ("Dear Doctor. {{name}}").
 */
class EmailVariableService
{
    /** Contact fields a placeholder may be mapped to (csv_data column => label). */
    public const CONTACT_FIELDS = [
        'firstname' => 'First name',
        'lastname' => 'Last name',
        'email' => 'Email',
        'speciality' => 'Speciality',
        'country' => 'Country',
        'phone' => 'Phone',
    ];

    /** Placeholders filled by the system itself; the user never maps them. */
    public const SYSTEM_PLACEHOLDERS = ['unsubscribe_url'];

    private const PATTERN = '/\{\{\s*([A-Za-z0-9_.\-]{1,100})\s*\}\}/';

    /**
     * Unique placeholder names found in the given texts, in order of first appearance,
     * excluding system placeholders.
     *
     * @return list<string>
     */
    public function extract(?string ...$texts): array
    {
        $names = [];
        foreach ($texts as $text) {
            if ($text === null || $text === '') {
                continue;
            }
            preg_match_all(self::PATTERN, $text, $matches);
            foreach ($matches[1] as $name) {
                if (! in_array($name, self::SYSTEM_PLACEHOLDERS, true) && ! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Validation problems keyed by placeholder name (empty array = mapping is complete).
     *
     * @param  list<string>  $placeholders
     * @return array<string, string>
     */
    public function mappingErrors(array $placeholders, ?array $variables): array
    {
        $errors = [];
        foreach ($placeholders as $name) {
            $mapping = $variables[$name] ?? null;
            if (! is_array($mapping)) {
                $errors[$name] = 'Choose a value for {{'.$name.'}}.';

                continue;
            }
            $source = $mapping['source'] ?? null;
            if ($source === 'field') {
                if (! array_key_exists((string) ($mapping['field'] ?? ''), self::CONTACT_FIELDS)) {
                    $errors[$name] = 'Choose a valid contact field for {{'.$name.'}}.';
                } elseif (isset($mapping['fallback']) && ! is_string($mapping['fallback'])) {
                    $errors[$name] = 'The fallback for {{'.$name.'}} must be text.';
                }
            } elseif ($source === 'text') {
                if (! array_key_exists('value', $mapping) || ! is_string($mapping['value'] ?? null)) {
                    $errors[$name] = 'Enter the text for {{'.$name.'}}.';
                }
            } else {
                $errors[$name] = 'Choose a contact field or a fixed text for {{'.$name.'}}.';
            }
        }

        return $errors;
    }

    /**
     * Keep only the mappings of placeholders that still exist, normalised.
     *
     * @param  list<string>  $placeholders
     */
    public function normalizeMapping(array $placeholders, ?array $variables): array
    {
        $clean = [];
        foreach ($placeholders as $name) {
            $mapping = $variables[$name] ?? null;
            if (! is_array($mapping)) {
                continue;
            }
            if (($mapping['source'] ?? null) === 'field') {
                $clean[$name] = [
                    'source' => 'field',
                    'field' => (string) ($mapping['field'] ?? ''),
                    'fallback' => (string) ($mapping['fallback'] ?? ''),
                ];
            } elseif (($mapping['source'] ?? null) === 'text') {
                $clean[$name] = ['source' => 'text', 'value' => (string) ($mapping['value'] ?? '')];
            }
        }

        return $clean;
    }

    /**
     * Final value of every mapped placeholder for one contact.
     *
     * @param  array<string, mixed>  $contact  csv_data attributes (firstname, lastname, ...)
     * @return array<string, string>
     */
    public function resolve(array $variables, array $contact): array
    {
        $values = [];
        foreach ($variables as $name => $mapping) {
            if (($mapping['source'] ?? null) === 'text') {
                $values[$name] = (string) ($mapping['value'] ?? '');

                continue;
            }
            $value = trim((string) ($contact[$mapping['field'] ?? ''] ?? ''));
            $values[$name] = $value !== '' ? $value : (string) ($mapping['fallback'] ?? '');
        }

        return $values;
    }

    /**
     * Replace placeholders in a text. Values are HTML-escaped when $html is true so a
     * contact name can never inject markup. Unknown placeholders are left untouched.
     *
     * @param  array<string, string>  $values
     */
    public function apply(string $text, array $values, bool $html): string
    {
        return preg_replace_callback(self::PATTERN, function (array $match) use ($values, $html) {
            if (! array_key_exists($match[1], $values)) {
                return $match[0];
            }
            $value = (string) $values[$match[1]];

            return $html ? htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
        }, $text) ?? $text;
    }
}
