<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Services\Readiness\ReadinessGateEnforcer;
use App\Support\Competency\UsableCompetencies;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE EMPLOYEE'S OWN CAPABILITY — framework, taxonomy and KASBA items, scoped to
 * the caller's own job role and to nobody else's.
 *
 * WHY THIS IS A SEPARATE CONTROLLER FROM KasbaRatingController, WHICH RUNS THE
 * SAME JOIN:
 *
 *     KasbaRatingController::index() takes `user_id` as a parameter, because HR
 *     rating someone else must name them. THIS ONE TAKES NO SUBJECT AT ALL.
 *
 * That is the entire security design and it is structural, not a check:
 *
 *     AN ENDPOINT THAT ACCEPTS NO user_id CANNOT BE MADE TO RETURN SOMEBODY
 *     ELSE'S DATA. There is no parameter to tamper with, no id to guess, and no
 *     authorisation rule that can be got wrong later, because there is no
 *     decision being made.
 *
 * IT IS DELIBERATELY NOT ENFORCED BY `data_scope`. That column exists on
 * tbluserprofilemaster with values organization/self and is READ BY NOTHING -
 * measured, zero occurrences across app/. A property that depends on a column
 * nobody reads is not a property. If `data_scope` is ever enforced, this endpoint
 * keeps working unchanged, because it never relied on it.
 *
 * A user_id IN THE REQUEST IS IGNORED, NOT REFUSED. A stale value in a caller's
 * localStorage is common and must not lock a legitimate employee out; ignoring it
 * is equally safe because it never reaches a query. Same reasoning as
 * ResolvesApiIdentity applies to a request tenant.
 *
 * R20 - THE CHAIN THIS RELIES ON:
 *   route     routes/api.php, api.token guarded - any authenticated employee
 *   identity  competencyContext() -> resolveApiIdentity(), token only
 *   subject   THE CALLER. Never a request field.
 *   read-only this controller writes nothing.
 *
 * DA3 (5 Dec 2026) - ONE OPT-IN KEY, `data.next_step`, for the employee page's highlighted "Your next step" card.
 *
 *     GET /competency/my-capability?include=next_step
 *
 * Without `include` the response is byte-for-byte what it always was (the self-rating panel reads this endpoint for the items and never uses the key, and it
 * must not run, or be able to fail on, code it does not need). With it, `next_step` is the ONE requirement to work on, read from the same comparison the gap
 * endpoint uses (ResolvesCompetencyGap::competencyGapFor - used here, not copied), behind the same readiness gate. The only request value consulted is that
 * flag, and it picks a code path, never a person: the subject is still the caller. See nextStep().
 */
class MyCapabilityController extends Controller
{
    use ResolvesEmployeeJobRole;
    use ResolvesCompetencyContext;
    use ResolvesCompetencyGap;

    /**
     * GET /competency/my-capability
     *
     * Everything an employee is entitled to see about their own capability:
     * their job role, the competencies it requires, the KASBA items beneath
     * them, and their own ratings where any exist.
     */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        // THE SUBJECT IS THE CALLER. Taken from the resolved identity, which is
        // derived from the token and cannot be influenced by the request.
        $me = (int) $context['user_id'];

        $user = DB::table('tbluser')
            ->where('id', $me)->where('sub_institute_id', $sid)
            ->first(['id', 'jobtitle_id', 'allocated_standards']);

        if (!$user) {
            // The token resolved to a user who is not in the token's own tenant.
            // That should be impossible; refusing is cheaper than reasoning about
            // how it happened.
            return response()->json(['status' => 0, 'message' => 'Unable to identify your record.'], 401);
        }

        // Resolved through both columns - jobtitle_id is 0 for most employees
        // because the employee form writes the role to allocated_standards.
        $jobroleId = $this->resolveJobRoleId($user);

        if (!$jobroleId) {
            return $this->payload($me, null, null, collect(), true,
                'You do not have a job role yet, so no competencies are required of you. Ask your HR team to set one.',
                $this->wantsNextStep($request) ? ['next_step' => null] : []);
        }

        $jobrole = DB::table('s_user_jobrole')
            ->where('id', $jobroleId)->where('sub_institute_id', $sid)
            ->first(['id', 'jobrole', 'department']);

        // FO11: an archived competency (or, with the approval gate ON, one that is not approved) is not listed or counted here; the person's ratings on it are kept and
        // reappear when it is restored. Nothing hidden = the query exactly as it was.
        $items = UsableCompetencies::scope(DB::table('jobrole_competency_map as m')
            ->join('competency_kasba_item as k', 'k.competency_id', '=', 'm.competency_id')
            ->leftJoin('competency as c', 'c.id', '=', 'm.competency_id')
            // The caller's OWN ratings only. Bound by $me, which came from the
            // token - not by anything the request could name.
            ->leftJoin('competency_kasba_rating as r', function ($j) use ($me) {
                $j->on('r.kasba_item_id', '=', 'k.id')->where('r.user_id', '=', $me);
                // X1: a rating marked as test data is shown as "not rated yet" (it stays on file; see UsableRatings)
                UsableRatings::scope($j, 'r');
            })
            ->where('m.sub_institute_id', $sid)
            ->where('k.sub_institute_id', $sid)
            ->where('m.jobrole_id', $jobroleId)
            ->orderBy('c.name')->orderBy('k.kasba_type')->orderBy('k.item_label'), $sid, 'm.competency_id')
            ->get([
                'k.id as kasba_item_id',
                'k.kasba_type',
                'k.item_label',
                'k.weight',
                'm.competency_id',
                'c.name as competency_name',
                'c.description as competency_description',
                'm.required_proficiency',
                'm.is_mandatory',
                'r.rating',
                'r.rated_at',
                // WHO RATED THIS, so the reader can tell their own view from an
                // assessor's verdict. Without it the self-rating control cannot
                // know which items it may not touch, and would offer a button
                // that the server then refuses — a control that looks live and
                // then fails is worse than one that explains itself.
                'r.source',
                'r.assessor_id',
            ]);

        return $this->payload($me, $jobroleId, $jobrole, $items, $items->isEmpty(),
            $items->isEmpty()
                ? 'Your job role does not have any competencies mapped to it yet. Ask your HR team to add them.'
                : null,
            $this->wantsNextStep($request) ? ['next_step' => $this->nextStep($sid, $me, (int) $jobroleId)] : []);
    }

    /**
     * Did the caller ask for the extra `next_step` key? (DA3.) Opt-in on purpose: see the class docblock.
     */
    private function wantsNextStep(Request $request): bool
    {
        return in_array('next_step', array_map('trim', explode(',', (string) $request->query('include', ''))), true);
    }

    /**
     * THE ONE THING TO WORK ON NEXT (DA3) - the requirement with the largest gap, and what is known about a course for it.
     *
     * It is chosen from the SAME rows the page's requirement list is drawn from (competencyGapFor), so it can never name a requirement the list does not show,
     * and when an organisation turns an engine switch on (FO1a-c) the new states flow through unchanged: only a row whose state is `gap` has a gap to close, and
     * only a row whose state is `unmeasured` is a requirement nobody has rated.
     *
     *   kind `gap`   a requirement below its level; `gap` is by how much, `items_below` how many mandatory items inside it sit below the level (the engine's
     *                own `mandatory_below_required` list), `course` what is known about a course for it
     *   kind `rate`  nothing is below a level, but at least one requirement has no rating at all - the honest next step is to record one; no gap, no course
     *   null         nothing to point at: the readiness gate is closed (the gap endpoint refuses too, and a number it will not give is not given here either), the
     *                role has no requirements, or every requirement is rated and met
     *
     * An unmeasured requirement is never a gap and never a pass; it is only ever offered as something to rate.
     *
     * @return array<string,mixed>|null
     */
    private function nextStep(int $sid, int $me, int $jobroleId): ?array
    {
        // THE GAP ENDPOINT'S OWN GATE (CompetencyGapController::show). Below the threshold a gap is "a confident-looking number about nothing"; the page shows its
        // gated state then, and this must not hand the same number out through a side door. A never-computed gate allows, exactly as there.
        if (!app(ReadinessGateEnforcer::class)->check($sid, 'capability_coverage')['allowed']) {
            return null;
        }

        $gap = $this->competencyGapFor($sid, $me, $jobroleId);
        $chosen = $this->chooseNextStep($gap['competencies']);

        if ($chosen === null) {
            return null;
        }

        [$kind, $row] = $chosen;
        $competencyId = (int) $row['competency_id'];

        return [
            'kind'                 => $kind,
            'competency_id'        => $competencyId,
            'competency_name'      => $row['competency_name'],
            'is_mandatory'         => (bool) $row['is_mandatory'],
            'required_proficiency' => (int) $row['required_proficiency'],
            'measured_level'       => $row['measured_level'],
            'gap'                  => $row['gap'],
            'items_below'          => $kind === 'gap'
                ? count(array_filter($gap['mandatory_below_required'], fn ($m) => (int) $m['competency_id'] === $competencyId))
                : 0,
            'course'               => $kind === 'gap' ? $this->courseFor($sid, $me, $competencyId) : null,
        ];
    }

    /**
     * Which row, and why. Pure (no database), so the order is the only thing it decides.
     *
     * The largest gap first; on a tie a mandatory requirement before an optional one, then A-Z by name, then by id - so the same person always sees the same card.
     * With nothing below a level, the first unrated requirement by the same tie-break (no gap to rank).
     *
     * @param  list<array<string,mixed>>  $rows  competencyGapFor()'s `competencies`
     * @return array{0: string, 1: array<string,mixed>}|null  [kind, row]
     */
    private function chooseNextStep(array $rows): ?array
    {
        $below = array_values(array_filter($rows, fn ($r) => ($r['state'] ?? null) === 'gap' && ($r['gap'] ?? null) !== null));

        if ($below !== []) {
            usort($below, fn ($a, $b) => ($b['gap'] <=> $a['gap'])
                ?: ((int) $b['is_mandatory'] <=> (int) $a['is_mandatory'])
                ?: strcmp((string) $a['competency_name'], (string) $b['competency_name'])
                ?: ((int) $a['competency_id'] <=> (int) $b['competency_id']));

            return ['gap', $below[0]];
        }

        $unrated = array_values(array_filter($rows, fn ($r) => ($r['state'] ?? null) === 'unmeasured'));

        if ($unrated !== []) {
            usort($unrated, fn ($a, $b) => ((int) $b['is_mandatory'] <=> (int) $a['is_mandatory'])
                ?: strcmp((string) $a['competency_name'], (string) $b['competency_name'])
                ?: ((int) $a['competency_id'] <=> (int) $b['competency_id']));

            return ['rate', $unrated[0]];
        }

        return null;
    }

    /**
     * What is really known about a course for this competency - the only thing that may put a course button on the page.
     *
     *   `assigned`  this person already holds a course for it (lms_assignments; the same newest-wins lookup as the gap endpoint's `assigned_course`)
     *   `linked`    the organisation linked a course to the competency (course_competency_map) but it is not assigned to this person: said in words, no button
     *   null        no course is linked: the card says to ask a manager or HR
     *
     * BOTH LOOKUPS JOIN THE COURSE, in this organisation and not deleted. A map or assignment row that names a course which no longer resolves is not a link: dev
     * tenant 6 holds 13 map rows today and NONE resolves to a live course (SELECT, 5 Dec 2026), and a button built from one would open nothing.
     *
     * @return array<string,mixed>|null
     */
    private function courseFor(int $sid, int $me, int $competencyId): ?array
    {
        $assigned = DB::table('lms_assignments as a')
            ->join('sub_std_map as c', function ($j) use ($sid) {
                $j->on('c.id', '=', 'a.course_id')->where('c.sub_institute_id', '=', $sid);
            })
            ->where('a.sub_institute_id', $sid)
            ->where('a.user_id', $me)
            ->where('a.competency_id', $competencyId)
            ->whereNull('a.deleted_at')
            ->whereNull('c.deleted_at')
            ->orderByDesc('a.id')
            ->first(['a.course_id', 'c.display_name', 'a.due_date', 'a.progress']);

        if ($assigned) {
            return [
                'state'       => 'assigned',
                'course_id'   => (int) $assigned->course_id,
                'course_name' => $assigned->display_name ?: ('Course #' . $assigned->course_id),
                'due_date'    => $assigned->due_date,
                'progress'    => (int) $assigned->progress,
            ];
        }

        $linked = DB::table('course_competency_map as m')
            ->join('sub_std_map as c', function ($j) use ($sid) {
                $j->on('c.id', '=', 'm.course_id')->where('c.sub_institute_id', '=', $sid);
            })
            ->where('m.sub_institute_id', $sid)
            ->where('m.competency_id', $competencyId)
            ->whereNull('c.deleted_at')
            ->orderByDesc('m.is_primary')
            ->orderBy('m.id')
            ->first(['m.course_id', 'c.display_name']);

        return $linked
            ? [
                'state'       => 'linked',
                'course_id'   => (int) $linked->course_id,
                'course_name' => $linked->display_name ?: ('Course #' . $linked->course_id),
                'due_date'    => null,
                'progress'    => null,
            ]
            : null;
    }

    /**
     * The response shape, built once so the three exits cannot drift apart.
     *
     * GROUPED BY COMPETENCY, THEN BY KASBA TYPE - because that is how the model
     * is authored and how a person reads it. The five dimensions are derived from
     * the data present, NOT from a hardcoded list: a tenant that has authored only
     * knowledge and skill items should see two groups, not five with three empty.
     */
    private function payload(int $me, ?int $jobroleId, $jobrole, $items, bool $empty, ?string $reason, array $extra = [])
    {
        $byCompetency = $items->groupBy('competency_id')->map(function ($group) {
            $first = $group->first();

            return [
                'competency_id'          => $first->competency_id ? (int) $first->competency_id : null,
                'competency_name'        => $first->competency_name,
                'competency_description' => $first->competency_description,
                'required_proficiency'   => $first->required_proficiency,
                'is_mandatory'           => (bool) $first->is_mandatory,
                'items_total'            => $group->count(),
                'items_rated'            => $group->whereNotNull('rating')->count(),
                // Types present in THIS competency, not the full vocabulary.
                'by_type'                => $group->groupBy('kasba_type')->map(fn ($t) => $t->values())->all(),
            ];
        })->values();

        $rated = $items->whereNotNull('rating')->count();

        return response()->json([
            'status' => 1,
            'data'   => [
                'user_id'    => $me,
                'jobrole_id' => $jobroleId,
                'jobrole'    => $jobrole->jobrole ?? null,
                'department' => $jobrole->department ?? null,
                'competencies' => $byCompetency,
                'items_total'  => $items->count(),
                'items_rated'  => $rated,
                // UNRATED IS NOT ZERO. Reported as a count of what is outstanding,
                // never as a score of nothing.
                'items_unrated' => $items->count() - $rated,
            ] + $extra,
            'empty_is_expected' => $empty,
            'empty_reason'      => $reason,
            'scope'             => 'self',
        ]);
    }
}
