<?php

namespace Tests\Unit\Email;

use App\Services\Email\EmailVariableService;
use PHPUnit\Framework\TestCase;

class EmailVariableServiceTest extends TestCase
{
    private EmailVariableService $variables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->variables = new EmailVariableService();
    }

    public function test_it_extracts_unique_placeholders_in_order_and_skips_system_ones(): void
    {
        $names = $this->variables->extract(
            'Hello {{ name }}',
            '<p>Dear Doctor. {{name}}, join {{webinar_link}} — {{unsubscribe_url}} {{city}}</p>',
            null
        );

        $this->assertSame(['name', 'webinar_link', 'city'], $names);
    }

    public function test_mapping_errors_report_unmapped_and_invalid_placeholders(): void
    {
        $errors = $this->variables->mappingErrors(['name', 'link', 'x', 'y'], [
            'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
            'link' => ['source' => 'text', 'value' => 'https://example.test'],
            'x' => ['source' => 'field', 'field' => 'password'],
        ]);

        $this->assertSame(['x', 'y'], array_keys($errors));
    }

    public function test_empty_fallback_is_allowed_and_used_when_the_field_is_empty(): void
    {
        $mapping = [
            'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
            'link' => ['source' => 'text', 'value' => 'https://example.test/live'],
        ];

        $this->assertSame([], $this->variables->mappingErrors(['name', 'link'], $mapping));
        $this->assertSame(
            ['name' => 'Ahmad', 'link' => 'https://example.test/live'],
            $this->variables->resolve($mapping, ['firstname' => ' Ahmad '])
        );
        $this->assertSame('', $this->variables->resolve($mapping, ['firstname' => null])['name']);
    }

    public function test_apply_escapes_values_in_html_and_keeps_unknown_placeholders(): void
    {
        $html = $this->variables->apply('<p>Dear Doctor. {{name}} {{other}}</p>', ['name' => '<b>Ali</b> & Co'], true);
        $this->assertSame('<p>Dear Doctor. &lt;b&gt;Ali&lt;/b&gt; &amp; Co {{other}}</p>', $html);

        $subject = $this->variables->apply('Hi {{name}}', ['name' => 'Ali & Co'], false);
        $this->assertSame('Hi Ali & Co', $subject);
    }
}
