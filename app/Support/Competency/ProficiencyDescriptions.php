<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;

/**
 * "WHAT LEVEL 3 LOOKS LIKE", PER COMPETENCY - the pure rules and the readers (FO7, 7 Dec 2026; owner points 6 and 19; gap GAP4 "two raters give a different 3").
 *
 * Everything lives in `competency_proficiency_levels` (one row per competency and level 1-5, sparse: a level nobody described has no row). The controller wrote and read that table
 * before; nothing showed it where people rate. This class holds what the screens now depend on, so that one rule has one implementation:
 *
 *  - THE LIMIT. A description is at most LIMIT characters (counted as characters, not bytes: 500 accented letters are 500). Live MariaDB is not strict and would cut a longer text
 *    silently, and a text cut in the middle of a sentence reads as the author's own words - so a longer one is REFUSED with a sentence that names the level. The check runs before
 *    anything is written, so a refused request writes nothing at all (not even its valid half).
 *  - THE SCALE. `scale()` is the one reader of a competency's five levels (authored text, the organisation's generic wording it would inherit, and whether it is authored).
 *  - THE BATCH. `forCompetencies()` answers the authored descriptions of many competencies in ONE query, for the rating screens (never one call per row). It returns authored text
 *    ONLY - never the organisation's generic wording - and only for the caller's own organisation: the competency row is joined, so another organisation's id returns nothing.
 *
 * The skill-era tables (`s_proficiency_levels` rows with a skill, `s_proficiency_knowledge` and the like, `hpbrain_capability_proficiency`) are NOT competency descriptions and are never
 * read here; the only table of `s_proficiency_levels` this reads is the organisation's generic scale (`skill_id IS NULL`), as `levels()` always did.
 */
final class ProficiencyDescriptions
{
    /** The longest description kept for one level, in characters. */
    public const LIMIT = 500;

    /** The most competencies one batch read answers. */
    public const BATCH_MAX = 200;

    /**
     * The sentence for the first level whose description is over the limit; null when every one fits. $levels is the request's `levels` array as sent.
     *
     * @param  mixed  $levels
     */
    public static function tooLong($levels): ?string
    {
        if (!is_array($levels)) {
            return null;
        }

        foreach ($levels as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text = $row['descriptor'] ?? null;
            if (!is_string($text)) {
                continue;
            }
            $length = mb_strlen(trim($text));
            if ($length > self::LIMIT) {
                return self::refusal((int) ($row['level'] ?? 0), $length);
            }
        }

        return null;
    }

    public static function refusal(int $level, int $length): string
    {
        return 'Level ' . $level . ': the description is ' . $length . ' characters and the limit is ' . self::LIMIT
            . '. Shorten it and save again; nothing was saved.';
    }

    /**
     * A competency's five levels, always five rows: what it says, what it would inherit, and whether it says anything of its own.
     *
     * The organisation's generic wording is the scale with no skill (`skill_id IS NULL`), the level number in `proficiency_type`; a NULL tenant is accepted beside the organisation's
     * own because the platform ships a default scale that predates per-organisation ones.
     *
     * @return list<array{level:int, descriptor:?string, indicators:?string, default_descriptor:?string, is_authored:bool}>
     */
    public static function scale(int $competencyId, int $subInstituteId): array
    {
        $authored = DB::table('competency_proficiency_levels')
            ->where('competency_id', $competencyId)
            ->get(['level', 'descriptor', 'indicators'])
            ->keyBy(fn ($r) => (int) $r->level);

        $defaults = DB::table('s_proficiency_levels')
            ->whereNull('skill_id')
            ->where(function ($q) use ($subInstituteId) {
                $q->where('sub_institute_id', $subInstituteId)->orWhereNull('sub_institute_id');
            })
            ->orderBy('id')
            ->get(['proficiency_type', 'description'])
            ->keyBy(fn ($r) => (int) $r->proficiency_type);

        $levels = [];
        foreach (range(1, 5) as $level) {
            $own = $authored->get($level);
            $levels[] = [
                'level'              => $level,
                'descriptor'         => $own->descriptor ?? null,
                'indicators'         => $own->indicators ?? null,
                'default_descriptor' => $defaults[$level]->description ?? null,
                'is_authored'        => $own !== null,
            ];
        }

        return $levels;
    }

    /**
     * The proficiency block of the competency drawer (`GET .../detail`).
     *
     * It used to show an authored level's `descriptor` as the NAME and its `indicators` as the description, so a text typed as "what level 3 looks like" appeared as a bold heading
     * with "No description." under it. Now the text is the description; the NAME is left null for the screen to fill with the organisation's word for the level (QF18). Always five
     * levels - the hidden sixth stays in the data - and a level nobody described shows the organisation's wording, marked `is_authored: false`.
     *
     * @return array{scale_label:string, scope:string, levels:list<array<string,mixed>>}
     */
    public static function drawer(int $competencyId, int $subInstituteId): array
    {
        $scale = self::scale($competencyId, $subInstituteId);
        $any   = false;
        $rows  = [];

        foreach ($scale as $row) {
            $any    = $any || $row['is_authored'];
            $rows[] = [
                'level'       => $row['level'],
                'label'       => 'Level ' . $row['level'],
                'name'        => null,
                'description' => $row['is_authored'] ? ($row['descriptor'] ?? $row['indicators']) : $row['default_descriptor'],
                'is_authored' => $row['is_authored'],
            ];
        }

        return [
            // Named honestly: a competency with no levels of its own is shown the organisation's default scale, and the scope says which of the two the reader is looking at.
            'scale_label' => $any ? 'Competency scale' : 'Organisation default scale',
            'scope'       => $any ? 'competency' : 'organisation',
            'levels'      => $rows,
        ];
    }

    /**
     * The competency ids asked for, from a comma list ("4,5,6") or an array: whole numbers above zero, each once, anything else dropped.
     *
     * @param  mixed  $raw
     * @return list<int>
     */
    public static function parseIds($raw): array
    {
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids   = [];
        foreach ($parts as $part) {
            $part = is_scalar($part) ? trim((string) $part) : '';
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Authored descriptions of many competencies of ONE organisation, in one query: [competency id => [level => text]].
     *
     * Only a level that has text of its own appears (an indicators-only row is not a description), only levels 1-5, and a competency of another organisation or a retired one is absent
     * because the competency row is joined and filtered - the organisation comes from the caller's token, never from the ids.
     *
     * @param  list<int>  $ids
     * @return array<int, array<int, string>>
     */
    public static function forCompetencies(array $ids, int $subInstituteId): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('competency_proficiency_levels as l')
            ->join('competency as c', 'c.id', '=', 'l.competency_id')
            ->where('c.sub_institute_id', $subInstituteId)
            ->whereNull('c.deleted_at')
            ->whereIn('l.competency_id', $ids)
            ->whereBetween('l.level', [1, 5])
            ->whereNotNull('l.descriptor')
            ->orderBy('l.competency_id')
            ->orderBy('l.level')
            ->get(['l.competency_id', 'l.level', 'l.descriptor']);

        $out = [];
        foreach ($rows as $row) {
            if (trim((string) $row->descriptor) === '') {
                continue;
            }
            $out[(int) $row->competency_id][(int) $row->level] = (string) $row->descriptor;
        }

        return $out;
    }

    /**
     * What an audit row says changed, level by level, between two reads of `scale()`; empty when nothing changed.
     *
     * Each text is clipped for the feed (the whole text is in the table); only levels the request carried are compared.
     *
     * @param  list<array<string,mixed>>  $before
     * @param  list<array<string,mixed>>  $after
     * @param  list<int>  $levels
     * @return list<string>
     */
    public static function changes(array $before, array $after, array $levels): array
    {
        $clip = fn (?string $s) => $s === null || $s === '' ? '(empty)' : '"' . (mb_strlen($s) > 300 ? mb_substr($s, 0, 300) . '...' : $s) . '"';
        $out  = [];

        foreach ($levels as $level) {
            foreach ([['descriptor', 'description'], ['indicators', 'signs']] as [$key, $label]) {
                $was = $before[$level - 1][$key] ?? null;
                $now = $after[$level - 1][$key] ?? null;
                if ((string) $was !== (string) $now) {
                    $out[] = 'Level ' . $level . ' ' . $label . ': ' . $clip($was) . ' -> ' . $clip($now);
                }
            }
        }

        return $out;
    }
}
