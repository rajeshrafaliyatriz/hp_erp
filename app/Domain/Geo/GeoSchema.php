<?php

namespace App\Domain\Geo;

/**
 * Where each kind of record keeps its place, in ONE table of facts: the migrations, the writer, the filter, the backfill and the tests all read this and nothing else,
 * so a column can never be named differently in two places.
 *
 *   country   ISO country code (char 2), NULL on the two CRM address blocks that already say the country in words
 *   state     geo_states.id         city   geo_cities.id         source   how the place was found (GeoPlace::SOURCES)
 *   text_*    the columns that already hold the place as words; they stay (display, old screens, matching text for the backfill)
 *   width     how many characters those text columns hold (live truncates silently, so GeoWriter cuts the words itself)
 *
 * Zone is NOT stored anywhere: it is geo_states.zone_id, so it cannot drift from the state.
 */
final class GeoSchema
{
    /** @var array<string, array<string, mixed>> */
    public const ENTITIES = [
        'signal' => [
            'table' => 'g2g_company_opportunities', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => [],
        ],
        'company' => [
            'table' => 'g2g_companies', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => ['postal_code' => 'VARCHAR(12) NULL', 'address_line' => 'VARCHAR(255) NULL'],
            'text_state' => 'state', 'text_location' => 'location', 'width' => 100,
        ],
        'signal_contact' => [
            'table' => 'g2g_signal_contacts', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => [],
            'text_location' => 'location',
        ],
        'gtm_account' => [
            'table' => 'gtm_accounts', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => [],
            'text_location' => 'location',
        ],
        'lead' => [
            'table' => 'crm_leads', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => [],
            'text_country' => 'country', 'text_state' => 'state', 'text_city' => 'city', 'text_postal' => 'postal_code', 'width' => 191,
        ],
        'organization' => [
            'table' => 'crm_organizations', 'country' => null, 'state' => 'billing_state_id', 'city' => 'billing_city_id', 'source' => 'geo_source',
            'extra' => [],
            'text_country' => 'billing_country', 'text_state' => 'billing_state', 'text_city' => 'billing_city', 'text_postal' => 'billing_code', 'width' => 50,
        ],
        'contact' => [
            'table' => 'crm_contacts', 'country' => null, 'state' => 'mailing_state_id', 'city' => 'mailing_city_id', 'source' => 'geo_source',
            'extra' => [],
            'text_country' => 'mailing_country', 'text_state' => 'mailing_state', 'text_city' => 'mailing_city', 'text_postal' => 'mailing_code', 'width' => 50,
        ],
        'opportunity' => [
            'table' => 'crm_opportunities', 'country' => 'country_code', 'state' => 'state_id', 'city' => 'city_id', 'source' => 'geo_source',
            'extra' => [],
        ],
    ];

    /** @return list<string> */
    public static function entities(): array
    {
        return array_keys(self::ENTITIES);
    }

    /** @return array<string, mixed> */
    public static function of(string $entity): array
    {
        if (! isset(self::ENTITIES[$entity])) {
            throw new \InvalidArgumentException("Unknown geo entity '{$entity}'.");
        }

        return self::ENTITIES[$entity];
    }

    public static function table(string $entity): string
    {
        return (string) self::of($entity)['table'];
    }

    /**
     * The entity that owns a table, or null (the filter and the backfill are given a table name).
     */
    public static function entityOfTable(string $table): ?string
    {
        foreach (self::ENTITIES as $entity => $def) {
            if ($def['table'] === $table) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * Column name => MariaDB definition, for the migration (the order they are added in).
     *
     * @return array<string, string>
     */
    public static function definitions(string $entity): array
    {
        $def = self::of($entity);
        $out = [];
        if ($def['country'] !== null) {
            $out[$def['country']] = 'CHAR(2) NULL';
        }
        $out[$def['state']] = 'INT UNSIGNED NULL';
        $out[$def['city']] = 'INT UNSIGNED NULL';
        $out[$def['source']] = 'VARCHAR(12) NULL';
        foreach ($def['extra'] as $column => $definition) {
            $out[$column] = $definition;
        }

        return $out;
    }

    /** The columns that get an index (state and city: they are what lists filter on). @return list<string> */
    public static function indexed(string $entity): array
    {
        $def = self::of($entity);

        return [$def['state'], $def['city']];
    }
}
