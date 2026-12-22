<?php

namespace Tests\Support;

use App\Domain\Geo\GeoCatalog;
use App\Domain\Geo\GeoColumnsMigration;
use App\Domain\Geo\GeoSchema;
use App\Domain\Geo\GeoWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database the CRM place tests (GEO-CONTRACT, T2) run on: the pipeline world (users and their rights, the REAL crm_organizations / crm_contacts / crm_opportunities tables, a hand-built
 * crm_leads with the lead columns the CRM reads, the signals tables and the GTM tables) plus the signal people table, plus the geography of tests/Fixtures/geo, plus - made by the REAL
 * column migration - the place columns on every table the chain touches.
 *
 * A test class that uses this trait also uses BuildsFactsWorld, BuildsLeadsWorld, BuildsPipelineWorld and BuildsGeoWorld (call buildCrmGeoWorld() in setUp()). The trait leaves the geo
 * caches clean at the end of every test (they are per application since 1 Dec, but a test that drops columns must say so).
 */
trait BuildsCrmGeoWorld
{
    /** Every table of the chain that carries a place. @var list<string> */
    private array $placeEntities = ['signal', 'company', 'signal_contact', 'gtm_account', 'lead', 'organization', 'contact', 'opportunity'];

    protected function buildCrmGeoWorld(bool $withColumns = true): void
    {
        $this->buildPipelineWorld();
        foreach ([
            '2026_12_27_090100_add_source_signal_to_crm_opportunities', '2026_12_26_100000_add_primary_and_role_to_crm_contacts',
            '2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        $this->buildGeoWorld();
        if ($withColumns) {
            $this->addPlaceColumns();
        }
    }

    /** The place columns, from the real migration body, on these tables (all eight by default). @param list<string>|null $entities */
    protected function addPlaceColumns(?array $entities = null): void
    {
        foreach ($entities ?? $this->placeEntities as $entity) {
            GeoColumnsMigration::up($entity);
        }
        GeoWriter::flush();
    }

    /** A host that has not run the database step for these tables: the place columns are taken off again. @param list<string>|null $entities */
    protected function dropPlaceColumns(?array $entities = null): void
    {
        foreach ($entities ?? $this->placeEntities as $entity) {
            GeoColumnsMigration::down($entity);
        }
        GeoWriter::flush();
    }

    /** A host that has not even created the geography tables. */
    protected function dropGeography(): void
    {
        foreach (['geo_aliases', 'geo_cities', 'geo_states', 'geo_zones'] as $table) {
            Schema::dropIfExists($table);
        }
        GeoCatalog::flush();
        GeoWriter::flush();
    }

    /** The state and city ids of a place of the fixture, as the columns of an entity name them. @return array<string, int|null> */
    protected function placeOf(string $entity, string $stateCode, ?string $city = null): array
    {
        $def = GeoSchema::of($entity);

        return [$def['state'] => $this->stateId($stateCode), $def['city'] => $city !== null ? $this->cityId($city, $stateCode) : null];
    }

    /** The two ids a row of an entity holds, in the same shape as placeOf(). @return array<string, int|null> */
    protected function idsOf(string $entity, int $id): array
    {
        $def = GeoSchema::of($entity);
        $row = DB::table($def['table'])->where('id', $id)->first();

        return [$def['state'] => $row->{$def['state']} !== null ? (int) $row->{$def['state']} : null, $def['city'] => $row->{$def['city']} !== null ? (int) $row->{$def['city']} : null];
    }

    /** A user who may view, add and edit on the four CRM screens and on the Signals screen. @return array{id: int, h: array<string, string>} */
    protected function crmUser(int $tenant = self::T): array
    {
        $all = ['view', 'add', 'edit', 'delete'];

        return $this->user([self::LEADS_LINK => $all, self::ORGS_LINK => $all, self::CONTACTS_LINK => $all, self::OPPS_LINK => $all, self::SIGNALS_LINK => $all], $tenant);
    }
}
