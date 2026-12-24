<?php

namespace App\Domain\OrgProfile;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoResolver;
use App\Domain\Signals\Locations\LocationCatalog;

/**
 * The geo master's answers for the address parser. It asks `GeoResolver` - the one place that decides what a place name means, so a lead, a signal and an organisation can never
 * read the same words two ways - and gives back only what the master itself named.
 */
final class GeoAddressPlaces implements AddressPlaces
{
    private ?GeoResolver $resolver = null;

    public function ready(): bool
    {
        return GeoCatalog::ready();
    }

    public function country(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : (LocationCatalog::shared()->country($text)['code'] ?? null);
    }

    public function state(string $text, string $country): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        return $this->resolver()->resolve(['country' => $country, 'state' => $text])->stateName;
    }

    public function city(string $text, string $state, string $country): ?string
    {
        if (trim($text) === '' || trim($state) === '') {
            return null;
        }

        return $this->resolver()->resolve(['country' => $country, 'state' => $state, 'city' => $text])->cityName;
    }

    private function resolver(): GeoResolver
    {
        return $this->resolver ??= new GeoResolver(GeoCatalog::shared());
    }
}
