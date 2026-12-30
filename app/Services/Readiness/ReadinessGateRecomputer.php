<?php

namespace App\Services\Readiness;

use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskOverdue;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;

/**
 * X-07b — computes the five readiness gates per tenant and writes their state.
 * (`05-data-flow-contracts.md` §4 and §4.1)
 *
 * WHY THIS EXISTS BEFORE ANY REACTOR. G-EVT-03: a consumer can be the right KIND
 * of thing and still not do the work. `FeatureGateApplier` was declared in the
 * catalogue for months and never written. A gate that DECLARES a state nobody
 * computed would be that finding a fourth time, in the item governing several
 * others - so the computation and its write come first, and the reactor follows.
 *
 * ── FIVE GATES, NOT SIX ─────────────────────────────────────────────────────
 *
 * `task_competency_link` is DROPPED and gets no row. Its map keys into
 * `s_jobrole_task`, a GLOBAL seed library with no tenant column, so it would
 * report THE SAME NUMBER FOR EVERY TENANT. A gauge that reads identically for
 * everyone cannot distinguish a ready tenant from an empty one, which is the only
 * thing a gate exists to do.
 *
 * DROPPING THE GATE DROPPED NO FEATURE. The instance link (`task.skill_id`,
 * 1,514 of 2,271) is live and is golden thread 2's real signal; the catalogue
 * link is an AUTHORING item filled by a customer through X-08's importer.
 *
 * ── ASYMMETRIC SWITCHING (§4.1) ─────────────────────────────────────────────
 *
 * TURNING A GATE ON MAY BE AUTOMATIC. TURNING ONE OFF IS NEVER AUTOMATIC.
 *
 *   blocked ──(passes enable, sustained N times)──► ready
 *   ready   ──(falls below disable)──► at_risk   FEATURE STAYS ON, clock starts
 *   at_risk ──(recovers)──► ready                no acknowledgement needed
 *   at_risk ──(warning elapsed AND acknowledged)──► blocked
 *
 * The failure this prevents is concrete: a bulk import briefly drops
 * `reporting_coverage`, manager approvals disable mid-cycle, and nobody knows
 * why approvals stopped working. **THIS CLASS NEVER RETURNS `blocked` FROM
 * `at_risk` ON ITS OWN.** The acknowledgement is a human act and lives in X-07c.
 */
class ReadinessGateRecomputer
{
    /**
     * Printed by every caller that reports gate state. AN OUTPUT THAT INVITES A
     * WRONG READING IS A DEFECT A TURN FROM NOW: on a first computation every
     * gate reads `blocked` even where the value passes its threshold, and that
     * looks exactly like a failing measurement to anyone glancing at it.
     */
    public const FIRST_RUN_NOTE =
        'first computation always blocked; sustained_periods=3 means no gate can be '
        . 'ready before its third consecutive pass. A passing value on run 1 is not a failure.';

    /**
     * `unit` distinguishes the two kinds of gauge. `jobrole_definition` is a
     * COUNT: §4's 70%/55% were written for a population that does not exist -
     * there is no "expected number of job roles" for an organisation - and
     * inventing one would be this product deciding a customer's standard for
     * them. Those thresholds are SUPERSEDED, not silently replaced.
     */
    public const GATES = [
        'reporting_coverage'  => ['enable' => 80, 'disable' => 65, 'unit' => 'percent',
            'remedy' => 'Import your reporting line - :num of :den employees have a manager'],
        'task_hygiene'        => ['enable' => 60, 'disable' => 45, 'unit' => 'percent',
            'remedy' => 'Close or re-date stale tasks - :num of :den are not overdue'],
        'capability_coverage' => ['enable' => 50, 'disable' => 35, 'unit' => 'percent',
            'remedy' => 'Measure capability - :num of :den employees have a measurement'],
        'jobrole_definition'  => ['enable' => 10, 'disable' => 5,  'unit' => 'count',
            'remedy' => 'Import the job-role library - :num roles defined'],
        'course_mapping'      => ['enable' => 50, 'disable' => 35, 'unit' => 'percent',
            'remedy' => 'Map courses to job roles - :num of :den courses mapped'],
    ];

    /** @return array{0:?float,1:int,2:int} value, numerator, denominator */
    private function measure(string $gate, int $tenant): array
    {
        $employees = DB::table('tbluser')->where('sub_institute_id', $tenant)->count();

        switch ($gate) {
            case 'reporting_coverage':
                $n = DB::table('tbluser')->where('sub_institute_id', $tenant)
                    ->whereNotNull('reporting_manager_id')->where('reporting_manager_id', '>', 0)->count();
                return [$this->pct($n, $employees), $n, $employees];

            case 'task_hygiene':
                // MEASURED, NOT ASSUMED: `task` has no due_date or end_date
                // column. task_date is the only one that can carry a deadline,
                // and this definition reproduces the phase's known figure
                // exactly - 2,088 of 2,271 overdue platform-wide = 91.9%.
                //
                // The population is WORK that is not archived: a soft-deleted task is nobody's, and an ongoing responsibility (the organization owner's) is
                // never overdue and never finished, so counting it would only push the percentage up.
                $work = function () use ($tenant) {
                    $q = DB::table('task')->where('sub_institute_id', $tenant)->whereNull('deleted_at');
                    LinkedTaskService::whereNotOngoing($q, 'task');

                    return $q;
                };
                $d = $work()->count();
                // THE ONE OVERDUE RULE, in the organisation's own day (S1, 30 Dec 2026): TaskManagement\TaskOverdue. The old condition left out a task whose status was NULL (NOT IN with a NULL is never true) and
                // counted a paused one; the rule counts the first (a blank is open) and not the second.
                $overdue = $work()
                    ->whereRaw(TaskOverdue::sql('task'), [TaskOverdue::today((int) $tenant)])
                    ->count();
                return [$this->pct($d - $overdue, $d), $d - $overdue, $d];

            case 'capability_coverage':
                $n = UsableRatings::scope(DB::table('competency_kasba_rating'))->where('sub_institute_id', $tenant)
                    ->distinct()->count('user_id');
                return [$this->pct($n, $employees), $n, $employees];

            case 'jobrole_definition':
                // A COUNT. The value IS the numerator; there is no denominator
                // and the row records that with unit='count'.
                $n = DB::table('s_user_jobrole')->where('sub_institute_id', $tenant)->count();
                return [(float) $n, $n, 0];

            case 'course_mapping':
                $d = DB::table('sub_std_map')->where('sub_institute_id', $tenant)->count();
                $n = DB::table('sub_std_map')->where('sub_institute_id', $tenant)
                    ->whereNotNull('jobrole')->where('jobrole', '!=', '')->count();
                return [$this->pct($n, $d), $n, $d];
        }

        return [null, 0, 0];
    }

    private function pct(int $n, int $d): ?float
    {
        // NULL means NOT COMPUTABLE - an empty population, not a failing one.
        // A gate over zero courses is not "blocked"; there is nothing to judge.
        return $d === 0 ? null : round($n * 100 / $d, 2);
    }

    /**
     * Recompute every gate for one tenant. Returns the transitions that actually
     * occurred - the caller emits `readiness_gate.changed` ONLY for these.
     *
     * A nightly "still blocked" event for every gate in every tenant is exactly
     * the noise §2.2 rejects for `competency.gap_detected`.
     */
    public function recompute(int $tenant): array
    {
        $transitions = [];

        foreach (self::GATES as $key => $spec) {
            [$value, $num, $den] = $this->measure($key, $tenant);

            $row = DB::table('tenant_readiness_gate')
                ->where('sub_institute_id', $tenant)->where('gate_key', $key)->first();

            $was = $row->state ?? null;          // NULL = never computed
            $passes = (int) ($row->consecutive_passes ?? 0);

            $remedy = str_replace([':num', ':den'], [$num, $den], $spec['remedy']);

            if ($value === null) {
                /*
                 * Not computable. The row records the attempt and leaves value
                 * NULL - never-computed, which is not the same claim as zero.
                 *
                 * THE REMEDY IS STILL WRITTEN. It used to be passed as null
                 * here, which meant a brand-new tenant - the one case where the
                 * population is empty on every gate - saw a gate reading
                 * "blocked", no number, and NOTHING SAYING WHAT TO DO. The
                 * measurement being impossible is not a reason to withhold the
                 * one sentence that would let somebody make it possible.
                 */
                $this->write($tenant, $key, $spec, null, $was ?? 'blocked', 0, $row, $remedy);
                continue;
            }

            $passes = $value >= $spec['enable'] ? $passes + 1 : 0;
            $next = $this->nextState($was, $value, $passes, $spec, $row);

            $this->write($tenant, $key, $spec, $value, $next, $passes, $row, $remedy);

            if ($was !== null && $was !== $next) {
                $transitions[] = ['gate' => $key, 'from' => $was, 'to' => $next, 'value' => $value];
            }
        }

        return $transitions;
    }

    /**
     * THE ASYMMETRY, IN ONE PLACE. Read it as the answer to "can this turn a
     * feature off by itself?" - it cannot.
     */
    private function nextState(?string $was, float $value, int $passes, array $spec, ?object $row): string
    {
        // ON is automatic, but only after sustained_periods consecutive passes,
        // so a mid-import spike does not switch a feature on either.
        $sustained = (int) ($row->sustained_periods ?? 3);

        if ($value >= $spec['enable']) {
            if ($was === 'at_risk') {
                return 'ready';                 // recovery needs no acknowledgement
            }
            return $passes >= $sustained ? 'ready' : ($was ?? 'blocked');
        }

        if ($value < $spec['disable']) {
            // FALLING BELOW DOES NOT DISABLE. A ready gate enters at_risk and the
            // feature STAYS ON until a human acknowledges it in X-07c. Only a
            // gate that was never ready stays blocked.
            return in_array($was, ['ready', 'at_risk'], true) ? 'at_risk' : 'blocked';
        }

        // Between the two thresholds: hysteresis. A gate on the boundary holds
        // whatever it already was rather than flapping.
        return $was ?? 'blocked';
    }

    private function write(int $t, string $key, array $spec, ?float $value, string $state, int $passes, ?object $row, ?string $remedy): void
    {
        $atRisk = $row->at_risk_since ?? null;
        if ($state === 'at_risk' && $atRisk === null) {
            $atRisk = now();                    // the warning clock starts once
        } elseif ($state !== 'at_risk') {
            $atRisk = null;
        }

        DB::table('tenant_readiness_gate')->updateOrInsert(
            ['sub_institute_id' => $t, 'gate_key' => $key],
            [
                'state'              => $state,
                'unit'               => $spec['unit'],
                'value'              => $value,
                'enable_threshold'   => $spec['enable'],
                'disable_threshold'  => $spec['disable'],
                'consecutive_passes' => $passes,
                'at_risk_since'      => $atRisk,
                'remedy'             => $remedy,
                'computed_at'        => now(),
                'updated_at'         => now(),
                'created_at'         => $row->created_at ?? now(),
            ]
        );
    }

    /**
     * EVERY TENANT THAT EXISTS — not every tenant that already has gates.
     *
     * ── THE BUG THIS REPLACES ───────────────────────────────────────────────
     *
     * Three different tenant lists were in use for one feature. The scheduled
     * command read `tenant_readiness_gate` — the very table it was about to
     * write — so A TENANT WITH NO GATES COULD NEVER GET ANY. It is the
     * unmeasured-as-zero error in its purest form: the only organisations the
     * nightly job skipped were the ones that had never been measured.
     *
     * Measured, not assumed:
     *
     *     dev   5 of 15 tenants had no gate rows, including Fiber Valley
     *           (967 employees) and both tenants created since August.
     *     live  13 and 14 — THE ONLY TWO EVER CREATED THROUGH THE PRODUCT'S
     *           OWN SIGNUP ENDPOINT — had none, and never would have.
     *
     * And `recomputeAll()` read a third list (`tbluser`), so the method and the
     * command that were meant to do the same thing covered different tenants.
     * One rule now, here, used by both.
     *
     * ── WHY THE UNION ───────────────────────────────────────────────────────
     *
     * `school_setup` is the registry: on both databases every tenant with users
     * has a row in it, so it is the authoritative list. But live carries a gate
     * row for tenant 11, which is NOT in its registry — orphaned data from
     * before. Enumerating the registry alone would silently stop recomputing a
     * tenant that IS being recomputed today, so anything with existing gates is
     * unioned in and keeps its measurement.
     *
     * A soft-deleted tenant is excluded either way: `deleted_at` is a decision
     * somebody took, and a nightly job should not keep measuring past it.
     *
     * @return array<int,int>
     */
    public function tenantsToRecompute(): array
    {
        $registry = DB::table('school_setup')
            ->whereNull('deleted_at')
            ->pluck('id');

        $withGates = DB::table('tenant_readiness_gate')
            ->distinct()
            ->pluck('sub_institute_id');

        // Soft-deleted registry rows are excluded from BOTH sides - otherwise an
        // existing gate row would resurrect a tenant somebody deleted.
        $deleted = DB::table('school_setup')
            ->whereNotNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return collect($registry)->merge($withGates)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && !$deleted->has($id))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** Recompute every tenant. Gates are per tenant. */
    public function recomputeAll(): array
    {
        $out = [];

        foreach ($this->tenantsToRecompute() as $t) {
            $out[$t] = $this->recompute($t);
        }

        return $out;
    }
}
