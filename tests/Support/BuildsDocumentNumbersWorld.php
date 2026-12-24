<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\DocumentNumbersArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DocumentNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables Master Setup > Document numbers runs on (the in-memory sqlite database), every one from its REAL migration file: the three document tables with the unique index on the number
 * ALONE they were made with, the counter's table and the policy table. `widenDocumentIndexes` then runs the new migration, which turns the three indexes into "organisation + number"
 * (call `buildDocumentNumbersWorld(false)` to stay on the old, global indexes: the state of a host the migration has not reached).
 *
 * The organisations under test are sentinels (`DOC_T`, `DOC_T2`); a document is one row with just the columns the three tables need to exist.
 */
trait BuildsDocumentNumbersWorld
{
    protected const DOC_T = 7801;

    protected const DOC_T2 = 7802;

    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const DOC_LONG_AGO = '2020-01-01';

    protected function buildDocumentNumbersWorld(bool $perOrganisation = true): void
    {
        // the real migrations of the three document tables point at these (sqlite keeps the foreign keys): a world that already holds the real ones keeps them
        foreach (['crm_organizations', 'crm_contacts', 'crm_opportunities'] as $parent) {
            if (! Schema::hasTable($parent)) {
                Schema::create($parent, fn ($t) => $t->id());
            }
        }

        foreach ([
            '2026_11_24_080700_create_crm_quotes_table',
            '2026_11_24_082400_create_crm_sales_orders_table',
            '2026_11_24_082800_create_crm_invoices_table',
            '2026_12_11_100000_create_g2g_number_sequences_table',
            '2027_01_22_100000_create_g2g_ms_policy_version_table',
        ] as $migration) {
            // a world that already holds one of them (the facts and leads world holds the quotes table) keeps its own
            if (preg_match('/create_(crm_[a-z_]+?|g2g_[a-z_]+?)(?:_table)?$/', $migration, $m) === 1 && Schema::hasTable($m[1])) {
                continue;
            }
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        if ($perOrganisation) {
            $this->widenDocumentIndexes();
        }
    }

    /** The new migration, from its real file: the three number indexes become "organisation + number". */
    protected function widenDocumentIndexes(): void
    {
        (require base_path('database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php'))->up();
    }

    /**
     * Save a numbering policy for an organisation exactly as the screen would: cleaned by the area itself, so only values a person could really save are ever used, and in force from long ago.
     * Replaces whatever version the test saved before (the test's own reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveNumbering(int $tenant, array $payload): array
    {
        $clean = (new DocumentNumbersArea())->normalise($tenant, $payload);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', DocumentNumbers::AREA)->delete();
        (new PolicyStore())->append($tenant, DocumentNumbers::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::DOC_LONG_AGO, self::DOC_LONG_AGO, null, 1);

        return $clean;
    }

    /** One row of a document table, with the number it is given. @param array<string, mixed> $over */
    protected function document(string $type, int $tenant, string $number, array $over = []): int
    {
        $meta = DocumentNumbers::TYPES[$type];

        return (int) DB::table($meta['table'])->insertGetId($over + [$meta['column'] => $number, 'subject' => 'A document', 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The numbers of one organisation's documents of a type, oldest first. @return list<string> */
    protected function numbersOf(string $type, int $tenant): array
    {
        $meta = DocumentNumbers::TYPES[$type];

        return DB::table($meta['table'])->where('sub_institute_id', $tenant)->orderBy('id')->pluck($meta['column'])->map(fn ($n) => (string) $n)->all();
    }

    /** The next value of a counter row, or null when the key has none. */
    protected function counterOf(string $key): ?int
    {
        $value = DB::table('g2g_number_sequences')->where('seq_key', $key)->value('next_value');

        return $value === null ? null : (int) $value;
    }
}
