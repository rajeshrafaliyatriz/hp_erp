<?php

namespace App\Domain\Geo;

/**
 * One resolved place: the ids that go into the columns, the names that go into the text columns, and HOW it was found.
 *
 *   source  selected  a person picked it in a picker (or an id was passed)     evidence  an AI/ingestion step found it in the source text
 *           alias     matched through another spelling (Bangalore > Bengaluru)  text      matched by name in free text
 *           backfill  filled later by geo:backfill                              manual    typed by a person, kept as written
 *
 * Immutable. A place with neither a state nor a city is "empty": it may still carry a country (India by default) and a postal code.
 */
final class GeoPlace
{
    public const SOURCES = ['selected', 'evidence', 'alias', 'text', 'backfill', 'manual'];

    public function __construct(
        public readonly ?string $countryCode = null,
        public readonly ?int $stateId = null,
        public readonly ?int $cityId = null,
        public readonly ?string $stateName = null,
        public readonly ?string $cityName = null,
        public readonly ?string $postalCode = null,
        public readonly ?string $source = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    public function hasState(): bool
    {
        return $this->stateId !== null;
    }

    public function hasCity(): bool
    {
        return $this->cityId !== null;
    }

    /** No state and no city: nothing the filters can use. */
    public function isEmpty(): bool
    {
        return $this->stateId === null && $this->cityId === null;
    }

    public function withSource(string $source): self
    {
        return new self($this->countryCode, $this->stateId, $this->cityId, $this->stateName, $this->cityName, $this->postalCode, $source);
    }

    /** "Ahmedabad, Gujarat", "Gujarat", or "" when empty. */
    public function label(): string
    {
        return implode(', ', array_filter([$this->cityName, $this->stateName], fn ($v) => $v !== null && $v !== ''));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['country_code' => $this->countryCode, 'state_id' => $this->stateId, 'city_id' => $this->cityId, 'state' => $this->stateName, 'city' => $this->cityName,
            'postal_code' => $this->postalCode, 'source' => $this->source];
    }
}
