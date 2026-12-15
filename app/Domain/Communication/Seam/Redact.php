<?php

namespace App\Domain\Communication\Seam;

/**
 * Text that comes back from a provider (a gateway's reply, an SMTP error, Meta's error object) may repeat the address, the number or even the key it was sent. Before it
 * is stored in the ledger or shown to anyone it loses all three. Pure.
 */
final class Redact
{
    public static function text(?string $text, int $max = 255): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+/', '<address>', $text) ?? $text;
        $text = preg_replace('/\+?\d[\d\s\-]{7,}\d/', '<number>', $text) ?? $text;
        $text = preg_replace('/\b(api[_-]?key|apikey|token|access_token|password|pwd|secret|authorization)\b\s*[=:]\s*\S+/i', '$1=<hidden>', $text) ?? $text;
        $text = preg_replace('/\bBearer\s+\S+/i', 'Bearer <hidden>', $text) ?? $text;

        return mb_substr(trim($text), 0, $max);
    }
}
