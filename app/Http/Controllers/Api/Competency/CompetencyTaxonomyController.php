<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\CompetencyTaxonomy;
use App\Support\Competency\TaxonomyRefusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * THE COMPETENCY TAXONOMY - read the tree, manage it, and file competencies under it (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026). The rules live in
 * App\Services\Competency\CompetencyTaxonomy; this class is the door.
 *
 * ITS OWN ENDPOINT FAMILY, ON PURPOSE. A competency is filed through `POST .../assign` here, never through CompetencyLibraryCrudController::update (which the approval gate owns): filing a competency
 * classifies it, it does not change what it means, so it must not re-open its approval, bump its version or touch its old `competency_type` text. This controller never writes the `competency` table.
 *
 *   GET    /competency/competency-taxonomy                      the tree with counts, and how many competencies still need a category
 *   GET    /competency/competency-taxonomy/assignments?ids=1,2  where each of those competencies is filed (one page of the library at a time)
 *   GET    /competency/competency-taxonomy/competencies         library-list rows: ?category_id=none is the "needs a category" queue, ?category_id=<id> one category's members
 *   POST   /competency/competency-taxonomy/nodes                {name, parent_id?}   add a group (no parent) or a category (parent = a group)
 *   PUT    /competency/competency-taxonomy/nodes/{id}           {name?, parent_id?}  rename, and / or move a category to another group
 *   DELETE /competency/competency-taxonomy/nodes/{id}           remove an EMPTY group or category
 *   POST   /competency/competency-taxonomy/assign               {competency_ids: [..], category_id: id|null}   file (or, with null, un-file) one or many competencies
 *
 * READS answer 200 with `available: false` while the tables are not there yet (the back end is deployed before the migration), so the screen simply shows nothing new. WRITES answer 409 with a sentence then.
 * The organisation comes from the login, never from the request; another organisation's node or competency is "not found". Every change writes its audit row in the SAME transaction: if the audit row
 * cannot be written, the change is not kept.
 *
 * Gates (the routes are the lead's): reads need only a signed-in person of the organisation, like the library list they sit beside; writes carry the matrix lock on the Competency Library screen
 * (`capgate:/module/capability-intelligence/competency-library@add|edit|delete`) - see HANDOFF, REQUESTS.
 */
class CompetencyTaxonomyController extends Controller
{
    use ResolvesCompetencyContext;

    /** GET /competency/competency-taxonomy */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        if (! CompetencyTaxonomy::available()) {
            return $this->ok(['available' => false, 'groups' => [], 'needs_category' => null, 'competencies_total' => null]);
        }

        return $this->ok([
            'available'          => true,
            'groups'             => CompetencyTaxonomy::tree($sid),
            'needs_category'     => CompetencyTaxonomy::needsCategoryCount($sid),
            'competencies_total' => CompetencyTaxonomy::fileableCount($sid),
        ]);
    }

    /** GET /competency/competency-taxonomy/assignments?ids=1,2,3 */
    public function assignments(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $raw = $request->input('ids', []);
        $ids = array_values(array_filter(array_map('intval', is_array($raw) ? $raw : explode(',', (string) $raw)), fn ($id) => $id > 0));
        if (count($ids) > CompetencyTaxonomy::MAX_BULK) {
            return $this->refuse('Ask for at most ' . CompetencyTaxonomy::MAX_BULK . ' competencies at a time.', 422);
        }
        if (! CompetencyTaxonomy::available()) {
            return $this->ok(['available' => false, 'assignments' => []]);
        }

        return $this->ok(['available' => true, 'assignments' => CompetencyTaxonomy::assignmentsFor($sid, $ids)]);
    }

    /** GET /competency/competency-taxonomy/competencies?category_id=none|<id>&search=&page=&per_page= */
    public function competencies(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $filter = $request->input('category_id', 'none');
        if ($filter !== 'none' && ! ctype_digit((string) $filter)) {
            return $this->refuse('category_id must be "none" or the id of a category.', 422);
        }

        if (! CompetencyTaxonomy::available()) {
            return response()->json([
                'status' => true, 'message' => 'Success', 'available' => false, 'data' => [],
                'pagination' => ['total' => 0, 'per_page' => 25, 'current_page' => 1, 'page' => 1, 'last_page' => 1],
            ]);
        }

        return $this->guarded(function () use ($request, $sid, $filter) {
            $result = CompetencyTaxonomy::competencies(
                $sid,
                $filter === 'none' ? 'none' : (int) $filter,
                (string) $request->input('search', ''),
                (int) $request->input('page', 1),
                (int) $request->input('per_page', 25)
            );

            return response()->json([
                'status'     => true,
                'message'    => 'Success',
                'available'  => true,
                'data'       => $result['rows'],
                'pagination' => ['total' => $result['total'], 'per_page' => $result['per_page'], 'current_page' => $result['page'], 'page' => $result['page'], 'last_page' => $result['last_page']],
            ]);
        });
    }

    /** POST /competency/competency-taxonomy/nodes */
    public function storeNode(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $validator = Validator::make($request->all(), ['name' => 'required|string', 'parent_id' => 'nullable|integer|min:0']);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }
        $sid = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];

        return $this->guarded(function () use ($request, $sid, $actor) {
            $made = DB::transaction(function () use ($request, $sid, $actor) {
                $made = CompetencyTaxonomy::createNode($sid, $actor, $request->input('name'), (int) $request->input('parent_id', 0));
                $this->logCompetencyActivity(
                    $sid,
                    $actor,
                    $made['level'] === 'group' ? 'created_competency_group' : 'created_competency_category',
                    $made['level'] === 'group'
                        ? 'Added the competency group "' . $made['name'] . '".'
                        : 'Added the category "' . $made['name'] . '" to the competency group "' . $made['group'] . '".',
                    'competency_taxonomy',
                    $made['id'],
                    $made['name']
                );

                return $made;
            });

            return $this->ok(
                ['id' => $made['id'], 'name' => $made['name'], 'parent_id' => $made['parent_id'], 'level' => $made['level']],
                $made['level'] === 'group' ? 'Group added.' : 'Category added.',
                201
            );
        });
    }

    /** PUT /competency/competency-taxonomy/nodes/{id} */
    public function updateNode(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $validator = Validator::make($request->all(), ['name' => 'sometimes|string', 'parent_id' => 'sometimes|nullable|integer|min:0']);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }
        $given = [];
        foreach (['name', 'parent_id'] as $key) {
            if ($request->has($key)) {
                $given[$key] = $request->input($key);
            }
        }
        if ($given === []) {
            return $this->refuse('Send a new name or a new group.', 422);
        }
        $sid = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];

        return $this->guarded(function () use ($sid, $actor, $id, $given) {
            $done = DB::transaction(function () use ($sid, $actor, $id, $given) {
                $done = CompetencyTaxonomy::updateNode($sid, $actor, (int) $id, $given);
                if ($done['changed']) {
                    $parts = array_map(
                        fn ($c) => $c['field'] === 'name'
                            ? 'renamed from "' . $c['old'] . '" to "' . $c['new'] . '"'
                            : 'moved from the group "' . ($c['old'] ?? 'none') . '" to the group "' . $c['new'] . '"',
                        $done['changes']
                    );
                    $this->logCompetencyActivity(
                        $sid,
                        $actor,
                        $done['level'] === 'group' ? 'updated_competency_group' : 'updated_competency_category',
                        'The competency ' . $done['level'] . ' "' . $done['was'] . '" was ' . implode(' and ', $parts)
                            . ($done['competencies'] > 0 ? ' (' . $done['competencies'] . ' ' . ($done['competencies'] === 1 ? 'competency is' : 'competencies are') . ' filed under it).' : '.'),
                        'competency_taxonomy',
                        $done['id'],
                        $done['name']
                    );
                }

                return $done;
            });

            return $this->ok(['id' => $done['id'], 'name' => $done['name'], 'level' => $done['level'], 'changed' => $done['changed']], $done['changed'] ? 'Saved.' : 'Nothing to change.');
        });
    }

    /** DELETE /competency/competency-taxonomy/nodes/{id} */
    public function destroyNode(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];

        return $this->guarded(function () use ($sid, $actor, $id) {
            $gone = DB::transaction(function () use ($sid, $actor, $id) {
                $gone = CompetencyTaxonomy::deleteNode($sid, (int) $id);
                $this->logCompetencyActivity(
                    $sid,
                    $actor,
                    'deleted_competency_' . $gone['level'],
                    'Removed the empty competency ' . $gone['level'] . ' "' . $gone['name'] . '".',
                    'competency_taxonomy',
                    $gone['id'],
                    $gone['name']
                );

                return $gone;
            });

            return $this->ok(['id' => $gone['id'], 'name' => $gone['name'], 'level' => $gone['level']], ucfirst($gone['level']) . ' removed.');
        });
    }

    /** POST /competency/competency-taxonomy/assign   {competency_ids: [..], category_id: id|null} */
    public function assign(Request $request)
    {
        $context = $this->competencyContext($request);
        if (! is_array($context)) {
            return $context;
        }
        $validator = Validator::make($request->all(), [
            'competency_ids'   => 'required|array',
            'competency_ids.*' => 'integer',
            // `present`: a request that does not say where to file must never read as "take them out of their category".
            'category_id'      => 'present|nullable|integer',
        ]);
        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first(), 422);
        }
        $sid = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];
        $category = $request->input('category_id') === null ? null : (int) $request->input('category_id');

        return $this->guarded(function () use ($request, $sid, $actor, $category) {
            $done = DB::transaction(function () use ($request, $sid, $actor, $category) {
                $done = CompetencyTaxonomy::assign($sid, $actor, (array) $request->input('competency_ids'), $category);
                foreach ($done['changed'] as $c) {
                    $this->logCompetencyActivity(
                        $sid,
                        $actor,
                        'assigned_competency_category',
                        $c['to'] === null
                            ? 'Took the competency "' . $c['name'] . '" out of ' . ($c['from'] ?? 'its category') . '. It needs a category again.'
                            : 'Filed the competency "' . $c['name'] . '" under ' . $c['to'] . ' (before: ' . ($c['from'] ?? 'not filed') . ').',
                        'competency',
                        $c['competency_id'],
                        $c['name']
                    );
                }

                return $done;
            });

            $n = count($done['changed']);
            $message = $n === 0
                ? 'Nothing to change.'
                : ($category === null
                    ? ($n === 1 ? '1 competency now needs a category.' : $n . ' competencies now need a category.')
                    : ($n === 1 ? 'Filed 1 competency under ' . $done['category'] . '.' : 'Filed ' . $n . ' competencies under ' . $done['category'] . '.'));

            return $this->ok(['changed' => $n, 'unchanged' => $done['unchanged'], 'category' => $done['category']], $message);
        });
    }

    // ------------------------------------------------------------------

    private function guarded(callable $work)
    {
        try {
            return $work();
        } catch (TaxonomyRefusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status());
        }
    }

    private function ok(array $data, string $message = 'Success', int $status = 200): JsonResponse
    {
        return response()->json(['status' => true, 'message' => $message, 'data' => $data], $status);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }
}
