<?php

namespace App\Services\Email;

/**
 * Turns the pasted HTML into the final message for one recipient.
 *
 * The user's HTML is kept as-is: only <script> blocks are removed, placeholders are
 * replaced, a hidden preheader is inserted and an unsubscribe line is added
 * automatically unless the HTML already contains {{unsubscribe_url}}.
 */
class EmailComposer
{
    public function __construct(private EmailVariableService $variables) {}

    /**
     * @param  array{subject: string, preheader?: ?string, html: string, variables?: ?array, from_name: string, from_email: string, reply_to?: ?string}  $content
     * @param  array<string, mixed>  $contact  csv_data attributes used by field placeholders
     * @param  array<string, string>  $tags  provider tags, e.g. ['campaign_id' => '5', 'recipient_id' => '91']
     * @param  array<string, string>|null  $overrideValues  explicit placeholder values (test emails)
     */
    public function compose(
        array $content,
        string $toEmail,
        array $contact,
        string $unsubscribeToken,
        array $tags = [],
        bool $test = false,
        ?array $overrideValues = null,
    ): EmailMessage {
        $values = $overrideValues ?? $this->variables->resolve($content['variables'] ?? [], $contact);

        $subject = $this->singleLine($this->variables->apply($content['subject'], $values, false));
        if ($test) {
            $subject = config('email_marketing.test_subject_prefix').$subject;
        }
        $preheader = $this->singleLine($this->variables->apply((string) ($content['preheader'] ?? ''), $values, false));

        $html = $this->stripScripts($content['html']);
        $html = $this->variables->apply($html, $values, true);
        $html = $this->withUnsubscribe($html, $this->unsubscribePageUrl($unsubscribeToken));
        if ($preheader !== '') {
            $html = $this->withPreheader($html, $preheader);
        }

        return new EmailMessage(
            fromName: $this->singleLine($content['from_name']),
            fromEmail: trim($content['from_email']),
            to: $toEmail,
            replyTo: ($content['reply_to'] ?? null) ?: null,
            subject: $subject,
            html: $html,
            text: $this->toText($html),
            headers: [
                'List-Unsubscribe' => '<'.$this->oneClickUrl($unsubscribeToken).'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
            tags: $tags,
            mergeValues: $values,
        );
    }

    public function unsubscribePageUrl(string $token): string
    {
        return rtrim((string) config('email_marketing.unsubscribe.page_url'), '/').'/'.rawurlencode($token);
    }

    public function oneClickUrl(string $token): string
    {
        return rtrim((string) config('email_marketing.unsubscribe.one_click_url'), '/').'/'.rawurlencode($token);
    }

    private function withUnsubscribe(string $html, string $url): string
    {
        $escaped = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/\{\{\s*unsubscribe_url\s*\}\}/', $html)) {
            return preg_replace('/\{\{\s*unsubscribe_url\s*\}\}/', $escaped, $html);
        }

        return $this->insertBeforeBodyEnd($html, $this->footer($escaped));
    }

    private function footer(string $escapedUrl): string
    {
        $company = htmlspecialchars((string) config('email_marketing.footer.company'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $address = trim((string) config('email_marketing.footer.address'));
        $addressLine = $address !== ''
            ? '<br>'.htmlspecialchars($address, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0;padding:0;">'
            .'<tr><td align="center" style="padding:24px 16px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:18px;color:#8a8f98;">'
            .'You are receiving this email from '.$company.'.'.$addressLine
            .'<br><a ses:no-track href="'.$escapedUrl.'" style="color:#8a8f98;text-decoration:underline;">Unsubscribe</a>'
            .'</td></tr></table>';
    }

    private function withPreheader(string $html, string $preheader): string
    {
        $hidden = '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:transparent;opacity:0;">'
            .htmlspecialchars($preheader, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            .'</div>';

        if (preg_match('/<body\b[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
            $position = $match[0][1] + strlen($match[0][0]);

            return substr($html, 0, $position).$hidden.substr($html, $position);
        }

        return $hidden.$html;
    }

    private function insertBeforeBodyEnd(string $html, string $fragment): string
    {
        $position = strripos($html, '</body>');

        return $position === false
            ? $html.$fragment
            : substr($html, 0, $position).$fragment.substr($html, $position);
    }

    private function stripScripts(string $html): string
    {
        return preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $html) ?? $html;
    }

    /** Headers and the subject must never contain line breaks. */
    private function singleLine(string $value): string
    {
        return trim(preg_replace('/[\r\n\t]+/', ' ', $value) ?? '');
    }

    /** Plain-text alternative (improves deliverability for HTML-only campaigns). */
    public function toText(string $html): string
    {
        $text = preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;
        // Hidden preheader stays out of the text part.
        $text = preg_replace('#<div[^>]*display\s*:\s*none[^>]*>.*?</div>#is', '', $text) ?? $text;
        $text = preg_replace_callback('#<a\b[^>]*href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is', function (array $match) {
            $label = trim(strip_tags($match[3]));
            $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return $label === '' || $label === $url ? $url : $label.' ('.$url.')';
        }, $text) ?? $text;
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|tr|h[1-6]|li|table)\s*>#i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
