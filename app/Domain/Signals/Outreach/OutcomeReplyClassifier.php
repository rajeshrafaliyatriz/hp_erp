<?php

namespace App\Domain\Signals\Outreach;

/**
 * Reads the words of a reply and says, conservatively, what kind it is. Pure and deterministic (fixed phrases, no model, no network). When unsure the answer is `unclear`.
 *
 *   auto       an automatic reply (out of office, auto-responder, delivery notice): says nothing about interest
 *   optout     an explicit request to stop (unsubscribe, remove me, stop emailing, do not contact)
 *   negative   a clear decline ("not interested", "no thanks")
 *   positive   a clear ask for more ("interested", "send more details", "schedule a call")
 *   unclear    everything else, and any text with BOTH positive and negative phrases
 *
 * Only the new text of the reply is read: quoted lines (">") and everything after "On ... wrote:" / "Original Message" are ignored so our own pitch is never mistaken for the answer.
 */
final class OutcomeReplyClassifier
{
    public const AUTO = 'auto';
    public const OPTOUT = 'optout';
    public const NEGATIVE = 'negative';
    public const POSITIVE = 'positive';
    public const UNCLEAR = 'unclear';

    private const AUTO_PATTERNS = ['out of (the )?office', 'automatic reply', 'auto[- ]?reply', 'auto[- ]?response', 'autoresponder', 'away from (my )?(desk|email|office)', 'on (annual )?leave',
        'currently on vacation', 'do not reply to this (email|message)', 'this is an automated', 'automated (message|response|reply)', 'delivery status notification', 'will respond (when|upon) (i|my)'];

    private const OPTOUT_PATTERNS = ['unsubscribe', 'remove me', 'take me off', 'stop (emailing|e-mailing|sending|contacting|messaging)', 'do not (email|contact|e-mail)', "don'?t (email|contact|e-mail)",
        'opt[- ]?out', 'no more emails?', 'remove (my|this) (email|address)'];

    private const NEGATIVE_PATTERNS = ['not interested', 'no interest', 'no thanks', 'no,? thank you', 'not (a )?(good )?(fit|relevant)', 'not looking', 'not at this time', 'not required',
        "we (are|'re) (all set|good)", 'already (have|use|using)', 'not (right now|a priority)', 'no need'];

    private const POSITIVE_PATTERNS = ['interested', "let'?s (talk|connect|schedule|chat)", 'happy to (talk|chat|connect|meet)', '(schedule|book|set up|arrange) (a|an|the) (call|meeting|demo)', 'send (me )?(more )?(info|information|details|a (brochure|proposal|quote))',
        'tell me more', 'would like to (know|learn|see) more', 'can we (meet|talk|connect|speak)', 'share (the )?(pricing|details|brochure|proposal)', 'please call', 'call me'];

    /** @return array{class: string, basis: string} the class and the phrase that decided it ('' when unclear) */
    public static function classify(?string $subject, ?string $text): array
    {
        $body = self::fresh((string) $text);
        $whole = mb_strtolower(trim((string) $subject.' '.$body));
        if (trim($whole) === '') {
            return ['class' => self::UNCLEAR, 'basis' => ''];
        }
        if ($hit = self::first(self::AUTO_PATTERNS, $whole)) {
            return ['class' => self::AUTO, 'basis' => $hit];
        }
        if ($hit = self::first(self::OPTOUT_PATTERNS, $body === '' ? $whole : mb_strtolower($body))) {
            return ['class' => self::OPTOUT, 'basis' => $hit];
        }
        $reply = mb_strtolower($body === '' ? $whole : $body);
        $neg = self::first(self::NEGATIVE_PATTERNS, $reply);
        $pos = self::first(self::POSITIVE_PATTERNS, $neg ? self::without($reply, $neg) : $reply);
        if ($neg && $pos) {
            return ['class' => self::UNCLEAR, 'basis' => "mixed: {$neg} / {$pos}"];
        }
        if ($neg) {
            return ['class' => self::NEGATIVE, 'basis' => $neg];
        }
        if ($pos) {
            return ['class' => self::POSITIVE, 'basis' => $pos];
        }

        return ['class' => self::UNCLEAR, 'basis' => ''];
    }

    /** The new words of a reply, without quoted lines or the quoted original below an "On ... wrote:" line. */
    private static function fresh(string $text): string
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(on .{5,200} wrote:?|-{2,}\s*original message|from:\s.+@)/i', $line)) {
                break;
            }
            if (preg_match('/^\s*>/', $line)) {
                continue;
            }
            $out[] = $line;
        }

        return trim(implode("\n", $out));
    }

    /** @param list<string> $patterns */
    private static function first(array $patterns, string $haystack): ?string
    {
        foreach ($patterns as $p) {
            if (preg_match('/(?<![a-z])('.$p.')(?![a-z])/u', $haystack, $m)) {
                return mb_substr($m[1], 0, 60);
            }
        }

        return null;
    }

    /** "not interested" must not also count as the positive word "interested". */
    private static function without(string $haystack, string $phrase): string
    {
        return str_replace($phrase, ' ', $haystack);
    }
}
