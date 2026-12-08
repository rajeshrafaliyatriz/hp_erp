<?php

namespace App\Services\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesKasbaTitles;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WHAT A JOB ROLE (OR A TASK) NEEDS, BY KNOWLEDGE, ABILITY, SKILL, BEHAVIOUR, ATTITUDE - derived, read only (FO6, 5 Dec 2026; owner point 7, decision DEC2 = A).
 *
 * THE IDEA. Competencies stay what is rated. A competency is a named bundle of KASBA items (`competency_kasba_item`), a role requires some competencies
 * (`jobrole_competency_map`) and a task exercises some (`jobrole_task_competency_map`), so "what this role needs, kind by kind" is already in the data: walk
 * role -> competencies -> items and group the items under the five kinds. Nothing is stored, no second table has to be kept in step, no rating or gap reads this class.
 *
 * WHICH COMPETENCIES. Exactly the ones the screen beside it lists, so the two cannot disagree:
 *   - a ROLE reads the rows the gap engine reads (`ResolvesCompetencyGap::competencyGapFor`) and `GET /competency/role-map` lists. A retired (soft-deleted) competency is still
 *     counted there, so it is counted here; FO11 will take it out of all three at once.
 *   - a TASK reads the rows keyed on the shared catalogue task (what the Task Competencies panel lists for it) and skips retired competencies, like the other two task readers
 *     (`forTask`, `index`). A task has NO LEVEL of its own - the engine takes the level from the role (`JobroleTaskCompetencyMapController::roleTargets`) - so a task answer
 *     carries `levels: false` and a null level everywhere, and says so rather than guessing a role.
 *   - a requirement row whose competency does not exist in THIS organisation (dev role 4342: 2 of its 5 rows) is not counted and is reported in `not_counted`, so a person is
 *     told the rows are there. A competency that belongs to another organisation is treated the same way: the table has real rows like that (dev: 83), and the existing role-map
 *     read would print their names, which this read must not.
 *
 * ONE ITEM, ONE LINE. An item is the same item when it has the same kind and the same library row (`item_id`); an item held by its own wording (`item_id` NULL) is the same
 * item when the wording matches ignoring case and spacing; the number alone is not enough (skill 9001 and knowledge 9001 are two items). An item shared by two competencies
 * appears once and names both, each with the level the role requires of THAT competency. Its name is the library's current title, falling back to the stored wording
 * (`ResolvesKasbaTitles`, the rule the Framework Studio uses and the rating screen's own `attachTitles` was written from); an item with neither is kept and flagged `name_missing`, never dropped.
 *
 * TENANT. Every table read here is limited to the caller's organisation, the competency too (not only the map row). The task catalogue (`s_jobrole_task`) is global, so a
 * catalogue task id exists for everyone and only the organisation's own map rows give it content. Other organisations' ids answer null ("not found").
 *
 * MariaDB 10.1 (live): plain joins and IN lists only - no CTE, no window function, no JSON.
 */
class RoleNeeds
{
    use ResolvesKasbaTitles;

    /** The five kinds in the owner's order, with his words. The keys are the values of `competency_kasba_item.kasba_type`. */
    public const KINDS = [
        'knowledge' => 'Knowledge',
        'ability' => 'Ability',
        'skill' => 'Skill',
        'behaviour' => 'Behaviour',
        'attitude' => 'Attitude',
    ];

    /**
     * @return array<string,mixed>|null null when the role is not one of this organisation's (or is retired): the caller answers "not found"
     */
    public function forRole(int $subInstituteId, int $jobroleId): ?array
    {
        $role = DB::table('s_user_jobrole')
            ->where('id', $jobroleId)
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->first(['id', 'jobrole', 'department']);

        if (!$role) {
            return null;
        }

        // FO11: an archived competency (or, with the approval gate ON, one that is not approved) is not something this role needs, and it is not a row "not counted" either: both reads
        // leave it out, so the sentence about rows whose competency is missing stays true. Nothing hidden = the queries exactly as they were.
        $hidden = UsableCompetencies::hiddenIds($subInstituteId);

        $requirements = UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $subInstituteId)
                ->where('m.jobrole_id', $jobroleId)
                ->where('c.sub_institute_id', $subInstituteId)
                ->orderBy('c.name')
                ->orderBy('m.competency_id'),
            $subInstituteId,
            'm.competency_id',
            $hidden
        )->get(['m.competency_id', 'm.required_proficiency', 'm.is_mandatory', 'c.name', 'c.code']);

        $rowsOnTheRole = UsableCompetencies::scope(
            DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $subInstituteId)
                ->where('jobrole_id', $jobroleId),
            $subInstituteId,
            'competency_id',
            $hidden
        )->count();

        return $this->build(
            'role',
            ['id' => (int) $role->id, 'name' => $role->jobrole, 'context' => $role->department],
            $requirements,
            $rowsOnTheRole - $requirements->count(),
            true,
            $subInstituteId
        );
    }

    /**
     * @param  int  $jobroleTaskId  a task of the shared catalogue (`s_jobrole_task`), the id the Task Competencies panel holds
     * @return array<string,mixed>|null null when no such catalogue task exists
     */
    public function forTask(int $subInstituteId, int $jobroleTaskId): ?array
    {
        // GLOBAL catalogue: no organisation column, so existence is all that can be checked; the content below is the organisation's own map.
        $task = DB::table('s_jobrole_task')->where('id', $jobroleTaskId)->first(['id', 'task', 'jobrole']);

        if (!$task) {
            return null;
        }

        // FO11: as forRole(): what a task needs leaves out an archived competency (or, with the gate ON, an unapproved one), and does not report it as "not counted"
        $hidden = UsableCompetencies::hiddenIds($subInstituteId);

        $requirements = UsableCompetencies::scope(
            DB::table('jobrole_task_competency_map as m')
                ->join('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $subInstituteId)
                ->where('m.jobrole_task_id', $jobroleTaskId)
                ->where('c.sub_institute_id', $subInstituteId)
                ->whereNull('c.deleted_at')
                ->orderBy('c.name')
                ->orderBy('m.competency_id'),
            $subInstituteId,
            'm.competency_id',
            $hidden
        )->get(['m.competency_id', 'c.name', 'c.code']);

        $rowsOnTheTask = UsableCompetencies::scope(
            DB::table('jobrole_task_competency_map')
                ->where('sub_institute_id', $subInstituteId)
                ->where('jobrole_task_id', $jobroleTaskId),
            $subInstituteId,
            'competency_id',
            $hidden
        )->count();

        return $this->build(
            'task',
            ['id' => (int) $task->id, 'name' => $task->task, 'context' => $task->jobrole],
            $requirements,
            $rowsOnTheTask - $requirements->count(),
            false,
            $subInstituteId
        );
    }

    /**
     * @param  Collection<int,object>  $requirements  one row per competency, in name order: competency_id, name, code (+ required_proficiency, is_mandatory for a role)
     * @param  array{id:int,name:?string,context:?string}  $subject
     * @return array<string,mixed>
     */
    private function build(string $scope, array $subject, Collection $requirements, int $notCounted, bool $levels, int $subInstituteId): array
    {
        $competencyIds = $requirements->pluck('competency_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        /** @var Collection<int,object> $items */
        $items = $competencyIds === []
            ? collect()
            : DB::table('competency_kasba_item')
                ->where('sub_institute_id', $subInstituteId)
                ->whereIn('competency_id', $competencyIds)
                ->whereIn('kasba_type', array_keys(self::KINDS))
                ->orderBy('id')
                ->get(['id', 'competency_id', 'kasba_type', 'item_id', 'item_label']);

        // library title first, stored wording as the fallback - the one rule every screen uses; stamps ->title on each row
        $this->attachKasbaTitles($items, $subInstituteId);

        $requirementOf = [];
        foreach ($requirements as $row) {
            $requirementOf[(int) $row->competency_id] = $row;
        }

        // kind => identity key => item. ONE ITEM, ONE LINE: see the class comment for what "the same item" means.
        $found = array_fill_keys(array_keys(self::KINDS), []);
        foreach ($items as $row) {
            $kind = mb_strtolower((string) $row->kasba_type);
            $competencyId = (int) $row->competency_id;
            if (!isset($found[$kind], $requirementOf[$competencyId])) {
                continue;
            }

            $name = trim((string) ($row->title ?? ''));
            if ($name === '') {
                $name = trim((string) ($row->item_label ?? ''));   // a blank library title is no title: the stored wording still names the item
            }
            $itemId = $row->item_id !== null ? (int) $row->item_id : null;

            if ($itemId !== null) {
                $key = $kind . ':' . $itemId;
            } elseif ($name !== '') {
                $key = $kind . ':held:' . mb_strtolower((string) preg_replace('/\s+/u', ' ', $name));
            } else {
                $key = $kind . ':row:' . (int) $row->id;   // no library row and no wording: nothing to match it with
            }

            $found[$kind][$key] ??= [
                'key' => $key,
                'item_id' => $itemId,
                'name' => $name !== '' ? $name : null,
                'name_missing' => $name === '',
                'competencies' => [],
            ];

            $requirement = $requirementOf[$competencyId];
            $found[$kind][$key]['competencies'][$competencyId] ??= [
                'competency_id' => $competencyId,
                'competency_name' => (string) $requirement->name,
                // the level is the ROLE's requirement of that competency; a task has none, and a requirement row may have none: both stay null
                'required_level' => $levels && ($requirement->required_proficiency ?? null) !== null ? (int) $requirement->required_proficiency : null,
                'is_mandatory' => $levels ? (bool) $requirement->is_mandatory : null,
            ];
        }

        $groups = [];
        $byKind = [];
        $itemsOfCompetency = [];
        $shared = 0;
        $total = 0;

        foreach (self::KINDS as $kind => $label) {
            $list = [];
            foreach ($found[$kind] as $item) {
                $competencies = array_values($item['competencies']);
                usort($competencies, fn ($a, $b) => [mb_strtolower($a['competency_name']), $a['competency_id']] <=> [mb_strtolower($b['competency_name']), $b['competency_id']]);
                $item['competencies'] = $competencies;

                foreach ($competencies as $c) {
                    $itemsOfCompetency[$c['competency_id']] = ($itemsOfCompetency[$c['competency_id']] ?? 0) + 1;
                }
                if (count($competencies) > 1) {
                    $shared++;
                }
                $list[] = $item;
            }

            // A-Z by name; an item with no name last; the key breaks ties so the order never depends on the database
            usort($list, fn ($a, $b) => [$a['name'] === null, mb_strtolower((string) $a['name']), $a['key']] <=> [$b['name'] === null, mb_strtolower((string) $b['name']), $b['key']]);

            $byKind[$kind] = count($list);
            $total += count($list);
            $groups[] = ['kind' => $kind, 'label' => $label, 'items' => $list];
        }

        return [
            'scope' => $scope,
            'subject' => $subject,
            // 'empty' is a real answer, not a blank success: nothing is required of this role / mapped to this task (in this organisation)
            'state' => $requirements->isEmpty() ? 'empty' : 'ready',
            'levels' => $levels,
            'requirements' => $requirements->map(fn ($row) => [
                'competency_id' => (int) $row->competency_id,
                'competency_name' => (string) $row->name,
                'competency_code' => $row->code,
                'required_level' => $levels && ($row->required_proficiency ?? null) !== null ? (int) $row->required_proficiency : null,
                'is_mandatory' => $levels ? (bool) $row->is_mandatory : null,
                'item_count' => $itemsOfCompetency[(int) $row->competency_id] ?? 0,
            ])->values()->all(),
            'not_counted' => max(0, $notCounted),
            'groups' => $groups,
            'counts' => [
                'competencies' => $requirements->count(),
                'items' => $total,
                'shared_items' => $shared,
                'by_kind' => $byKind,
            ],
        ];
    }
}
