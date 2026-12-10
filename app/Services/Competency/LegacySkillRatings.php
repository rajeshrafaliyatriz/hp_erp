<?php

namespace App\Services\Competency;

use App\Support\Competency\CompetencyArchive;
use Illuminate\Support\Facades\DB;

/**
 * STEP M6 OF THE LEGACY SKILL MIGRATION: the old matrix ratings (`s_skill_matrix`, 169 rows) become ratings of the new model (L1, track L1-B; 7 Dec 2026). The rules; the command is only its mouth.
 *
 * EVERY OLD ROW GETS ONE MAP ROW (`legacy_skill_map`, entity `rating`), migrated or HELD WITH ITS REASON. Nothing is lost: R6 of the reconciliation proves it.
 *
 * WHAT BECOMES A RATING, in the order the rules are tried (the first that fails holds the row):
 *   deleted -> legacy_deleted; no organisation -> no_tenant (recorded under organisation 0, never copied into any); no person -> no_person; a knowledge / ability / attitude / behaviour row -> not_a_skill;
 *   a NULL or blank level -> no_level (UNMEASURED IS NOT ZERO); a word (Basic, Advanced ...) -> level_text; no such person in that organisation -> person_missing; no such skill -> skill_not_in_library;
 *   a skill of ANOTHER organisation -> skill_other_tenant (20 live rows); a deleted skill -> skill_deleted; an archived skill -> skill_archived; the same person and skill again on a newer row -> superseded;
 *   the skill's one-item competency archived / not holding the skill's item -> wrapper_archived / wrapper_shape; not made yet -> wrapper_missing (step M4 makes it; the next run picks the row up);
 *   a rating by that person on that item already there -> newer_rating (as new as the old row or newer) or older_rating. NEITHER IS OVERWRITTEN: an older one is a person's own measurement too, and
 *   changing it needs the owner's word.
 *
 * HOW A RATING IS WRITTEN. ONLY through `RatingWriter::writeItem` (never an insert of ours): source `legacy_matrix` (never 'self' or 'manual', so it can be told apart and taken back), the old row's id as
 * `source_ref_id`, the OLD time as `rated_at` (the engine's staleness rules must see a 2025 rating as a 2025 rating), no assessor. Level 1-5 as it is; 6 becomes 5 with the original in the note and
 * in the map. The writer appends the history row and the graph event, as for every rating; it emits no `competency.rating_changed`, so nobody is sent off to learn anything.
 *
 * NO LEGACY ROW IS CHANGED. TENANT ISOLATION: every read carries the organisation; the person and the skill must belong to it.
 *
 * ROLLBACK takes the ratings of ONE run back, and ONLY through `RatingWriter::clearItem` (the writer's one way to withdraw a rating: this file never deletes from the rating table). The history is
 * append-only, so the import row stays and a withdrawal row joins it: the record of what happened is complete. A rating a person has changed since (its source is no longer `legacy_matrix`) is KEPT.
 *
 * THE RATING TIME. The old row's own time is handed to the writer as `rated_at`. The writer accepts it only after request R1 of the L1-B hand-back is applied (`RatingWriter::ACCEPTS_RATED_AT`):
 * until then step M6 REFUSES to write, because a 2025 rating stamped with today's date would tell the staleness rules something false. The dry run still works and says so.
 */
final class LegacySkillRatings
{
    public const SOURCE = 'legacy_matrix';

    public const LEGACY_TABLE = 's_skill_matrix';

    /** Does the rating writer take a rating's own time? (request R1: the constant `ACCEPTS_RATED_AT` on RatingWriter) */
    public static function writerAcceptsRatedAt(): bool
    {
        return defined(RatingWriter::class . '::ACCEPTS_RATED_AT');
    }

    private const MATRIX_COLUMNS = ['id', 'user_id', 'sub_institute_id', 'type', 'skill_id', 'skill_level', 'created_at', 'updated_at', 'deleted_at'];

    /** Every table and column M4 and M6 read or write (the two new map tables are NOT part of this: a dry run works without them). */
    public static function available(): bool
    {
        return CompetencyTaxonomy::hasColumns(self::LEGACY_TABLE, self::MATRIX_COLUMNS)
            && CompetencyTaxonomy::hasColumns('s_users_skills', ['id', 'title', 'sub_institute_id', 'deleted_at', 'approve_status'])
            && CompetencyTaxonomy::hasColumns('tbluser', ['id', 'sub_institute_id'])
            && CompetencyTaxonomy::hasColumns('competency_kasba_rating', ['id', 'sub_institute_id', 'user_id', 'kasba_item_id', 'rating', 'source', 'source_ref_id', 'note', 'rated_at'])
            && CompetencyTaxonomy::hasColumns('competency_rating_history', ['id', 'sub_institute_id', 'user_id', 'kasba_item_id', 'source', 'source_ref_id'])
            && LegacySkillWrappers::available();
    }

    public static function notAvailableReason(): string
    {
        return 'it needs s_skill_matrix, s_users_skills, tbluser, competency, competency_kasba_item, competency_detail, competency_kasba_rating and competency_rating_history, and one of them is not on this connection';
    }

    // ------------------------------------------------------------------ what each old row would become (SELECT only)

    /**
     * Try the rules that need nothing but the old row, the person and the skill. Returns the verdict per old row id; a row without a reason is a CANDIDATE (its skill needs a wrapper).
     *
     * @return array<int, array{id: int, user: ?int, skill: ?int, rating: ?int, legacy_level: ?string, ts: ?string, reason: ?string}>
     */
    public static function classify(int $tenant): array
    {
        $query = DB::table(self::LEGACY_TABLE)->orderBy('id');
        if ($tenant > 0) {
            $query->where('sub_institute_id', $tenant);
        } else {
            $query->where(function ($q) {
                $q->whereNull('sub_institute_id')->orWhere('sub_institute_id', 0);
            });
        }
        $rows = $query->get(self::MATRIX_COLUMNS);

        $people = [];
        $skills = [];
        if ($tenant > 0) {
            $userIds = $rows->pluck('user_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
            foreach (array_chunk($userIds, 400) as $chunk) {
                foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->pluck('id') as $id) {
                    $people[(int) $id] = true;
                }
            }
            $skillIds = $rows->pluck('skill_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
            foreach (array_chunk($skillIds, 400) as $chunk) {
                foreach (DB::table('s_users_skills')->whereIn('id', $chunk)->get(['id', 'sub_institute_id', 'deleted_at', 'approve_status']) as $skill) {
                    $skills[(int) $skill->id] = $skill;
                }
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $level = LegacySkillResolver::level($row->skill_level);
            $verdict = [
                'id' => $id, 'user' => $row->user_id === null ? null : (int) $row->user_id, 'skill' => $row->skill_id === null ? null : (int) $row->skill_id,
                'rating' => $level['level'], 'legacy_level' => $level['legacy_level'], 'ts' => self::time($row->updated_at ?: $row->created_at), 'reason' => null,
            ];
            $verdict['reason'] = self::firstReason($tenant, $row, $level, $people, $skills);
            $out[$id] = $verdict;
        }

        // the same person and skill on several rows: the newest row stands, the others are superseded
        $winner = [];
        foreach ($out as $id => $v) {
            if ($v['reason'] !== null) {
                continue;
            }
            $key = $v['user'] . '|' . $v['skill'];
            if (! isset($winner[$key]) || strcmp((string) $v['ts'], (string) $out[$winner[$key]]['ts']) >= 0) {
                if (isset($winner[$key])) {
                    $out[$winner[$key]]['reason'] = LegacySkillMap::HELD_SUPERSEDED;
                }
                $winner[$key] = $id;
            } else {
                $out[$id]['reason'] = LegacySkillMap::HELD_SUPERSEDED;
            }
        }

        return $out;
    }

    /**
     * @param  array{level: ?int, legacy_level: ?string, reason: ?string}  $level
     * @param  array<int, bool>  $people
     * @param  array<int, object>  $skills
     */
    private static function firstReason(int $tenant, object $row, array $level, array $people, array $skills): ?string
    {
        if ($row->deleted_at !== null) {
            return LegacySkillMap::HELD_LEGACY_DELETED;
        }
        if ($tenant === 0) {
            return LegacySkillMap::HELD_NO_TENANT;
        }
        if ($row->user_id === null || (int) $row->user_id <= 0) {
            return LegacySkillMap::HELD_NO_PERSON;
        }
        $type = strtolower(trim((string) $row->type));
        if ($type !== '' && $type !== 'skill') {
            return LegacySkillMap::HELD_NOT_A_SKILL;
        }
        if (trim((string) $row->skill_level) === '') {
            return LegacySkillMap::HELD_NO_LEVEL;
        }
        if ($level['reason'] !== null) {
            return $level['reason'];
        }
        if (! isset($people[(int) $row->user_id])) {
            return LegacySkillMap::HELD_PERSON_MISSING;
        }
        $skill = $skills[(int) $row->skill_id] ?? null;
        if ($skill === null) {
            return LegacySkillMap::HELD_SKILL_NOT_IN_LIBRARY;
        }
        if ((int) $skill->sub_institute_id !== $tenant) {
            return LegacySkillMap::HELD_SKILL_OTHER_TENANT;
        }
        if ($skill->deleted_at !== null) {
            return LegacySkillMap::HELD_SKILL_DELETED;
        }
        if (CompetencyArchive::isArchived($skill->approve_status === null ? null : (string) $skill->approve_status)) {
            return LegacySkillMap::HELD_SKILL_ARCHIVED;
        }

        return null;
    }

    /** The skills (of this organisation) that a rating that could still be written needs a wrapper for: step M4's population. @return list<int> */
    public static function candidateSkills(int $tenant): array
    {
        $ids = [];
        foreach (self::classify($tenant) as $v) {
            if ($v['reason'] === null && $v['skill'] !== null) {
                $ids[$v['skill']] = $v['skill'];
            }
        }
        sort($ids);

        return array_values($ids);
    }

    // ------------------------------------------------------------------ the plan

    /**
     * What step M6 would do for one organisation (0 = the rows that name none). SELECT only.
     *
     * @param  array<string, mixed>  $context  wrapper_skills: the skills step M4 will have a wrapper for in this same invocation
     * @return array<string, mixed>
     */
    public static function plan(int $tenant, array $context = []): array
    {
        if (! self::available()) {
            return LegacySkillMigrator::notApplicable('M6', $tenant, self::notAvailableReason());
        }

        $verdicts = self::classify($tenant);
        $existing = LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_RATING, self::LEGACY_TABLE);
        $assume = array_flip(array_map('intval', (array) ($context['wrapper_skills'] ?? [])));

        // stage 2: the skill's wrapper and the ratings already there, for the rows still in play (a row already migrated is never looked at again)
        $inPlay = [];
        foreach ($verdicts as $id => $v) {
            $was = $existing[$id] ?? null;
            if ($v['reason'] === null && ! ($was !== null && $was->skip_reason === null)) {
                $inPlay[$id] = $v;
            }
        }
        $wrappers = $tenant > 0 && $inPlay !== [] ? LegacySkillWrappers::resolve($tenant, array_values(array_unique(array_column($inPlay, 'skill')))) : [];
        $present = self::presentRatings($tenant, $wrappers, $inPlay);

        $counts = ['ratings' => 0, 'before' => 0, 'already' => 0, 'six' => 0, 'held' => []];
        $held = [];
        $items = [];
        $unchanged = 0;
        $mapNew = 0;
        $mapUpdated = 0;
        $ratingsNew = 0;

        foreach ($verdicts as $id => $v) {
            $was = $existing[$id] ?? null;
            if ($was !== null && $was->skip_reason === null) {   // migrated before: never rewritten
                $counts['before']++;
                $unchanged++;
                continue;
            }

            $reason = $v['reason'];
            $write = null;
            $alreadyRatingId = null;
            if ($reason === null) {
                $state = $wrappers[$v['skill']] ?? ['state' => LegacySkillWrappers::STATE_MISSING, 'competency_id' => null, 'item_id' => null];
                if ($state['state'] === LegacySkillWrappers::STATE_ARCHIVED) {
                    $reason = LegacySkillMap::HELD_WRAPPER_ARCHIVED;
                } elseif ($state['state'] === LegacySkillWrappers::STATE_SHAPE) {
                    $reason = LegacySkillMap::HELD_WRAPPER_SHAPE;
                } elseif ($state['state'] === LegacySkillWrappers::STATE_MISSING && ! isset($assume[$v['skill']])) {
                    $reason = LegacySkillMap::HELD_WRAPPER_MISSING;
                } elseif ($state['state'] === LegacySkillWrappers::STATE_OK) {
                    $there = $present[$v['user'] . '|' . $state['item_id']] ?? null;
                    if ($there !== null) {
                        if ($there->source === self::SOURCE && (int) $there->source_ref_id === $id) {
                            $alreadyRatingId = (int) $there->id;
                        } elseif (self::time($there->rated_at) !== null && strcmp((string) self::time($there->rated_at), (string) $v['ts']) >= 0) {
                            $reason = LegacySkillMap::HELD_NEWER_RATING;
                        } else {
                            $reason = LegacySkillMap::HELD_OLDER_RATING;
                        }
                    }
                }
                if ($reason === null && $alreadyRatingId === null) {
                    $write = ['legacy_id' => $id, 'user' => $v['user'], 'skill' => $v['skill'], 'rating' => $v['rating'], 'legacy_level' => $v['legacy_level'], 'ts' => $v['ts']];
                }
            }

            if ($reason !== null) {
                $counts['held'][$reason] = ($counts['held'][$reason] ?? 0) + 1;
                $held[$id] = $reason;
            } elseif ($alreadyRatingId !== null) {
                $counts['already']++;
                $counts['six'] += $v['legacy_level'] === '6' ? 1 : 0;
            } else {
                $counts['ratings']++;
                $counts['six'] += $v['legacy_level'] === '6' ? 1 : 0;
                $ratingsNew++;
            }

            $base = ['sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_RATING, 'legacy_table' => self::LEGACY_TABLE, 'legacy_id' => $id, 'legacy_level' => $v['legacy_level']];

            if ($was === null) {
                $mapNew++;
                $items[] = ['mode' => 'new', 'map' => $base, 'reason' => $reason, 'write' => $write, 'already' => $alreadyRatingId];
            } elseif ($reason === null || $was->skip_reason !== $reason) {
                $mapUpdated++;
                $items[] = ['mode' => 'update', 'map_id' => (int) $was->id, 'before' => (array) $was, 'map' => $base, 'reason' => $reason, 'write' => $write, 'already' => $alreadyRatingId];
            } else {
                $unchanged++;
            }
        }
        ksort($counts['held']);

        $plan = [
            'step' => 'M6', 'tenant' => $tenant, 'legacy_rows' => count($verdicts), 'counts' => $counts, 'held' => $held,
            'writes' => LegacySkillMigrator::writes(['map_new' => $mapNew, 'map_updated' => $mapUpdated, 'ratings_new' => $ratingsNew, 'unchanged' => $unchanged]),
            'work' => ['items' => $items],
        ];
        if ($ratingsNew > 0 && ! self::writerAcceptsRatedAt()) {
            $plan['blocked'] = 'the rating writer does not take a rating time yet (request R1 of the L1-B hand-back): writing now would stamp ' . $ratingsNew . ' old ratings with today\'s date. Nothing is written until it does.';
        }

        return $plan;
    }

    /**
     * The ratings that already exist for the (person, item) pairs in play: "user|item" => the rating row.
     *
     * @param  array<int, array{state: string, competency_id: ?int, item_id: ?int}>  $wrappers
     * @param  array<int, array<string, mixed>>  $inPlay
     * @return array<string, object>
     */
    private static function presentRatings(int $tenant, array $wrappers, array $inPlay): array
    {
        $itemIds = [];
        foreach ($wrappers as $w) {
            if ($w['state'] === LegacySkillWrappers::STATE_OK) {
                $itemIds[] = (int) $w['item_id'];
            }
        }
        $users = array_flip(array_map('intval', array_column($inPlay, 'user')));
        $out = [];
        foreach (array_chunk($itemIds, 400) as $chunk) {
            foreach (DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereIn('kasba_item_id', $chunk)->get(['id', 'user_id', 'kasba_item_id', 'rating', 'source', 'source_ref_id', 'rated_at']) as $r) {
                if (isset($users[(int) $r->user_id])) {
                    $out[(int) $r->user_id . '|' . (int) $r->kasba_item_id] = $r;
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the apply

    /**
     * Write what the plan says for ONE organisation, in ONE transaction. The wrapper and the existing rating are looked at AGAIN here: the plan may be minutes old, and step M4 has run in between.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function apply(array $plan, string $runId): array
    {
        $tenant = (int) $plan['tenant'];
        if (($plan['writes']['ratings_new'] ?? 0) > 0 && ! self::writerAcceptsRatedAt()) {
            throw new \RuntimeException((string) ($plan['blocked'] ?? 'the rating writer does not take a rating time'));
        }

        return DB::transaction(function () use ($plan, $runId, $tenant) {
            $writer = app(RatingWriter::class);
            $titles = [];
            $written = 0;
            $newRows = [];
            $updated = [];

            foreach ($plan['work']['items'] as $item) {
                $reason = $item['reason'];
                $ratingId = $item['already'];

                if ($item['write'] !== null) {
                    [$reason, $ratingId] = self::writeOne($tenant, $item['write'], $writer, $titles);
                    $written += $ratingId !== null && $reason === null ? 1 : 0;
                }

                $values = [
                    'new_table' => $ratingId !== null ? 'competency_kasba_rating' : null, 'new_id' => $ratingId, 'skip_reason' => $ratingId !== null ? null : $reason,
                    'legacy_level' => $item['map']['legacy_level'], 'source_framework' => null, 'source_code' => null, 'catalogue_id' => null,
                ];
                if ($item['mode'] === 'new') {
                    $newRows[] = $item['map'] + $values + ['run_id' => $runId];
                } else {
                    $updated[] = ['id' => $item['map_id'], 'before' => $item['before'], 'values' => $values];
                }
            }

            LegacySkillMap::insertMany($newRows);
            foreach ($updated as $u) {
                LegacySkillMap::refresh($u['id'], $tenant, $u['values'], $runId);
            }

            if ($tenant > 0 && ($newRows !== [] || $updated !== [])) {
                LegacySkillMigrator::audit(
                    $tenant,
                    'legacy_skills_migrated',
                    'Legacy skill migration M6: ' . $written . ' ratings written through the rating writer (source ' . self::SOURCE . '), ' . count($newRows) . ' old matrix rows recorded, ' . count($updated) . ' updated. Run ' . $runId . '. The old tables were not changed.'
                );
            }

            return [
                'step' => 'M6', 'tenant' => $tenant, 'run_id' => $runId, 'map_new' => count($newRows), 'map_updated' => count($updated), 'ratings_new' => $written,
                'updated_map' => array_map(fn ($u) => $u['before'], $updated), 'raised_refs' => [],
            ];
        });
    }

    /**
     * Write ONE rating. Returns [the hold reason or null, the rating id or null].
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $titles  skill id => title, filled as needed
     * @return array{0: ?string, 1: ?int}
     */
    private static function writeOne(int $tenant, array $row, RatingWriter $writer, array &$titles): array
    {
        $skill = (int) $row['skill'];
        $state = LegacySkillWrappers::resolve($tenant, [$skill])[$skill];
        if ($state['state'] === LegacySkillWrappers::STATE_ARCHIVED) {
            return [LegacySkillMap::HELD_WRAPPER_ARCHIVED, null];
        }
        if ($state['state'] === LegacySkillWrappers::STATE_SHAPE) {
            return [LegacySkillMap::HELD_WRAPPER_SHAPE, null];
        }
        if ($state['state'] !== LegacySkillWrappers::STATE_OK) {
            return [LegacySkillMap::HELD_WRAPPER_MISSING, null];
        }

        $itemId = (int) $state['item_id'];
        $there = DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->where('user_id', $row['user'])->where('kasba_item_id', $itemId)->first(['id', 'source', 'source_ref_id', 'rated_at']);
        if ($there !== null) {
            if ($there->source === self::SOURCE && (int) $there->source_ref_id === (int) $row['legacy_id']) {
                return [null, (int) $there->id];
            }

            return [strcmp((string) self::time($there->rated_at), (string) $row['ts']) >= 0 ? LegacySkillMap::HELD_NEWER_RATING : LegacySkillMap::HELD_OLDER_RATING, null];
        }

        $titles[$skill] ??= (string) DB::table('s_users_skills')->where('id', $skill)->where('sub_institute_id', $tenant)->value('title');
        $note = 'Imported from the old skill matrix (row ' . $row['legacy_id'] . ').' . ($row['legacy_level'] === '6' ? ' The old scale went to 6; the original level 6 is kept as 5.' : '');
        $outcome = $writer->writeItem([
            'tenant' => $tenant, 'user_id' => (int) $row['user'], 'kasba_item_id' => $itemId, 'rating' => (int) $row['rating'], 'source' => self::SOURCE, 'assessor_id' => null,
            'source_ref_id' => (int) $row['legacy_id'], 'note' => $note, 'competency_id' => (int) $state['competency_id'], 'kasba_type' => 'skill', 'item_id' => $skill,
            'item_label' => $titles[$skill], 'rated_at' => $row['ts'],
        ]);

        return match ($outcome) {
            RatingWriter::WRITTEN => [null, (int) DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->where('user_id', $row['user'])->where('kasba_item_id', $itemId)->value('id')],
            RatingWriter::SKIPPED_ASSESSOR => [LegacySkillMap::HELD_ASSESSOR_SET, null],
            RatingWriter::SKIPPED_LOWER => [LegacySkillMap::HELD_WOULD_LOWER, null],
            default => [LegacySkillMap::HELD_SAME_RATING, null],
        };
    }

    // ------------------------------------------------------------------ rollback

    /**
     * Take ONE run of ONE organisation back. A rating the run wrote is withdrawn through the writer (its history stays, a withdrawal row joins it), unless a person has changed it since (its source is no longer `legacy_matrix`): that one stays, with
     * its map row. Held rows the run only recorded go; held rows it only UPDATED are put back as they were.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function rollback(array $entry, bool $execute): array
    {
        $tenant = (int) $entry['tenant'];
        $run = (string) $entry['run_id'];

        $work = function () use ($entry, $tenant, $run, $execute): array {
            $restore = [];
            foreach ((array) ($entry['updated_map'] ?? []) as $before) {
                $restore[(int) $before['id']] = $before;
            }

            $removeMap = [];
            $restoreMap = [];
            $keepMap = 0;
            $removeRatings = [];
            $keptRatings = 0;
            foreach (DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', LegacySkillMap::ENTITY_RATING)->where('run_id', $run)->get(['id', 'legacy_id', 'new_table', 'new_id']) as $row) {
                $id = (int) $row->id;
                if ($row->new_table === 'competency_kasba_rating' && $row->new_id !== null) {
                    $rating = DB::table('competency_kasba_rating')->where('id', (int) $row->new_id)->where('sub_institute_id', $tenant)->first(['id', 'user_id', 'kasba_item_id', 'source', 'source_ref_id']);
                    $ours = $rating !== null && $rating->source === self::SOURCE && (int) $rating->source_ref_id === (int) $row->legacy_id;
                    if ($rating !== null && ! $ours) {
                        $keptRatings++;   // a person has changed it since: it stays, and so does the map row that explains it
                        $keepMap++;
                        continue;
                    }
                    if ($ours) {
                        $removeRatings[] = ['id' => (int) $rating->id, 'user' => (int) $rating->user_id, 'item' => (int) $rating->kasba_item_id, 'legacy' => (int) $row->legacy_id];
                    }
                }
                if (isset($restore[$id])) {
                    $restoreMap[] = $id;
                } else {
                    $removeMap[] = $id;
                }
            }

            if ($execute) {
                $writer = app(RatingWriter::class);
                foreach ($removeRatings as $r) {
                    $writer->clearItem($tenant, $r['user'], $r['item'], self::SOURCE, null);
                }
                foreach ($restoreMap as $id) {
                    $before = $restore[$id];
                    DB::table(LegacySkillMap::MAP)->where('id', $id)->where('sub_institute_id', $tenant)->update([
                        'new_table' => $before['new_table'], 'new_id' => $before['new_id'], 'skip_reason' => $before['skip_reason'], 'source_framework' => $before['source_framework'],
                        'source_code' => $before['source_code'], 'catalogue_id' => $before['catalogue_id'], 'legacy_level' => $before['legacy_level'], 'run_id' => $before['run_id'], 'updated_at' => now(),
                    ]);
                }
                foreach (array_chunk($removeMap, 400) as $chunk) {
                    DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('run_id', $run)->whereIn('id', $chunk)->delete();
                }
                if ($tenant > 0 && ($removeMap !== [] || $removeRatings !== [] || $restoreMap !== [])) {
                    LegacySkillMigrator::audit(
                        $tenant,
                        'legacy_skills_rolled_back',
                        'Took back legacy skill migration M6 (run ' . $run . '): ' . count($removeRatings) . ' ratings withdrawn through the rating writer (their history stays), ' . count($removeMap) . ' map rows removed, ' . count($restoreMap) . ' held rows put back; '
                            . $keptRatings . ' ratings kept because a person has changed them since. The old tables were not changed.'
                    );
                }
            }

            return ['step' => 'M6', 'tenant' => $tenant, 'run_id' => $run, 'removed_map' => count($removeMap), 'restored_map' => count($restoreMap), 'kept_map' => $keepMap, 'removed_refs' => 0, 'kept_refs' => 0,
                'restored_levels' => 0, 'kept_levels' => 0, 'noun' => 'ratings', 'removed_rows' => count($removeRatings), 'kept_rows' => $keptRatings];
        };

        return $execute ? DB::transaction($work) : $work();
    }

    // ------------------------------------------------------------------ small helpers

    /** A time as "Y-m-d H:i:s", or null when there is none or it cannot be read. */
    public static function time(mixed $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        $stamp = strtotime($text);

        return $stamp === false ? null : date('Y-m-d H:i:s', $stamp);
    }
}
