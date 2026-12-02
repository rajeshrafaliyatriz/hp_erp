<?php

namespace App\Domain\Geo;

use Illuminate\Support\Facades\DB;

/**
 * Fills the place ids of rows that already exist (geo:backfill). Only where the match is certain, only into NULL ids, and the words are never touched except to fill an empty one:
 *
 *   - a record whose parent has a place takes the parent's (signal / signal contact / outreach account <- its company, opportunity <- its organisation, else the signal it came from),
 *   - otherwise the place words the record already holds are resolved by GeoResolver (same rules as everywhere: a city alone is never guessed),
 *   - a record with no state and no city after that stays exactly as it was (Not recorded in the filters), and its words are listed so a person can see what could not be matched.
 *
 * A dry run (apply = false) reads and counts, writes nothing. The written ids are returned so the command can save them: that list is the before-image (the columns were NULL, so
 * undo() puts the ids, the country code and the source back to NULL on exactly those rows, and only while they still say `backfill`; the words a backfill filled into an EMPTY text column
 * are real place names and stay).
 */
final class GeoBackfiller
{
    /** Entities in the order they must be filled (a parent before its children). */
    public const ORDER = ['company', 'signal_contact', 'gtm_account', 'signal', 'lead', 'organization', 'contact', 'opportunity'];

    /** child entity => [parent entity, the child's column that points at the parent] */
    private const PARENT = [
        'signal' => ['company', 'company_id'],
        'signal_contact' => ['company', 'company_id'],
        'gtm_account' => ['company', 'company_id'],
        'opportunity' => ['organization', 'organization_id'],
    ];

    /** The signals flow's own default: text written by research is read as Indian unless it names another country. */
    private const DEFAULT_COUNTRY = ['company' => 'IN', 'signal_contact' => 'IN', 'gtm_account' => 'IN'];

    public function __construct(private readonly GeoResolver $resolver)
    {
    }

    /**
     * @param  list<string>  $entities
     * @return array<string, array<string, mixed>>
     */
    public function run(array $entities, bool $apply, ?int $limit = null): array
    {
        $report = [];
        foreach (self::ORDER as $entity) {
            if (! in_array($entity, $entities, true)) {
                continue;
            }
            $report[$entity] = $this->entity($entity, $apply, $limit);
        }

        return $report;
    }

    /** @return array<string, mixed> */
    private function entity(string $entity, bool $apply, ?int $limit): array
    {
        $table = GeoSchema::table($entity);
        $out = ['table' => $table, 'ready' => GeoWriter::ready($entity), 'checked' => 0, 'from_parent' => 0, 'matched_city' => 0, 'matched_state' => 0, 'unmatched' => 0, 'no_text' => 0, 'written' => 0,
            'samples' => [], 'ids' => []];
        if (! $out['ready'] || ! GeoCatalog::ready()) {
            return $out;
        }
        $cols = GeoWriter::columns($entity);
        $def = GeoSchema::of($entity);
        $seen = [];
        $remaining = $limit;

        DB::table($table)->whereNull($cols['state'])->whereNull($cols['city'])->chunkById(500, function ($rows) use ($entity, $apply, $def, $cols, $table, &$out, &$seen, &$remaining) {
            foreach ($rows as $row) {
                if ($remaining !== null && $remaining-- <= 0) {
                    return false;
                }
                $out['checked']++;
                $place = $this->parentPlace($entity, $row);
                if ($place !== null) {
                    $out['from_parent']++;
                } else {
                    $hints = $this->hints($def, $row);
                    if ($hints === []) {
                        $out['no_text']++;
                        continue;
                    }
                    $place = $this->resolver->resolve($hints + ['source' => 'backfill'], self::DEFAULT_COUNTRY[$entity] ?? null);
                    if ($place->isEmpty()) {
                        $out['unmatched']++;
                        $text = implode(' | ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($hints), $hints));
                        $seen[$text] = ($seen[$text] ?? 0) + 1;
                        continue;
                    }
                    $out[$place->hasCity() ? 'matched_city' : 'matched_state']++;
                }
                $attrs = GeoWriter::attributes($entity, $place->withSource('backfill'), $row);
                if ($attrs === [] || ! isset($attrs[$cols['state']])) {
                    continue;
                }
                if ($apply) {
                    $done = DB::table($table)->where('id', $row->id)->whereNull($cols['state'])->whereNull($cols['city'])->update($attrs);
                    $out['written'] += $done;
                    if ($done > 0) {
                        $out['ids'][] = (int) $row->id;
                    }
                } else {
                    $out['written']++;   // what an apply would write
                }
            }

            return true;
        });
        arsort($seen);
        foreach (array_slice($seen, 0, 20, true) as $text => $n) {
            $out['samples'][] = ['text' => $text, 'rows' => $n];
        }

        return $out;
    }

    /** The place of this record's parent, when the parent has one. */
    private function parentPlace(string $entity, object $row): ?GeoPlace
    {
        if (! isset(self::PARENT[$entity])) {
            return null;
        }
        [$parent, $column] = self::PARENT[$entity];
        $candidates = [[$parent, $row->{$column} ?? null]];
        if ($entity === 'opportunity') {
            $candidates[] = ['signal', $row->source_company_opportunity_id ?? null];   // no organisation place: the signal it came from
        }
        foreach ($candidates as [$parentEntity, $id]) {
            if ($id === null || ! GeoWriter::ready($parentEntity)) {
                continue;
            }
            $parentRow = DB::table(GeoSchema::table($parentEntity))->where('id', $id)->first();
            if ($parentRow === null) {
                continue;
            }
            $place = GeoWriter::placeOf($parentEntity, $parentRow);
            if (! $place->isEmpty()) {
                return $place;
            }
        }

        return null;
    }

    /**
     * The words this record already holds about where it is, keyed the way GeoResolver reads them. Empty when it holds none.
     *
     * @param  array<string, mixed>  $def
     * @return array<string, string>
     */
    private function hints(array $def, object $row): array
    {
        $hints = [];
        foreach (['text_country' => 'country', 'text_state' => 'state', 'text_city' => 'city', 'text_postal' => 'postal', 'text_location' => 'location'] as $key => $hint) {
            $column = $def[$key] ?? null;
            $value = $column !== null && isset($row->{$column}) ? trim((string) $row->{$column}) : '';
            if ($value !== '') {
                $hints[$hint] = $value;
            }
        }

        return array_keys($hints) === ['postal'] ? [] : $hints;   // a PIN alone decides nothing, so a row with only a PIN has nothing to match
    }

    /**
     * Puts back what a saved apply wrote: sets the place columns of exactly those rows to NULL, and only where the row still says it was filled by a backfill.
     *
     * @param  array<string, array<string, mixed>>  $saved  the `ids` of each entity as geo:backfill saved them
     * @return array<string, int> rows undone per entity
     */
    public function undo(array $saved): array
    {
        $out = [];
        foreach ($saved as $entity => $info) {
            if (! isset(GeoSchema::ENTITIES[$entity]) || ! GeoWriter::ready($entity)) {
                continue;
            }
            $cols = GeoWriter::columns($entity);
            $null = array_filter([$cols['state'] ?? null, $cols['city'] ?? null, $cols['source'] ?? null, $cols['country'] ?? null]);
            $out[$entity] = 0;
            foreach (array_chunk((array) ($info['ids'] ?? []), 500) as $chunk) {
                $out[$entity] += DB::table(GeoSchema::table($entity))->whereIn('id', $chunk)->where($cols['source'], 'backfill')->update(array_fill_keys($null, null));
            }
        }

        return $out;
    }
}
