<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Competency\CompetencyTaxonomy;
use App\Support\Competency\LibraryUsage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * L-06 — WHAT DEPENDS ON THIS LIBRARY ROW.
 *
 * The delete dialog used to say "Anything already mapped to it keeps its existing
 * record" — G-LIB-02's orphan admission, in the UI, telling the user orphans will
 * be created and never saying how many. This replaces the admission with a number.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * THE COUNT IS BY KEY, AND THAT IS NOT A STYLE CHOICE (G-LIB-09).
 *
 *   dependants of a skill, s_user_skill_jobrole:
 *     by KEY   + tenant ............  79,294
 *     by TITLE + tenant ............  80,531   (+1,237, +1.6%)
 *     by TITLE, NO tenant condition .479,623   (SIX TIMES reality)
 *
 *   A user told "deleting this affects 479,623 records" would never delete
 *   anything. A user told "1,237 more than are really there" would not notice.
 *   ONE IS OBVIOUSLY WRONG, THE OTHER IS QUIETLY WRONG, AND THE QUIET ONE IS
 *   WORSE.
 *
 * THE TENANT CONDITION LIVES INSIDE THE JOIN, not in a WHERE after it. On a LEFT
 * join a trailing WHERE silently converts it to an inner join; on an inner join
 * it is merely equivalent. Putting it in the ON clause is correct in both, which
 * is why it is the habit rather than the optimisation.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * THE DIVERGENCE IS REPORTED ONLY WHEN NON-ZERO. A permanent side-by-side would
 * make every deletion dialog carry a lecture about a defect the user cannot fix.
 * When it IS non-zero it is information somebody deleting master data should have:
 * it means duplicate titles exist, and something joining by name will behave
 * differently from this count.
 */
class LibraryDependantsController extends Controller
{
    use ResolvesApiIdentity;

    /**
     * Where each library kind is depended upon.
     *
     * `key` is the FK column; `text` is the legacy name column that still exists
     * beside it (L-11's twelve sites). `text` is used ONLY to compute the
     * divergence, never to produce the headline number. `text_table` (optional) names
     * the table that holds `text` when it is not the dependant table itself.
     *
     * THE ROLE LINKS OF A SKILL are counted through `role_skill_reference` (L1, 7 Dec 2026): the old
     * `s_user_skill_jobrole.skill_id` is NULL on all 87,804 rows, so counting it said "unused" for a skill
     * with a hundred role links. The old table stays as the by-name side of the divergence note, so a row
     * the migration held back (a retired role, a skill not in the library) still shows as a difference.
     *
     * `where` (optional) narrows the dependant rows by column = value. `competency_kasba_item.item_id` is only meaningful together with its `kasba_type`: item 5 under
     * 'skill' and item 5 under 'knowledge' are different library rows (QF27 - the skill entry counted by id alone, mixing the five kinds).
     *
     * @var array<string, array{table:string, title:string, rows:array<int,array{table:string,key:string,text:?string,text_table?:string,label:string,where?:array<string,string>}>}>
     */
    private const DEPENDANTS = [
        'skill' => [
            'table' => 's_users_skills',
            'title' => 'title',
            'rows'  => [
                ['table' => 'role_skill_reference', 'key' => 'skill_item_id', 'text' => 'skill', 'text_table' => 's_user_skill_jobrole', 'label' => 'job role mappings'],
                ['table' => 'competency_kasba_item', 'key' => 'item_id', 'text' => null, 'label' => 'competency items', 'where' => ['kasba_type' => 'skill']],
            ],
        ],
        // QF27: the four other KASBA kinds and the job-role task, so the delete dialog can say what depends on them (it asked for these kinds and got a 422).
        'knowledge' => [
            'table' => 's_user_knowledge',
            'title' => 'title',
            'rows'  => [['table' => 'competency_kasba_item', 'key' => 'item_id', 'text' => null, 'label' => 'competency items', 'where' => ['kasba_type' => 'knowledge']]],
        ],
        'ability' => [
            'table' => 's_user_ability',
            'title' => 'title',
            'rows'  => [['table' => 'competency_kasba_item', 'key' => 'item_id', 'text' => null, 'label' => 'competency items', 'where' => ['kasba_type' => 'ability']]],
        ],
        'attitude' => [
            'table' => 's_user_attitude',
            'title' => 'title',
            'rows'  => [['table' => 'competency_kasba_item', 'key' => 'item_id', 'text' => null, 'label' => 'competency items', 'where' => ['kasba_type' => 'attitude']]],
        ],
        'behaviour' => [
            'table' => 's_user_behaviour',
            'title' => 'title',
            'rows'  => [['table' => 'competency_kasba_item', 'key' => 'item_id', 'text' => null, 'label' => 'competency items', 'where' => ['kasba_type' => 'behaviour']]],
        ],
        'jobrole-task' => [
            'table' => 's_user_jobrole_task',
            'title' => 'task',
            'rows'  => [['table' => 'jobrole_task_competency_map', 'key' => 'user_jobrole_task_id', 'text' => null, 'label' => 'competency mappings']],
        ],
        'jobrole' => [
            'table' => 's_user_jobrole',
            'title' => 'jobrole',
            'rows'  => [
                ['table' => 's_user_skill_jobrole', 'key' => 'jobrole_id', 'text' => 'jobrole', 'label' => 'skill mappings'],
                ['table' => 's_user_jobrole_task', 'key' => 'jobrole_id', 'text' => 'jobrole', 'label' => 'task mappings'],
                ['table' => 'jobrole_competency_map', 'key' => 'jobrole_id', 'text' => null, 'label' => 'competency requirements'],
                ['table' => 'course_jobrole_map', 'key' => 'jobrole_id', 'text' => null, 'label' => 'course mappings'],
            ],
        ],
    ];

    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $data = $request->validate([
            'kind' => 'required|string|max:32',
            'id'   => 'required|integer|min:1',
        ]);

        $kind = $data['kind'];
        if (!isset(self::DEPENDANTS[$kind])) {
            return response()->json(['status' => 0, 'message' => "No dependant map for '$kind'."], 422);
        }

        $spec   = self::DEPENDANTS[$kind];
        $tenant = $identity['sub_institute_id'];

        // The row must be the caller's own before anything is counted for it.
        $subject = DB::table($spec['table'])
            ->where('id', $data['id'])
            ->where('sub_institute_id', $tenant)
            ->first(['id', $spec['title']]);

        if (!$subject) {
            return response()->json(['status' => 0, 'message' => 'Not found in your organisation.'], 404);
        }

        $titleValue = $subject->{$spec['title']} ?? null;

        $breakdown = [];
        $total = 0;
        $textTotal = 0;
        $anyTextComparable = false;

        foreach ($spec['rows'] as $dep) {
            // information_schema, not Schema::hasTable: that call throws on the live MariaDB 10.1
            if (!CompetencyTaxonomy::hasColumns($dep['table'], [$dep['key'], 'sub_institute_id'])) {
                continue;   // the mapping table is not in this install
            }

            $byKey = DB::table($dep['table'])
                ->where($dep['key'], $subject->id)
                ->where('sub_institute_id', $tenant)
                ->when(isset($dep['where']), fn ($q) => $q->where($dep['where']))
                ->count();

            $total += $byKey;
            $breakdown[] = ['label' => $dep['label'], 'count' => $byKey];

            // The divergence, computed only where a legacy text column survives.
            $textTable = $dep['text_table'] ?? $dep['table'];
            if ($dep['text'] !== null && $titleValue !== null && CompetencyTaxonomy::hasColumns($textTable, [$dep['text'], 'sub_institute_id'])) {
                $anyTextComparable = true;
                $textTotal += DB::table($textTable)
                    ->where($dep['text'], $titleValue)
                    ->where('sub_institute_id', $tenant)
                    ->when(isset($dep['where']), fn ($q) => $q->where($dep['where']))
                    ->count();
            } else {
                $textTotal += $byKey;
            }
        }

        $divergence = $anyTextComparable ? $textTotal - $total : 0;

        // QF27: what stops the delete outright - the competencies built from this row (null when none). The same helper the delete path asks, so the dialog and the
        // refusal can never disagree.
        $blocking = LibraryUsage::competenciesUsing($kind, (int) $subject->id, (int) $tenant);

        return response()->json([
            'status' => 1,
            'data'   => [
                'total'     => $total,
                'basis'     => 'key',
                'breakdown' => $breakdown,
                'blocking'  => $blocking['count'] > 0 ? $blocking : null,
                // Present ONLY when it is not zero. Null means "nothing to say",
                // which is what the dialog needs to decide whether to mention it.
                'divergence' => $divergence !== 0 ? [
                    'by_text'    => $textTotal,
                    'difference' => $divergence,
                    'reason'     => 'Rows sharing this name resolve differently where the product still joins by name.',
                ] : null,
            ],
        ]);
    }
}
