<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;

/**
 * WHICH COMPETENCIES ARE BUILT FROM A LIBRARY ITEM (QF27, 5 Dec 2026; gap GAP20).
 *
 * A competency is a bundle of KASBA items (`competency_kasba_item`: a kind - skill, knowledge, ability, attitude, behaviour - and, when the item was picked from the library,
 * the library row's id in `item_id`), and a competency can be mapped to the job-role tasks it is evidenced by (`jobrole_task_competency_map.user_jobrole_task_id`).
 * Deleting the library row under such an item used to succeed: the library delete refused only a job role somebody holds, so the competency lost a part and nobody was told.
 * The real data says how much is at stake: on dev, tenant 6 has 20 of 60 competency items linked to a library row; on live, tenant 7 has 916 task-to-competency rows on 806
 * of its own tasks.
 *
 * THE LINK IS PER KIND. `item_id` 5 under 'skill' and `item_id` 5 under 'knowledge' are different rows of different tables; the old "used by" counter in
 * LibraryDependantsController counted a skill's competency items by id alone and so mixed them up. Everything here filters on the kind.
 *
 * Only competencies that still exist count (not soft-deleted) and only this organisation's. An item with no library id (a free-text item: two thirds of dev tenant 6's items, about half
 * of live tenant 6's, all of tenant 7's) points at nothing and blocks nothing.
 */
final class LibraryUsage
{
    /** Library kinds whose rows a competency's KASBA items can point at (`competency_kasba_item.kasba_type`). */
    public const KASBA_KINDS = ['skill', 'knowledge', 'ability', 'attitude', 'behaviour'];

    private const NOUNS = [
        'skill' => 'skill',
        'knowledge' => 'knowledge item',
        'ability' => 'ability item',
        'attitude' => 'attitude item',
        'behaviour' => 'behaviour item',
        'jobrole-task' => 'job role task',
    ];

    /**
     * The competencies built from this library row, counted once each.
     *
     * @return array{count:int, competencies:list<array{id:int,name:string}>}  `competencies` holds at most $limit, by name
     */
    public static function competenciesUsing(string $type, int $id, int $tenant, int $limit = 5): array
    {
        if (in_array($type, self::KASBA_KINDS, true)) {
            $query = DB::table('competency_kasba_item as i')
                ->join('competency as c', 'c.id', '=', 'i.competency_id')
                ->where('i.sub_institute_id', $tenant)
                ->where('i.kasba_type', $type)
                ->where('i.item_id', $id);
        } elseif ($type === 'jobrole-task') {
            $query = DB::table('jobrole_task_competency_map as i')
                ->join('competency as c', 'c.id', '=', 'i.competency_id')
                ->where('i.sub_institute_id', $tenant)
                ->where('i.user_jobrole_task_id', $id);
        } else {
            return ['count' => 0, 'competencies' => []];
        }

        $query->where('c.sub_institute_id', $tenant)->whereNull('c.deleted_at');

        $count = (int) (clone $query)->distinct()->count('c.id');
        if ($count === 0) {
            return ['count' => 0, 'competencies' => []];
        }

        $names = (clone $query)->select('c.id', 'c.name')->distinct()->orderBy('c.name')->limit($limit)->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();

        return ['count' => $count, 'competencies' => $names];
    }

    /** What to call this kind of row in a sentence; the library's own label for a kind with no special wording. */
    public static function noun(string $type, string $libraryLabel): string
    {
        return self::NOUNS[$type] ?? strtolower($libraryLabel);
    }

    /**
     * The sentence a refused delete gives: where it is used (up to the names handed in) and what to do first.
     *
     * @param  list<string>  $names  the competency names to show, at most five
     */
    public static function message(string $noun, int $count, array $names): string
    {
        $shown = implode(', ', $names);
        if ($count > count($names)) {
            $shown .= ' and ' . ($count - count($names)) . ' more';
        }

        return $count === 1
            ? "This {$noun} is used by 1 competency ({$shown}). Remove it from that competency first, then delete it."
            : "This {$noun} is used by {$count} competencies ({$shown}). Remove it from them first, then delete it.";
    }
}
