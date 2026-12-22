<?php

namespace App\Domain\Geo;

use Illuminate\Support\Str;

/**
 * The one way a place name becomes a matching key: lower case, accents gone, "&" read as "and", every run of punctuation or spaces one space.
 * "Jammu & Kashmir", "Jammu and Kashmir" and "jammu  and  kashmir" are one key. The stored name_key of every state, city and alias and the text a
 * person typed always go through THIS function, so they can only differ when the names really differ.
 */
final class GeoKey
{
    public static function of(?string $value): string
    {
        $v = mb_strtolower(Str::ascii(trim((string) $value)));
        $v = str_replace('&', ' and ', $v);
        $v = (string) preg_replace('/[^a-z0-9]+/', ' ', $v);

        return trim((string) preg_replace('/\s+/', ' ', $v));
    }
}
