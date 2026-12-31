<?php

namespace App\Domain\Gtm\Outreach;

/**
 * The HTML dress of an outreach e-mail (31 Dec 2026). Pure: it reads nothing and sends nothing; the caller hands it the organisation's branding (OrganisationBranding::for), the
 * subject, the message and the signed unsubscribe address.
 *
 * FOUR DESIGNS, ONE MESSAGE. The sender writes plain text. A few plain-text habits become design, so a message looks designed without a form to fill in:
 *   - a line starting with "- " (or "* ") is a list item;       - lines "1. ", "2. " ... are steps (numbered cards, big numerals);
 *   - a line starting with "> " is a pull quote;                  - "Button text | https://link" on a line of its own is a button;
 *   - **bold** and ==highlight== inside a line;                    - "Title: a sentence" in a list item or a step gives it a title and a description.
 * The subject is the headline (its last word in the accent colour); the organisation's own logo and name are put at the top and in the footer; every design ends with the
 * UNSUBSCRIBE BUTTON.
 *
 * What it will never do: put another organisation's, or a made-up, name or logo anywhere (no branding = no mark), run any markup of the message (every character is escaped first;
 * only the habits above and a plain web address are turned into elements), or leave out the unsubscribe button. The plain-text twin of the mail, with its unsubscribe sentence, is
 * built by the mailer and goes with it.
 *
 * Built the way mail programs need it: tables, inline styles, a 600 px column that falls to the screen width on a phone (two-column grids stack), no web fonts, scripts or background
 * images, and buttons that are padded links in coloured cells (they work in Outlook too).
 */
final class EmailLayout
{
    /** @var array<string, array{name: string, description: string}> */
    public const DESIGNS = [
        'editorial' => ['name' => 'Editorial', 'description' => 'Warm and confident: a large headline with its last word in your colour, numbered lists, a pull quote, a black button and a dark footer.'],
        'spotlight' => ['name' => 'Spotlight', 'description' => 'A bold colour band with your logo, the headline and your button, then numbered step cards.'],
        'minimal' => ['name' => 'Minimal', 'description' => 'A soft grey page with rounded cards, a centred headline, a feature grid and your name as a quiet watermark.'],
        'plain' => ['name' => 'Plain', 'description' => 'One white card with a thin colour line. The simplest choice.'],
    ];

    public const DEFAULT_DESIGN = 'editorial';

    public const DEFAULT_ACCENT = '#2563eb';

    /** The font stack, followed by the wrapping rules: this constant is only ever written as `font-family:<FONT>;`, so every piece of text carries them. A word longer than its column (an address, a link) breaks instead of stretching the card (`word-break:break-word` and `overflow-wrap:anywhere` lower the minimum width of the text; `word-wrap` is for the clients that know only that). */
    private const FONT = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Helvetica,Arial,sans-serif;word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word";

    public static function design(?string $key): string
    {
        return $key !== null && isset(self::DESIGNS[$key]) ? $key : self::DEFAULT_DESIGN;
    }

    /** A colour as `#rrggbb`, or the default blue. Anything else (a name, a script, three digits) is not trusted into a style attribute. */
    public static function accent(?string $hex): string
    {
        $hex = strtolower(trim((string) $hex));

        return preg_match('/^#[0-9a-f]{6}$/', $hex) === 1 ? $hex : self::DEFAULT_ACCENT;
    }

    /**
     * @param  array{institute_name?: ?string, logo_url?: ?string}  $brand
     * @param  string  $footerNote  an optional line of the organisation's own (an address, a tagline) under its name in the footer; plain text, escaped, 300 characters at most
     */
    public static function render(array $brand, string $design, string $accent, string $subject, string $body, string $unsubscribeUrl, string $footerNote = ''): string
    {
        $design = self::design($design);
        $accent = self::accent($accent);
        $c = [
            'accent' => $accent, 'on' => self::onAccent($accent), 'link' => self::linkColor($accent), 'tint' => self::mix($accent, '#ffffff', 0.88), 'soft' => self::mix($accent, '#ffffff', 0.94),
            'name' => trim((string) ($brand['institute_name'] ?? '')), 'logo' => self::safeSrc((string) ($brand['logo_url'] ?? '')),
            'subject' => trim($subject), 'url' => self::safeUrl($unsubscribeUrl) ?? '#', 'ink' => '#161b22',
            'note' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $footerNote)), 0, 300),
        ];
        $blocks = self::blocks($body);
        $preheader = e(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $body)), 0, 110));

        [$page, $inner] = match ($design) {
            'spotlight' => ['#eef1f8', self::spotlight($c, $blocks)],
            'minimal' => ['#eff0f4', self::minimal($c, $blocks)],
            'plain' => ['#f3f4f6', self::plain($c, $blocks)],
            default => ['#f1ece5', self::editorial($c, $blocks)],
        };

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta http-equiv="X-UA-Compatible" content="IE=edge"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
            .'<title>'.e($c['subject']).'</title>'
            .'<style>@media only screen and (max-width:620px){.px{padding-left:22px!important;padding-right:22px!important}.card{border-radius:0!important;border-left:0!important;border-right:0!important}'
            .'.h1{font-size:30px!important;line-height:1.15!important}.h1s{font-size:22px!important;line-height:1.2!important}.stack{display:block!important;width:100%!important}.gap{padding-right:0!important;padding-left:0!important}.mark{font-size:44px!important}}</style>'
            .'</head><body style="margin:0;padding:0;background-color:'.$page.';-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">'
            .'<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;color:'.$page.'">'.$preheader.'</div>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="'.$page.'" style="table-layout:fixed;background-color:'.$page.'">'
            .'<tr><td align="center" style="padding:28px 12px 36px 12px">'.$inner.'</td></tr></table></body></html>';
    }

    // ── the four designs ─────────────────────────────────────────────────────────

    /** Warm canvas, big headline with an accent last word, a dark footer. */
    private static function editorial(array $c, array $blocks): string
    {
        $eyebrow = $c['name'] !== '' ? '<p style="margin:0 0 14px 0;font-family:'.self::FONT.';font-size:11px;line-height:1.4;font-weight:700;letter-spacing:2px;color:#8a8379">A MESSAGE FROM '.e(mb_strtoupper($c['name'])).'</p>' : '';
        $size = self::headlineSize($c['subject'], 40, 32);
        $head = $c['name'] !== '' || $c['logo'] !== null ? '<tr><td class="px" style="padding:30px 40px 0 40px">'.self::mark($c, '#161b22', false).'</td></tr>' : '';
        $hero = '<tr><td class="px" style="padding:'.($head === '' ? '44px' : '34px').' 40px 6px 40px">'.$eyebrow
            .'<h1 class="'.self::headlineClass($size).'" style="margin:0;font-family:'.self::FONT.';font-size:'.$size.'px;line-height:1.1;font-weight:800;letter-spacing:-1px;color:#161b22">'.self::headline($c['subject'], $c['accent']).'</h1></td></tr>';
        $body = '<tr><td class="px" style="padding:22px 40px 44px 40px;font-family:'.self::FONT.';font-size:16px;line-height:1.7;color:#2b313a">'
            .self::render_blocks($blocks, $c, ['ul' => 'dots', 'ol' => 'big', 'button' => 'dark', 'quote' => 'soft'])
            .'</td></tr>';

        $legal = '<p style="margin:18px 0 0 0;font-family:'.self::FONT.';font-size:12px;line-height:1.7;color:#9aa3af">'.($c['note'] !== '' ? e($c['note']).'<br>' : '').'You are receiving this email because we thought it could be relevant to you.</p>';
        $foot = '<tr><td class="px" bgcolor="#0f1720" style="background-color:#0f1720;padding:34px 40px 36px 40px">'
            .($c['name'] !== '' || $c['logo'] !== null ? self::mark($c, '#ffffff', true) : '')
            .$legal
            .'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:20px"><tr>'
            .'<td align="center" style="border:1px solid #4b5563;border-radius:999px">'.self::unsubscribeLink($c, '#ffffff').'</td></tr></table></td></tr>';

        return '<table role="presentation" class="card" width="620" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;width:100%;max-width:620px;background-color:#fcfbf9;border:1px solid #e8e1d8;border-radius:22px;overflow:hidden">'
            .$head.$hero.$body.$foot.'</table>';
    }

    /** A bold colour band with the headline and the first button, numbered step cards, a watermark footer. */
    private static function spotlight(array $c, array $blocks): string
    {
        $hoisted = null;
        foreach ($blocks as $i => $b) {
            if ($b['t'] === 'button') {
                $hoisted = $b;
                unset($blocks[$i]);
                break;
            }
        }
        $size = self::headlineSize($c['subject'], 36, 30);
        $mark = $c['name'] !== '' || $c['logo'] !== null ? self::mark($c, $c['on'], true) : '';
        $btn = $hoisted !== null ? '<div style="margin-top:26px">'.self::button($hoisted['label'], $hoisted['url'], $c, 'light').'</div>' : '';
        $hero = '<tr><td class="px" bgcolor="'.$c['accent'].'" style="background-color:'.$c['accent'].';padding:38px 40px 44px 40px">'.$mark
            .'<h1 class="'.self::headlineClass($size).'" style="margin:'.($mark === '' ? '0' : '32px').' 0 0 0;font-family:'.self::FONT.';font-size:'.$size.'px;line-height:1.15;font-weight:800;font-style:italic;letter-spacing:-.5px;color:'.$c['on'].'">'.e($c['subject']).'</h1>'
            .$btn.'</td></tr>';
        $body = '<tr><td class="px" style="padding:38px 40px 44px 40px;font-family:'.self::FONT.';font-size:16px;line-height:1.7;color:#2b313a">'
            .self::render_blocks(array_values($blocks), $c, ['ul' => 'dots', 'ol' => 'cards', 'button' => 'accent', 'quote' => 'soft'])
            .'</td></tr>';

        return '<table role="presentation" class="card" width="620" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;width:100%;max-width:620px;background-color:#ffffff;border:1px solid #e3e7f0;border-radius:22px;overflow:hidden">'
            .$hero.$body.'</table>'.self::footer($c, '#eef1f8', '#dfe4f0', 620);
    }

    /** A soft grey page, rounded cards, a centred headline, a feature grid, a watermark. */
    private static function minimal(array $c, array $blocks): string
    {
        $size = self::headlineSize($c['subject'], 36, 30);
        $mark = $c['name'] !== '' || $c['logo'] !== null ? '<div style="margin-bottom:26px">'.self::mark($c, '#161b22', false, true).'</div>' : '';
        $card = 'style="table-layout:fixed;width:100%;max-width:600px;background-color:#ffffff;border-radius:20px"';
        $hero = '<table role="presentation" class="card" width="600" cellpadding="0" cellspacing="0" border="0" '.$card.'><tr><td class="px" align="center" style="padding:42px 44px 40px 44px">'.$mark
            .'<h1 class="'.self::headlineClass($size).'" style="margin:0;font-family:'.self::FONT.';font-size:'.$size.'px;line-height:1.15;font-weight:800;letter-spacing:-.8px;color:#161b22;text-align:center">'.self::headline($c['subject'], $c['accent']).'</h1></td></tr></table>';
        $msg = '<table role="presentation" class="card" width="600" cellpadding="0" cellspacing="0" border="0" '.$card.'><tr><td class="px" style="padding:36px 44px 40px 44px;font-family:'.self::FONT.';font-size:16px;line-height:1.7;color:#2b313a">'
            .self::render_blocks($blocks, $c, ['ul' => 'grid', 'ol' => 'rows', 'button' => 'accent', 'quote' => 'card'])
            .'</td></tr></table>';

        return $hero.'<div style="height:12px;line-height:12px;font-size:0">&nbsp;</div>'.$msg.self::footer($c, '#eff0f4', '#e1e3eb', 600);
    }

    /** One white card with a thin colour line: the simplest. */
    private static function plain(array $c, array $blocks): string
    {
        $bar = '<tr><td height="4" bgcolor="'.$c['accent'].'" style="background-color:'.$c['accent'].';height:4px;font-size:0;line-height:0">&nbsp;</td></tr>';
        $top = $bar.($c['name'] !== '' || $c['logo'] !== null ? '<tr><td class="px" style="padding:28px 36px 22px 36px;border-bottom:1px solid #eef0f3">'.self::mark($c, '#111827', false).'</td></tr>' : '');
        $body = '<tr><td class="px" style="padding:34px 36px 38px 36px;font-family:'.self::FONT.';font-size:16px;line-height:1.7;color:#1f2937">'
            .self::render_blocks($blocks, $c, ['ul' => 'dots', 'ol' => 'rows', 'button' => 'accent', 'quote' => 'card']).'</td></tr>';

        return '<table role="presentation" class="card" width="600" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;width:100%;max-width:600px;background-color:#ffffff;border:1px solid #e5e7eb;border-radius:16px;overflow:hidden">'
            .$top.$body.'</table>'.self::footer($c, '#f3f4f6', '#f3f4f6', 600, false);
    }

    /** The footer under a card: who it is from, why, the Unsubscribe button and, optionally, the organisation's name as a large quiet watermark. */
    private static function footer(array $c, string $page, string $mark, int $width, bool $watermark = true): string
    {
        $who = $c['name'] !== '' ? '<strong style="color:#374151">'.e($c['name']).'</strong><br>' : '';
        $who .= $c['note'] !== '' ? e($c['note']).'<br>' : '';
        $water = '';
        if ($watermark && $c['name'] !== '') {
            $short = trim((string) preg_replace('/\b(pvt\.?|private|ltd\.?|limited|inc\.?|llc|llp|corp\.?)\b/iu', '', $c['name']), " \t.,");
            $short = $short !== '' ? $short : $c['name'];
            $px = (int) max(34, min(88, 900 / max(8, mb_strlen($short))));
            $water = '<tr><td align="center" class="mark" style="padding:6px 20px 0 20px;font-family:'.self::FONT.';font-size:'.$px.'px;line-height:1;font-weight:800;letter-spacing:-2px;color:'.$mark.'">'.e($short).'</td></tr>';
        }

        return '<table role="presentation" width="'.$width.'" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;width:100%;max-width:'.$width.'px">'
            .'<tr><td align="center" class="px" style="padding:26px 36px 10px 36px;font-family:'.self::FONT.';font-size:12px;line-height:1.7;color:#6b7280">'
            .$who.'You are receiving this email because we thought it could be relevant to you.</td></tr>'
            .'<tr><td align="center" style="padding:10px 24px 22px 24px"><table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center"><tr>'
            .'<td align="center" bgcolor="#ffffff" style="background-color:#ffffff;border:1px solid #d1d5db;border-radius:999px">'.self::unsubscribeLink($c, '#374151').'</td></tr></table></td></tr>'
            .$water.'</table>';
    }

    private static function unsubscribeLink(array $c, string $color): string
    {
        return '<a href="'.e($c['url']).'" target="_blank" style="display:inline-block;padding:11px 26px;font-family:'.self::FONT.';font-size:13px;line-height:1.2;font-weight:600;color:'.$color.';text-decoration:none;border-radius:999px">Unsubscribe</a>';
    }

    // ── the message, block by block ──────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  array{ul: string, ol: string, button: string, quote: string}  $style
     */
    private static function render_blocks(array $blocks, array $c, array $style): string
    {
        $out = '';
        $last = count($blocks) - 1;
        foreach ($blocks as $i => $b) {
            $gap = $i === $last ? '0' : '20px';
            $out .= match ($b['t']) {
                'ul' => '<div style="margin:0 0 '.$gap.' 0">'.self::bulletList($b['items'], $c, $style['ul']).'</div>',
                'ol' => '<div style="margin:0 0 '.$gap.' 0">'.self::stepList($b['items'], $c, $style['ol']).'</div>',
                'quote' => '<div style="margin:0 0 '.$gap.' 0">'.self::quote($b['text'], $c, $style['quote']).'</div>',
                'button' => '<div style="margin:2px 0 '.$gap.' 0">'.self::button($b['label'], $b['url'], $c, $style['button']).'</div>',
                default => '<p style="margin:0 0 '.$gap.' 0">'.self::inline($b['text'], $c).'</p>',
            };
        }

        return $out;
    }

    /** "Title: a sentence" -> [title, sentence]; anything else -> [text, null]. */
    private static function split(string $item): array
    {
        if (preg_match('/^(.{2,60}?)\s*[:\x{2013}\x{2014}]\s+(.+)$/su', $item, $m) === 1) {
            $desc = trim($m[2]);

            return [trim($m[1]), mb_strtoupper(mb_substr($desc, 0, 1)).mb_substr($desc, 1)];
        }

        return [trim($item), null];
    }

    private static function bulletList(array $items, array $c, string $mode): string
    {
        if ($mode === 'grid') {
            $rows = '';
            foreach (array_chunk($items, 2) as $pair) {
                $cells = '';
                foreach ($pair as $k => $item) {
                    [$title, $desc] = self::split($item);
                    $cells .= '<td class="stack gap" width="50%" valign="top" style="width:50%;padding:0 '.($k === 0 ? '14px' : '0').' 18px '.($k === 1 ? '14px' : '0').'">'
                        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td style="border-top:2px solid '.$c['ink'].';padding-top:12px;font-family:'.self::FONT.';font-size:15px;line-height:1.5;font-weight:700;color:'.$c['ink'].'">'.self::inline($title, $c).'</td></tr>'
                        .($desc !== null ? '<tr><td style="padding-top:4px;font-family:'.self::FONT.';font-size:14px;line-height:1.55;color:#6b7280">'.self::inline($desc, $c).'</td></tr>' : '').'</table></td>';
                }
                if (count($pair) === 1) {
                    $cells .= '<td class="stack" width="50%" style="width:50%">&nbsp;</td>';
                }
                $rows .= '<tr>'.$cells.'</tr>';
            }

            return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$rows.'</table>';
        }

        $rows = '';
        foreach ($items as $item) {
            [$title, $desc] = self::split($item);
            $text = $desc === null ? self::inline($title, $c) : '<strong style="font-weight:700;color:'.$c['ink'].'">'.self::inline($title, $c).'</strong><span style="color:#9aa3af">&nbsp;&ndash;&nbsp;</span>'.self::inline($desc, $c);
            $rows .= '<tr><td width="26" valign="top" style="width:26px;padding:10px 0 0 0"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="9" height="9" bgcolor="'.$c['accent'].'" style="width:9px;height:9px;background-color:'.$c['accent'].';border-radius:50%;font-size:0;line-height:0">&nbsp;</td></tr></table></td>'
                .'<td valign="top" style="padding:0 0 8px 0">'.$text.'</td></tr>';
        }

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$rows.'</table>';
    }

    private static function stepList(array $items, array $c, string $mode): string
    {
        $out = '';
        $n = 0;
        $last = count($items) - 1;
        foreach ($items as $i => $item) {
            $n++;
            [$title, $desc] = self::split($item);
            if ($mode === 'cards') {
                $num = '<td width="54" valign="middle" style="width:54px;padding:18px 0 '.($desc === null ? '18px' : '14px').' 20px;font-family:'.self::FONT.';font-size:40px;line-height:1;font-weight:800;color:'.$c['accent'].'">'.$n.'</td>';
                $ttl = '<td valign="middle" style="padding:18px 20px '.($desc === null ? '18px' : '14px').' 8px;font-family:'.self::FONT.';font-size:17px;line-height:1.35;font-weight:600;color:'.$c['ink'].'">'.self::inline($title, $c).'</td>';
                $descRow = $desc !== null ? '<tr><td colspan="2" style="border-top:1px solid #dfe3ec;padding:14px 20px 18px 20px;font-family:'.self::FONT.';font-size:15px;line-height:1.6;color:#4b5563">'.self::inline($desc, $c).'</td></tr>' : '';
                $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #dfe3ec;border-radius:16px;margin:0 0 '.($i === $last ? '0' : '14px').' 0"><tr>'.$num.$ttl.'</tr>'.$descRow.'</table>';
            } elseif ($mode === 'big') {
                $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
                    .'<td width="64" valign="top" style="width:64px;padding:'.($i === 0 ? '4px' : '18px').' 0 0 0;font-family:'.self::FONT.';font-size:34px;line-height:1;font-weight:800;letter-spacing:-1px;color:'.$c['accent'].'">'.sprintf('%02d', $n).'</td>'
                    .'<td valign="top" style="padding:'.($i === 0 ? '0' : '14px').' 0 '.($i === $last ? '0' : '14px').' 0;'.($i === 0 ? '' : 'border-top:1px solid #e8e1d8;').'">'
                    .'<div style="font-family:'.self::FONT.';font-size:17px;line-height:1.4;font-weight:700;color:'.$c['ink'].'">'.self::inline($title, $c).'</div>'
                    .($desc !== null ? '<div style="padding-top:3px;font-family:'.self::FONT.';font-size:15px;line-height:1.6;color:#5b6470">'.self::inline($desc, $c).'</div>' : '').'</td></tr></table>';
            } else {
                $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
                    .'<td width="40" valign="top" style="width:40px;padding:0 0 12px 0"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="28" height="28" align="center" bgcolor="'.$c['tint'].'" style="width:28px;height:28px;background-color:'.$c['tint'].';border-radius:50%;font-family:'.self::FONT.';font-size:13px;line-height:28px;font-weight:700;color:'.$c['link'].'">'.$n.'</td></tr></table></td>'
                    .'<td valign="top" style="padding:2px 0 12px 0">'.($desc === null ? self::inline($title, $c) : '<strong style="font-weight:700;color:'.$c['ink'].'">'.self::inline($title, $c).'</strong><span style="color:#9aa3af">&nbsp;&ndash;&nbsp;</span>'.self::inline($desc, $c)).'</td></tr></table>';
            }
        }

        return $out;
    }

    private static function quote(string $text, array $c, string $mode): string
    {
        $author = null;
        if (preg_match('/^(.*\S)\s+[\x{2014}\x{2013}-]{1,2}\s+(\S.{0,80})$/su', $text, $m) === 1) {
            [$text, $author] = [trim($m[1]), trim($m[2])];
        }
        $text = trim($text, " \t\n\"\x{201c}\x{201d}");
        $who = $author !== null ? '<div style="padding-top:12px;font-family:'.self::FONT.';font-size:13px;line-height:1.4;font-weight:700;color:'.$c['ink'].'">'.e($author).'</div>' : '';

        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td width="4" bgcolor="'.$c['accent'].'" style="width:4px;background-color:'.$c['accent'].';font-size:0;line-height:0">&nbsp;</td>'
            .'<td bgcolor="'.($mode === 'card' ? '#f6f7fa' : $c['soft']).'" style="background-color:'.($mode === 'card' ? '#f6f7fa' : $c['soft']).';padding:20px 24px 20px 22px;border-radius:0 14px 14px 0">'
            .'<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:34px;line-height:20px;font-weight:700;color:'.$c['accent'].'">&ldquo;</div>'
            .'<div style="font-family:'.self::FONT.';font-size:17px;line-height:1.6;font-style:italic;color:#1f2937">'.self::inline($text, $c).'</div>'.$who.'</td></tr></table>';
    }

    /** A pill button: a padded link in a coloured cell. `dark`, `accent` or `light` (for a colour band), with an arrow. */
    private static function button(string $label, string $url, array $c, string $style): string
    {
        [$bg, $fg, $disc, $arrow] = match ($style) {
            'dark' => ['#161b22', '#ffffff', '#ffffff', '#161b22'],
            'light' => ['#ffffff', '#161b22', $c['accent'], $c['on']],
            default => [$c['accent'], $c['on'], $c['on'], $c['accent']],
        };

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td align="center" bgcolor="'.$bg.'" style="background-color:'.$bg.';border-radius:999px">'
            .'<a href="'.e($url).'" target="_blank" style="display:inline-block;padding:13px 14px 13px 26px;font-family:'.self::FONT.';font-size:15px;line-height:1.2;font-weight:700;color:'.$fg.';text-decoration:none;border-radius:999px">'
            .e($label).'&nbsp;&nbsp;<span style="display:inline-block;width:28px;height:28px;border-radius:50%;background-color:'.$disc.';color:'.$arrow.';text-align:center;line-height:28px;font-size:15px">&rarr;</span></a></td></tr></table>';
    }

    /** The organisation's mark: its logo (on a white chip when it sits on a colour or dark ground) and its name, side by side. Either may be missing; with neither, nothing is drawn. */
    private static function mark(array $c, string $nameColor, bool $chip, bool $center = false): string
    {
        $cells = '';
        if ($c['logo'] !== null) {
            $img = '<img src="'.e($c['logo']).'" alt="'.e($c['name'] !== '' ? $c['name'] : 'Logo').'" height="40" style="display:block;border:0;outline:none;text-decoration:none;height:40px;width:auto;max-width:180px">';
            $cells .= $chip
                ? '<td style="padding-right:14px;vertical-align:middle"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#ffffff" style="background-color:#ffffff;border-radius:12px;padding:8px 12px">'.$img.'</td></tr></table></td>'
                : '<td style="padding-right:14px;vertical-align:middle">'.$img.'</td>';
        }
        if ($c['name'] !== '') {
            $cells .= '<td style="vertical-align:middle;font-family:'.self::FONT.';font-size:18px;line-height:1.3;font-weight:700;color:'.$nameColor.'">'.e($c['name']).'</td>';
        }

        return $cells === '' ? '' : '<table role="presentation" cellpadding="0" cellspacing="0" border="0"'.($center ? ' align="center"' : '').'><tr>'.$cells.'</tr></table>';
    }

    /** The subject as a headline with its last word in the accent colour (a one-word subject is left alone). */
    private static function headline(string $subject, string $accent): string
    {
        $subject = trim($subject);
        $at = mb_strrpos($subject, ' ');
        if ($at === false) {
            return e($subject);
        }

        return e(mb_substr($subject, 0, $at)).' <span style="color:'.$accent.'">'.e(mb_substr($subject, $at + 1)).'</span>';
    }

    // ── reading the message ──────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private static function blocks(string $body): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if ($text === '') {
            return [];
        }
        $blocks = [];
        $cur = null;
        $flush = static function () use (&$blocks, &$cur): void {
            if ($cur !== null) {
                $blocks[] = $cur;
                $cur = null;
            }
        };
        foreach (explode("\n", $text) as $raw) {
            $line = rtrim($raw);
            if (trim($line) === '') {
                $flush();

                continue;
            }
            if (preg_match('/^\s*[-\x{2022}*]\s+(\S.*)$/u', $line, $m) === 1) {
                if ($cur === null || $cur['t'] !== 'ul') {
                    $flush();
                    $cur = ['t' => 'ul', 'items' => []];
                }
                $cur['items'][] = trim($m[1]);

                continue;
            }
            if (preg_match('/^\s*\d{1,2}[.)]\s+(\S.*)$/u', $line, $m) === 1) {
                if ($cur === null || $cur['t'] !== 'ol') {
                    $flush();
                    $cur = ['t' => 'ol', 'items' => []];
                }
                $cur['items'][] = trim($m[1]);

                continue;
            }
            if (preg_match('/^\s*>\s?(.*)$/u', $line, $m) === 1) {
                if ($cur === null || $cur['t'] !== 'quote') {
                    $flush();
                    $cur = ['t' => 'quote', 'text' => ''];
                }
                $cur['text'] .= ($cur['text'] !== '' ? "\n" : '').trim($m[1]);

                continue;
            }
            if (preg_match('~^(.{2,48}?)\s*\|\s*(https?://\S+)\s*$~u', $line, $m) === 1 && self::safeUrl($m[2]) !== null) {
                $flush();
                $blocks[] = ['t' => 'button', 'label' => trim($m[1]), 'url' => self::safeUrl($m[2])];

                continue;
            }
            if ($cur === null || $cur['t'] !== 'p') {
                $flush();
                $cur = ['t' => 'p', 'text' => ''];
            }
            $cur['text'] .= ($cur['text'] !== '' ? "\n" : '').trim($line);
        }
        $flush();

        return $blocks;
    }

    /** One line of the message as HTML: every character escaped first, then **bold**, ==highlight== and plain web addresses become elements. */
    private static function inline(string $text, array $c): string
    {
        $s = nl2br(e($text), false);
        $s = preg_replace('/\*\*(.+?)\*\*/su', '<strong style="font-weight:700;color:'.$c['ink'].'">$1</strong>', $s) ?? $s;
        $s = preg_replace('/==(.+?)==/su', '<span style="background-color:#fef08a;color:#1f2937;padding:1px 5px;border-radius:4px">$1</span>', $s) ?? $s;

        return preg_replace_callback('~https?://[^\s<]+~i', static function (array $m) use ($c): string {
            $url = rtrim($m[0], '.,;:!?)');

            return '<a href="'.$url.'" target="_blank" style="color:'.$c['link'].';text-decoration:underline">'.$url.'</a>'.substr($m[0], strlen($url));
        }, $s) ?? $s;
    }

    // ── colours and addresses ────────────────────────────────────────────────────

    /** The colour of a link: the accent, darkened when it is too light to read on white (a yellow link would not be). */
    private static function linkColor(string $hex): string
    {
        [$r, $g, $b] = self::rgb($hex);
        if ((0.299 * $r + 0.587 * $g + 0.114 * $b) <= 140) {
            return $hex;
        }

        return sprintf('#%02x%02x%02x', (int) ($r * 0.55), (int) ($g * 0.55), (int) ($b * 0.55));
    }

    /** White or near-black, whichever reads on this colour. */
    private static function onAccent(string $hex): string
    {
        [$r, $g, $b] = self::rgb($hex);

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#111827' : '#ffffff';
    }

    /** `$hex` blended towards `$with` (0 = all `$hex`, 1 = all `$with`): the pale tints behind numbers and quotes. */
    private static function mix(string $hex, string $with, float $amount): string
    {
        [$r, $g, $b] = self::rgb($hex);
        [$r2, $g2, $b2] = self::rgb($with);

        return sprintf('#%02x%02x%02x', (int) round($r + ($r2 - $r) * $amount), (int) round($g + ($g2 - $g) * $amount), (int) round($b + ($b2 - $b) * $amount));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /**
     * An http(s) address only; anything else (a data: or javascript: address, a relative path) is dropped. A file name with a space or another unsafe character in it (an uploaded
     * "WhatsApp Image 2026-09-19 at 6.29.09 PM.jpg" is one) is percent-encoded, not refused: an address that is already encoded stays as it is.
     */
    /** A headline size that fits: by the length of the subject, and small enough that its longest word (an address, a link) fits the 540 px text column. */
    private static function headlineSize(string $subject, int $large, int $medium): int
    {
        $length = mb_strlen($subject);
        $size = $length > 90 ? 26 : ($length > 56 ? $medium : $large);
        $longest = max(1, ...array_map('mb_strlen', preg_split('/\s+/u', trim($subject)) ?: ['']));

        return (int) max(20, min($size, floor(540 / ($longest * 0.66))));
    }

    /** `h1` is the phone size (30 px); a headline already smaller than that on a laptop takes the smaller phone size too, so the phone rule never makes it bigger. */
    private static function headlineClass(int $size): string
    {
        return $size < 30 ? 'h1 h1s' : 'h1';
    }

    /** Where the logo comes from: a web address, or a picture attached to the mail (`cid:`), or one embedded in the page (`data:`, for the previews on screen). Anything else is not trusted into an attribute. */
    private static function safeSrc(string $src): ?string
    {
        $src = trim($src);
        if (preg_match('~^cid:[A-Za-z0-9._-]{1,60}$~', $src) === 1) {
            return $src;
        }
        if (strlen($src) <= 400000 && preg_match('~^data:image/(?:png|jpeg|gif);base64,[A-Za-z0-9+/=]++$~', $src) === 1) {
            return $src;
        }

        return self::safeUrl($src);
    }

    private static function safeUrl(string $url): ?string
    {
        $url = preg_replace_callback('~[^A-Za-z0-9\-._\~:/?#\[\]@!$&()*+,;=%]~', static fn (array $m): string => rawurlencode($m[0]), trim($url)) ?? '';

        return preg_match('~^https?://[^\s"\'<>]+$~i', $url) === 1 ? $url : null;
    }
}
