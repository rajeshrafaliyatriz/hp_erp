<?php

namespace App\Domain\Gtm\Outreach;

/**
 * An e-mail template as Template Management stores it (31 Dec 2026). It is an ordinary `document_templates` row of the category `email`, so it is per organisation, copied from a
 * ready-made sample, renamed, duplicated and deleted exactly like a certificate. Its `content` is a small JSON text, not a drawing:
 *
 *   {"v":1,"kind":"email","design":"editorial","accent":"#2563eb","footer_note":""}
 *
 * The organisation's own logo and name are never part of it: the mailer puts them at the top of every mail from the organisation's profile, and every mail ends with the
 * Unsubscribe button. Pure: reads nothing, sends nothing.
 */
final class EmailTemplates
{
    public const CATEGORY = 'email';

    public const NOTE_MAX = 300;

    /** What an e-mail template is when its content is empty, damaged or from the future: the default design in blue, no footer line. */
    public static function defaults(): array
    {
        return ['design' => EmailLayout::DEFAULT_DESIGN, 'accent' => EmailLayout::DEFAULT_ACCENT, 'footer_note' => ''];
    }

    /**
     * The look a template's content describes. Never throws: anything unreadable or unknown becomes the default for that part.
     *
     * @return array{design: string, accent: string, footer_note: string}
     */
    public static function parse(?string $content): array
    {
        $data = json_decode((string) $content, true);
        if (! is_array($data)) {
            return self::defaults();
        }
        $note = is_string($data['footer_note'] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $data['footer_note'])), 0, self::NOTE_MAX) : '';

        return [
            'design' => EmailLayout::design(is_string($data['design'] ?? null) ? $data['design'] : null),
            'accent' => EmailLayout::accent(is_string($data['accent'] ?? null) ? $data['accent'] : null),
            'footer_note' => $note,
        ];
    }

    public static function encode(string $design, string $accent, string $footerNote = ''): string
    {
        return (string) json_encode([
            'v' => 1, 'kind' => self::CATEGORY, 'design' => EmailLayout::design($design), 'accent' => EmailLayout::accent($accent),
            'footer_note' => mb_substr(trim($footerNote), 0, self::NOTE_MAX),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** What is wrong with a template's content, in words for the person who typed it, or null when it can be saved. Strict where `parse` is forgiving: a save must say no, a read must not break. */
    public static function problem(string $content): ?string
    {
        if (mb_strlen($content) > 2000) {
            return 'The e-mail template is too long.';
        }
        $data = json_decode($content, true);
        if (! is_array($data) || ($data['kind'] ?? null) !== self::CATEGORY) {
            return 'This is not an e-mail template.';
        }
        if (! is_string($data['design'] ?? null) || ! isset(EmailLayout::DESIGNS[$data['design']])) {
            return 'Choose one of the e-mail designs.';
        }
        if (! is_string($data['accent'] ?? null) || preg_match('/^#[0-9a-fA-F]{6}$/', $data['accent']) !== 1) {
            return 'The accent colour must be a colour code like #2563eb.';
        }
        if (isset($data['footer_note']) && (! is_string($data['footer_note']) || mb_strlen($data['footer_note']) > self::NOTE_MAX)) {
            return 'The footer line can be at most '.self::NOTE_MAX.' characters.';
        }

        return null;
    }

    /**
     * An example message that uses everything a message can use (a list, steps, a quote, bold, a highlight, a button), dressed in a template's look, with the organisation's real
     * logo and name and an unsubscribe button that goes nowhere. This is what the pictures in the gallery and the editor show.
     *
     * @param  array{institute_name?: ?string, logo_url?: ?string}  $brand
     * @param  array{design: string, accent: string, footer_note: string}  $look
     */
    public static function sample(array $brand, array $look): string
    {
        $org = trim((string) ($brand['institute_name'] ?? '')) ?: 'our team';
        $body = "Hello Asha,\n\nI am writing from ".rtrim($org, '. ').". We help teams like yours spend less time on **day-to-day paperwork**, and I thought a ==short conversation== might be useful.\n\n"
            ."- One place: every form and approval in a single dashboard\n- Fewer reminders: the right person is asked at the right time\n- A clear record: who approved what, and when\n- Works with your tools: no new login for your team\n\n"
            ."How a first conversation works:\n\n1. Pick a time: choose a 15-minute slot that suits you.\n2. Tell us what slows you down: we listen first, and only then show what might help.\n3. Decide: if it is not a fit, we say so.\n\n"
            ."> \"We went from chasing signatures to one dashboard in a week.\" \u{2014} Principal, a partner school\n\n"
            ."Book a 15-minute call | https://example.com/book\n\nWarm regards,\n{$org}";

        return EmailLayout::render($brand, $look['design'], $look['accent'], 'A quick idea for your team', $body, 'https://example.com/unsubscribe-preview', $look['footer_note']);
    }
}
