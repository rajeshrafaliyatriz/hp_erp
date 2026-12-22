<?php

namespace App\Domain\Audit\Legacy;

use App\Domain\Audit\LabelRegistry;

/**
 * WHAT AN OLD-TRAIL ENTRY SHOWS IN THE DRAWER: the old log's own words, as one note named "Old log entry".
 *
 * It is a NOTE, never a before/after table: the old trails did not store values the way the audit log does (a classified, labelled before and after), and some of them cut the
 * value short. So the entry's `changes` list stays empty and the old text is shown as text. One protection: a change record that names a protected field (a password, pay, a bank
 * or government number, an e-mail, a phone number: the lists in config('audit.classify')) is shown without its values, exactly as the new audit log would hide them.
 */
final class LegacyNote
{
    public const LABEL = 'Old log entry';

    /** The action in words: "competency.created_competency" is "Created competency" (the part before the first dot only names the module). */
    public static function label(string $type): string
    {
        return LabelRegistry::humanize(explode('.', $type, 2)[1] ?? $type);
    }

    /** @return string the old description, then (when the old row kept one) a plain-text rendering of its change record */
    public static function render(?string $detail): string
    {
        $row = json_decode((string) $detail, true);

        if (! is_array($row)) {
            return self::cap(trim((string) $detail));
        }

        $text = trim((string) ($row['description'] ?? ''));
        $changes = $row['changes'] ?? null;

        if (is_string($changes) && trim($changes) !== '') {
            $text .= ($text === '' ? '' : "\n") . self::changeRecord($changes);
        }

        return self::cap($text);
    }

    private static function changeRecord(string $raw): string
    {
        $parsed = json_decode($raw, true);

        if (is_array($parsed) && $parsed !== [] && ! array_filter($parsed, fn ($c) => ! is_array($c))) {
            $parts = [];

            foreach ($parsed as $change) {
                $name = trim((string) ($change['label'] ?? $change['field'] ?? ''));
                $name = $name !== '' ? $name : 'A field';
                $protected = self::isProtected((string) ($change['field'] ?? '')) || self::isProtected($name);
                $parts[] = $protected
                    ? $name . ': changed (value hidden)'
                    : $name . ': ' . self::scalar($change['old'] ?? null) . ' to ' . self::scalar($change['new'] ?? null);
            }

            return 'The old log also kept this change record: ' . implode('; ', $parts) . '.';
        }

        if (self::isProtected($raw)) {
            return 'The old log also kept a change record that names a protected field; it is not shown.';
        }

        return 'The old log also kept this change record, cut short by the old log: ' . $raw;
    }

    private static function scalar(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '(empty)';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Does this name (or a stretch of raw text) contain a word the audit log never stores or always hides? */
    public static function isProtected(string $text): bool
    {
        $text = mb_strtolower($text);

        if ($text === '') {
            return false;
        }

        foreach ((array) config('audit.classify', []) as $words) {
            foreach ((array) $words as $word) {
                if ($word !== '' && str_contains($text, (string) $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function cap(string $text): string
    {
        $max = (int) config('audit_legacy.note_max_chars', 4000);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }
}
