<?php

use App\Domain\Geo\GeoColumnsMigration;
use Illuminate\Database\Migrations\Migration;

/*
 * The place columns of g2g_companies (1 Dec 2026; Docs/agentic-crm/briefs/GEO-CONTRACT.md): where the record is, as ids into geo_states / geo_cities, plus how it was found.
 * The columns, types and indexes are defined once in App\Domain\Geo\GeoSchema (entity 'company'); this file only runs them. ADDITIVE and guarded: a column or index that is already
 * there is left alone, a missing table does nothing, nothing existing is changed. Existing text columns stay as they are. No foreign key.
 *
 *   php artisan migrate --path=database/migrations/2027_01_01_110000_add_geo_columns_to_g2g_companies.php
 */
return new class extends Migration
{
    public function up(): void
    {
        GeoColumnsMigration::up('company');
    }

    public function down(): void
    {
        GeoColumnsMigration::down('company');
    }
};
