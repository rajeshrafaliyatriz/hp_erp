<?php

namespace App\Http\Controllers\Api\Offboarding;

use App\Http\Controllers\Api\Offboarding\Concerns\ResolvesOffboardingContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\FinalDuesDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE DRAFT FINAL DUES OF AN EXIT CASE (S2 / D, 30 Dec 2026): `GET api/offboarding/cases/{id}/final-dues`. Contract: `Docs/week-2026-12-28/evidence-s2/e-contract.md`, section 5.
 *
 * READ-ONLY (no write verb exists for it), and only for the people who own the record (`subject:record_owners`: administrator, HR manager, HR executive), NOT the wider read tier of the rest of
 * the exit case: an executive or an auditor sees an exit, but a person's money is HR's. The case is looked up INSIDE the caller's own organisation only, so another organisation's case is a
 * plain 404. The calculation is `FinalDuesDraft`, which writes nothing and never guesses money.
 */
class FinalDuesController extends Controller
{
    use ResolvesOffboardingContext;

    private const WITHDRAWN_WORDS = ['withdrawn', 'cancelled'];

    public function show(Request $request, $id)
    {
        $context = $this->offboardingContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $tenant = (int) $context['sub_institute_id'];
        $case = DB::table('talent_offboarding_cases')->where('sub_institute_id', $tenant)->where('id', (int) $id)->whereNull('deleted_at')->first();
        if ($case === null) {
            return $this->offboardingError('Exit case not found', 404);
        }

        // a withdrawn exit is over: nobody leaves, so nothing is due
        if (in_array(strtolower(trim((string) $case->status)), self::WITHDRAWN_WORDS, true)) {
            return $this->offboardingError('This exit was withdrawn, so there are no final dues.', 422);
        }

        return $this->offboardingResponse(app(FinalDuesDraft::class)->forCase($tenant, $case));
    }
}
