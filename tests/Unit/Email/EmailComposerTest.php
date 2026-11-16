<?php

namespace Tests\Unit\Email;

use App\Services\Email\EmailComposer;
use Tests\TestCase;

class EmailComposerTest extends TestCase
{
    private function content(string $html, array $overrides = []): array
    {
        return array_merge([
            'subject' => "We are live, {{name}}!\n",
            'preheader' => 'Join now',
            'html' => $html,
            'variables' => [
                'name' => ['source' => 'field', 'field' => 'firstname', 'fallback' => ''],
                'link' => ['source' => 'text', 'value' => 'https://example.test/live?a=1&b=2'],
            ],
            'from_name' => 'Medcon',
            'from_email' => 'no-reply@medcon-me.com',
            'reply_to' => 'events@medcon-me.com',
        ], $overrides);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'email_marketing.unsubscribe.page_url' => 'https://database.example.test/unsubscribe',
            'email_marketing.unsubscribe.one_click_url' => 'https://api.example.test/api/v1/email/unsubscribe',
            'email_marketing.footer.company' => 'Medcon',
            'email_marketing.footer.address' => 'Dubai, UAE',
        ]);
    }

    public function test_it_renders_placeholders_footer_preheader_and_unsubscribe_headers(): void
    {
        $html = '<html><body><p>Dear Doctor. {{name}}</p><a href="{{link}}">Watch</a><script>alert(1)</script></body></html>';

        $message = app(EmailComposer::class)->compose($this->content($html), 'ali@example.test', ['firstname' => 'Ali'], 'tok123', ['campaign_id' => '7']);

        $this->assertSame('We are live, Ali!', $message->subject);
        $this->assertStringContainsString('<p>Dear Doctor. Ali</p>', $message->html);
        $this->assertStringContainsString('href="https://example.test/live?a=1&amp;b=2"', $message->html);
        $this->assertStringNotContainsString('<script', $message->html);
        // Preheader right after <body>, footer right before </body>.
        $this->assertMatchesRegularExpression('#<body><div style="display:none[^"]*">Join now</div><p>#', $message->html);
        $this->assertMatchesRegularExpression('#Unsubscribe</a></td></tr></table></body></html>$#', $message->html);
        $this->assertStringContainsString('https://database.example.test/unsubscribe/tok123', $message->html);
        $this->assertStringContainsString('Dubai, UAE', $message->html);
        $this->assertSame('<https://api.example.test/api/v1/email/unsubscribe/tok123>', $message->headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $message->headers['List-Unsubscribe-Post']);
        $this->assertSame(['name' => 'Ali', 'link' => 'https://example.test/live?a=1&b=2'], $message->mergeValues);
        $this->assertSame('events@medcon-me.com', $message->replyTo);
        // Plain-text alternative: no preheader, links expanded.
        $this->assertStringContainsString('Dear Doctor. Ali', $message->text);
        $this->assertStringContainsString('Watch (https://example.test/live?a=1&b=2)', $message->text);
        $this->assertStringNotContainsString('Join now', $message->text);
    }

    public function test_user_placed_unsubscribe_link_replaces_the_automatic_footer(): void
    {
        $html = '<body><p>Hi</p><a href="{{unsubscribe_url}}">Stop these emails</a></body>';

        $message = app(EmailComposer::class)->compose($this->content($html), 'a@example.test', [], 'tok', test: false);

        $this->assertStringContainsString('<a href="https://database.example.test/unsubscribe/tok">Stop these emails</a>', $message->html);
        $this->assertStringNotContainsString('You are receiving this email', $message->html);
    }

    public function test_test_emails_get_a_prefix_and_use_override_values(): void
    {
        $message = app(EmailComposer::class)->compose(
            $this->content('<p>Dear Doctor. {{name}}</p>'),
            'me@example.test',
            ['firstname' => 'Ignored'],
            'preview',
            test: true,
            overrideValues: ['name' => 'Majd']
        );

        $this->assertSame('[TEST] We are live, Majd!', $message->subject);
        // Fragment without <body>: footer is appended at the end.
        $this->assertStringStartsWith('<div style="display:none', $message->html);
        $this->assertStringContainsString('<p>Dear Doctor. Majd</p>', $message->html);
        $this->assertStringEndsWith('</table>', $message->html);
    }
}
