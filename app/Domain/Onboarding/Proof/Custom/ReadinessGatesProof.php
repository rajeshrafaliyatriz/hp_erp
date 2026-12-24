<?php

namespace App\Domain\Onboarding\Proof\Custom;

use App\Domain\Onboarding\Proof\CustomProof;
use App\Domain\Onboarding\Proof\ProofContext;
use App\Domain\Onboarding\Proof\ProofResult;
use Illuminate\Support\Facades\DB;

/**
 * Is anything being held back by missing data? `tenant_readiness_gate` has one row per capability the organisation's data decides on. A gate is HELD BACK when its state is
 * `blocked`, it has a measured value, and that value is under the threshold to switch it on (the rule `NextStepsService` uses).
 *
 * Done when NONE is held back, and that includes an organisation that has no gate rows yet. The rows are made by a scheduled job (`readiness:recompute`, daily at 02:00)
 * and no screen can make them, so a step that stayed "to do" until the job had run would nag a person about something they cannot act on; the old dashboard checklist said
 * the same (no gate computed means nothing is held back). With no rows it reports no sentence and no numbers; with rows, `have` is the gates that are not held back and
 * `need` is all of them.
 */
final class ReadinessGatesProof implements CustomProof
{
    public function perUser(): bool
    {
        return false;
    }

    public function describe(): array
    {
        return ['tenant_readiness_gate' => ['sub_institute_id', 'state', 'value', 'enable_threshold']];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        $all = DB::table('tenant_readiness_gate')->where('sub_institute_id', $context->tenant);
        $total = (int) (clone $all)->count();

        $heldBack = (int) (clone $all)
            ->where('state', 'blocked')
            ->whereNotNull('value')
            ->whereColumn('value', '<', 'enable_threshold')
            ->count();

        $ready = $total - $heldBack;
        $noun = fn (int $n) => $n === 1 ? '1 capability' : "{$n} capabilities";

        // the screen reads "Found <this>": a count and what it counts, in either case
        return new ProofResult(
            $heldBack === 0,
            $total === 0 ? null : ($heldBack === 0 ? $noun($ready) . ' ready' : $noun($heldBack) . ' waiting on your data'),
            $total === 0 ? null : $ready,
            $total === 0 ? null : $total,
        );
    }
}
