<?php

namespace App\Domain\Gtm\Outreach;

/**
 * The Cc and Bcc lists of one outreach e-mail (30 Dec 2026, docs/agentic-crm/briefs/OUTREACH-EMAIL-CONTRACT.md). Pure rules: no database, nothing is sent.
 *
 * A copy is the same message to one more address; it is not a recipient of its own, so it counts nothing against the daily cap and writes no message row. The suppression list is still asked
 * about every copied address (OutreachMailer::send), because a copy is still an e-mail to that person.
 */
final class EmailCopies
{
    public const MAX = 10;

    /**
     * Trimmed, lower-cased, no empties and no repeats, in the order given. Anything that is not text is left out (the request validator has already refused it).
     *
     * @param  array<int|string, mixed>  $list
     * @return list<string>
     */
    public static function clean(array $list): array
    {
        $out = [];
        foreach ($list as $value) {
            if (! is_string($value)) {
                continue;
            }
            $address = mb_strtolower(trim($value));
            if ($address !== '' && ! in_array($address, $out, true)) {
                $out[] = $address;
            }
        }

        return $out;
    }

    /**
     * The first thing wrong with these two (already cleaned) lists, in words, or null when they can be used.
     *
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @return array{code: string, message: string}|null
     */
    public static function problem(array $cc, array $bcc): ?array
    {
        foreach (['Cc' => $cc, 'Bcc' => $bcc] as $label => $list) {
            if (count($list) > self::MAX) {
                return ['code' => 'too_many_copies', 'message' => "{$label} can hold up to ".self::MAX.' addresses.'];
            }
            foreach ($list as $address) {
                if (mb_strlen($address) > 191 || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    return ['code' => 'bad_copy_address', 'message' => "\"{$address}\" is not a valid email address."];
                }
            }
        }

        return null;
    }

    /**
     * What one person's message is actually copied to: the person's own address is dropped from both lists, and an address named in both stays in Cc only.
     *
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @return array{cc: list<string>, bcc: list<string>}
     */
    public static function forRecipient(array $cc, array $bcc, string $to): array
    {
        $to = mb_strtolower(trim($to));
        $cc = array_values(array_filter($cc, static fn (string $address) => $address !== $to));
        $bcc = array_values(array_filter($bcc, static fn (string $address) => $address !== $to && ! in_array($address, $cc, true)));

        return ['cc' => $cc, 'bcc' => $bcc];
    }
}
