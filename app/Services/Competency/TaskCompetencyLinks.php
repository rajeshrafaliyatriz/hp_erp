<?php

namespace App\Services\Competency;

use App\Support\ColumnExists;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;

/**
 * WHICH COMPETENCIES A TASK IS EVIDENCE OF (Track EV-C, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md sections 2.5 and 3.3).
 *
 * One row per (organisation, task, competency) in `task_competency_link`, with an optional level of 1 to 4 that the task is evidence FOR (empty = the task shows strength but is never a
 * reason to move a level) and an origin: `manual` (somebody linked it on the task form) or `duty` (copied from the duty's competencies when the task was saved, so a later edit of the duty's
 * map never rewrites history). Nothing here ever deletes a row: a removed link keeps its row with `deleted_at` set, so "this was removed on purpose" is a fact the duty copy respects.
 *
 * THE RULES THIS CLASS OWNS
 *   - A level is 1 to 4 or empty. Level 5 is never set by a task: the form is refused with a sentence that names it with the organisation's own word (ProficiencyWords), and EvidenceRules caps a hand-written 5 at 4 anyway.
 *   - Only a competency of the SAME organisation, not deleted, can be linked; an archived or (with the approval gate on) unapproved one is refused for a NEW link, but a link that already
 *     exists is kept when the form is saved again (an editor must not silently lose a row the person did not touch).
 *   - Saving is a SYNC of the whole set: whatever is not sent back is removed (soft). The caller therefore always sends the complete list - the form does.
 *   - The copy from the duty adds what is missing and NEVER resurrects a link somebody removed, never changes a level and never touches a manual link.
 *
 * THE TWO TASK ID SPACES (audit hazard H6). `task.jobrole_task_id` is read by the task screens as `s_user_jobrole_task.id` (the organisation's own duty), so that is how the duty is found
 * here, and it is looked up ONLY in the caller's organisation: an id is never reinterpreted as a catalogue id (`s_jobrole_task` has no organisation, so a guess there would reach another
 * organisation's mapping). The duty's competencies come from `jobrole_task_competency_map` by the duty's own key and, when the duty is bridged to the catalogue, by that key too - the same
 * rule JobroleTaskCompetencyMapController::taskKey() uses to decide which column a mapping sits on. Every join carries the organisation on both sides.
 *
 * Every method degrades to "nothing" when the table is not there yet (a back end deployed before the EV-A migration 091900 runs).
 */
final class TaskCompetencyLinks
{
    public const TABLE = 'task_competency_link';

    public const MIN_LEVEL = 1;

    /** A task is never evidence for the top level: level 5 stays a person's rating. */
    public const MAX_LEVEL = 4;

    /** More than this on one task is a mistake, not a plan. */
    public const MAX_PER_TASK = 20;

    public static function ready(): bool
    {
        return EvidenceSchema::hasTable(self::TABLE);
    }

    /**
     * The task's active links: competency id => level (or null).
     *
     * @return array<int, int|null>
     */
    public function active(int $tenant, int $taskId): array
    {
        if ($tenant <= 0 || $taskId <= 0 || ! self::ready()) {
            return [];
        }

        $links = [];
        foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('task_id', $taskId)->whereNull('deleted_at')->orderBy('id')->get(['competency_id', 'level']) as $row) {
            $links[(int) $row->competency_id] = $row->level !== null ? (int) $row->level : null;
        }

        return $links;
    }

    /**
     * What the form shows: each active link with the competency's name and code and whether it still counts.
     *
     * @return list<array{competency_id:int, name:?string, code:?string, level:?int, origin:string, usable:bool}>
     */
    public function listFor(int $tenant, int $taskId): array
    {
        if ($tenant <= 0 || $taskId <= 0 || ! self::ready()) {
            return [];
        }

        $rows = DB::table(self::TABLE . ' as l')
            ->leftJoin('competency as c', function ($join) {
                $join->on('c.id', '=', 'l.competency_id')->on('c.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->where('l.sub_institute_id', $tenant)
            ->where('l.task_id', $taskId)
            ->whereNull('l.deleted_at')
            ->orderBy('l.id')
            ->get(['l.competency_id', 'l.level', 'l.origin', 'c.name', 'c.code']);

        $hidden = $rows->isEmpty() ? [] : UsableCompetencies::hiddenIds($tenant, $rows->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
        $hidden = array_flip($hidden);

        return $rows->map(fn ($r) => [
            'competency_id' => (int) $r->competency_id,
            'name' => $r->name,
            'code' => $r->code,
            'level' => $r->level !== null ? (int) $r->level : null,
            'origin' => (string) $r->origin,
            'usable' => ! isset($hidden[(int) $r->competency_id]),
        ])->values()->all();
    }

    /**
     * What the form's picker offers: this organisation's competencies that still count (not archived, and approved when the gate is on) and are not already linked to the task, by name.
     * At most 1,000 (a library is hundreds); the form searches inside them.
     *
     * @return list<array{id:int, name:?string, code:?string}>
     */
    public function available(int $tenant, int $taskId): array
    {
        if ($tenant <= 0) {
            return [];
        }

        $taken = self::ready() ? array_keys($this->active($tenant, $taskId)) : [];
        $query = UsableCompetencies::scope(
            DB::table('competency')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('name')->limit(1000),
            $tenant,
            'id'
        );
        if ($taken !== []) {
            $query->whereNotIn('id', $taken);
        }

        return $query->get(['id', 'name', 'code'])->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'code' => $r->code])->all();
    }

    /**
     * Replace the task's set of links with $items (each ['competency_id' => int, 'level' => ?int]). All or nothing: any refused item writes nothing and is named.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{ok:bool, errors:array<int, string>, added:list<int>, updated:list<int>, removed:list<int>, kept:list<int>}
     */
    public function sync(int $tenant, int $taskId, array $items, ?int $actorId): array
    {
        $out = ['ok' => false, 'errors' => [], 'added' => [], 'updated' => [], 'removed' => [], 'kept' => []];

        if (! self::ready()) {
            $out['errors'][0] = 'Linking tasks to competencies is not available on this server yet.';

            return $out;
        }
        if (! DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
            $out['errors'][0] = 'Task not found.';

            return $out;
        }

        // normalise and validate the request; the first mention of a competency wins
        $wanted = [];
        $words = null;
        foreach (array_values($items) as $index => $item) {
            $competencyId = is_array($item) ? (int) ($item['competency_id'] ?? 0) : 0;
            if ($competencyId <= 0) {
                $out['errors'][$index] = 'Each competency needs an id.';

                continue;
            }
            if (isset($wanted[$competencyId])) {
                continue;
            }
            $level = $item['level'] ?? null;
            $level = ($level === '' || $level === null) ? null : $level;
            if ($level !== null && (! is_numeric($level) || (int) $level != $level || (int) $level < self::MIN_LEVEL || (int) $level > self::MAX_LEVEL)) {
                // level 5 is named with the organisation's own word for it (the Levels screen), the default set until it rewords it
                $words ??= app(ProficiencyWords::class);
                $out['errors'][$index] = 'The level must be 1 to 4, or left empty. Level 5 (' . $words->word($tenant, 5) . ') is only ever set by a person, never by a task.';

                continue;
            }
            $wanted[$competencyId] = $level === null ? null : (int) $level;
        }
        if (count($wanted) > self::MAX_PER_TASK) {
            $out['errors'][0] = 'A task can be linked to at most ' . self::MAX_PER_TASK . ' competencies.';
        }

        // a competency must exist in THIS organisation; a new link to an archived or unapproved one is refused
        $existing = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('task_id', $taskId)->get()->keyBy(fn ($r) => (int) $r->competency_id);
        if ($wanted !== []) {
            $known = DB::table('competency')->where('sub_institute_id', $tenant)->whereIn('id', array_keys($wanted))->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
            $hidden = array_flip(UsableCompetencies::hiddenIds($tenant, array_keys($wanted)));
            foreach (array_keys($wanted) as $competencyId) {
                if (! in_array($competencyId, $known, true)) {
                    $out['errors'][$competencyId] = 'That competency was not found in your organisation.';
                } elseif (isset($hidden[$competencyId]) && ! ($existing->get($competencyId) && $existing->get($competencyId)->deleted_at === null)) {
                    $out['errors'][$competencyId] = 'That competency is archived or not approved, so a task cannot be linked to it.';
                }
            }
        }
        if ($out['errors'] !== []) {
            return $out;
        }

        $now = now();
        DB::transaction(function () use ($tenant, $taskId, $wanted, $existing, $actorId, $now, &$out) {
            foreach ($wanted as $competencyId => $level) {
                $row = $existing->get($competencyId);

                if ($row === null) {
                    DB::table(self::TABLE)->insert([
                        'sub_institute_id' => $tenant, 'task_id' => $taskId, 'competency_id' => $competencyId, 'level' => $level, 'origin' => 'manual',
                        'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $out['added'][] = $competencyId;

                    continue;
                }

                if ($row->deleted_at !== null) {
                    // put back by a person: it is now their link
                    DB::table(self::TABLE)->where('id', $row->id)->update(['level' => $level, 'origin' => 'manual', 'deleted_at' => null, 'updated_at' => $now]);
                    $out['added'][] = $competencyId;

                    continue;
                }

                if (($row->level === null ? null : (int) $row->level) !== $level) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['level' => $level, 'updated_at' => $now]);
                    $out['updated'][] = $competencyId;
                } else {
                    $out['kept'][] = $competencyId;
                }
            }

            foreach ($existing as $competencyId => $row) {
                if ($row->deleted_at === null && ! array_key_exists((int) $competencyId, $wanted)) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['deleted_at' => $now, 'updated_at' => $now]);
                    $out['removed'][] = (int) $competencyId;
                }
            }
        });

        $out['ok'] = true;

        return $out;
    }

    /**
     * The competencies the task's DUTY maps to, in this organisation: competency id => ['name', 'code'].
     *
     * @return array<int, array{name:?string, code:?string}>
     */
    public function dutyCompetencies(int $tenant, int $taskId): array
    {
        $dutyId = (int) DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->value('jobrole_task_id');
        if ($tenant <= 0 || $dutyId <= 0 || ! EvidenceSchema::hasTable('jobrole_task_competency_map') || ! EvidenceSchema::hasTable('s_user_jobrole_task')) {
            return [];
        }

        $bridge = ColumnExists::has('s_user_jobrole_task', 'catalogue_task_id');
        $own = DB::table('s_user_jobrole_task')
            ->where('id', $dutyId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->first($bridge ? ['id', 'catalogue_task_id'] : ['id']);
        if (! $own) {
            return [];
        }

        $ownKeys = [(int) $own->id];
        $catalogue = $bridge && $own->catalogue_task_id ? (int) $own->catalogue_task_id : null;
        if ($catalogue !== null) {
            // the organisation's other duties bridged to the same catalogue task share one mapping
            $ownKeys = array_values(array_unique(array_merge($ownKeys, DB::table('s_user_jobrole_task')
                ->where('sub_institute_id', $tenant)->where('catalogue_task_id', $catalogue)->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all())));
        }

        $mapColumns = EvidenceSchema::columns('jobrole_task_competency_map');
        $query = DB::table('jobrole_task_competency_map as m')
            ->join('competency as c', function ($join) {
                $join->on('c.id', '=', 'm.competency_id')->on('c.sub_institute_id', '=', 'm.sub_institute_id');
            })
            ->where('m.sub_institute_id', $tenant)
            ->whereNull('c.deleted_at')
            ->where(function ($w) use ($ownKeys, $catalogue, $mapColumns) {
                if (in_array('user_jobrole_task_id', $mapColumns, true)) {
                    $w->whereIn('m.user_jobrole_task_id', $ownKeys);
                }
                if ($catalogue !== null && in_array('jobrole_task_id', $mapColumns, true)) {
                    $w->orWhere('m.jobrole_task_id', $catalogue);
                }
            })
            ->orderBy('c.name');

        $rows = $query->get(['c.id', 'c.name', 'c.code']);
        $hidden = array_flip(UsableCompetencies::hiddenIds($tenant, $rows->pluck('id')->map(fn ($v) => (int) $v)->all()));

        $found = [];
        foreach ($rows as $row) {
            if (! isset($hidden[(int) $row->id])) {
                $found[(int) $row->id] = ['name' => $row->name, 'code' => $row->code];
            }
        }

        return $found;
    }

    /**
     * Competencies of the duty that are not linked yet and were never removed from this task: what the form offers as "from the duty".
     *
     * @return list<array{competency_id:int, name:?string, code:?string}>
     */
    public function suggestions(int $tenant, int $taskId): array
    {
        if (! self::ready()) {
            return [];
        }

        $ever = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('task_id', $taskId)->pluck('competency_id')->map(fn ($v) => (int) $v)->all();
        $out = [];
        foreach ($this->dutyCompetencies($tenant, $taskId) as $competencyId => $info) {
            if (! in_array($competencyId, $ever, true)) {
                $out[] = ['competency_id' => $competencyId, 'name' => $info['name'], 'code' => $info['code']];
            }
        }

        return $out;
    }

    /**
     * Copy the duty's competencies onto the task (origin `duty`, no level). Adds what is missing; a link that exists - active or removed on purpose - is left exactly as it is.
     *
     * @return array{added:list<int>, skipped:list<int>}
     */
    public function copyFromDuty(int $tenant, int $taskId, ?int $actorId): array
    {
        $out = ['added' => [], 'skipped' => []];
        if (! self::ready()) {
            return $out;
        }

        $ever = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('task_id', $taskId)->pluck('competency_id')->map(fn ($v) => (int) $v)->all();
        $now = now();
        foreach (array_keys($this->dutyCompetencies($tenant, $taskId)) as $competencyId) {
            if (in_array($competencyId, $ever, true)) {
                $out['skipped'][] = $competencyId;

                continue;
            }
            DB::table(self::TABLE)->insert([
                'sub_institute_id' => $tenant, 'task_id' => $taskId, 'competency_id' => $competencyId, 'level' => null, 'origin' => 'duty',
                'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $out['added'][] = $competencyId;
        }

        return $out;
    }
}
