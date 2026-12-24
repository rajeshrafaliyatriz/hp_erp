<?php

namespace App\Domain\OrgProfile;

/**
 * What the registered-address parser needs to know about places, and nothing more: three questions about a piece of text. The parser is pure (no database, no files) because
 * it only asks here; `GeoAddressPlaces` answers from the geo master in production and a test answers from a plain array.
 *
 * Every answer is "the place this text names, spelled the way the master spells it", or null. Nothing is guessed: a text the master does not know is null.
 */
interface AddressPlaces
{
    /** Can places be checked at all? False when the geo tables are not on this host yet: the parser then keeps the whole text in the first line. */
    public function ready(): bool;

    /** The ISO 3166 two-letter code of the country the text names (its name or its code), or null. */
    public function country(string $text): ?string;

    /** The state or province the text names inside that country (its name, another spelling, or its short code), or null. */
    public function state(string $text, string $country): ?string;

    /** The city the text names inside that state of that country, or null. */
    public function city(string $text, string $state, string $country): ?string;
}
