<?php

namespace App\Http\Controllers\Api\Offboarding;

use App\Http\Controllers\Api\Offboarding\Concerns\ResolvesOffboardingContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\ExitAccessService;
use App\Services\Talent\ExitHandover;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE TWO DOORS ON AN EXIT CASE, AND THE HANDOVER LIST (S2 / E, 30 Dec 2026). The contract the screen is built against is `Docs/week-2026-12-28/evidence-s2/e-contract.md`.
 *
 *   GET  api/offboarding/cases/{id}/access                    the card: both doors, who closed them and when, and what each button may do         subject:hr_elevated
 *   GET  api/offboarding/cases/{id}/handover                  what is still with the person: tasks, people who report to them, interviews, approvals  subject:hr_elevated
 *   POST api/offboarding/cases/{id}/access/close-work         Door 1                                                                                 subject:record_owners
 *   POST api/offboarding/cases/{id}/access/switch-off-login   Door 2                                                                                 subject:record_owners
 *   POST api/offboarding/cases/{id}/access/restore            put both back, for an exit that was withdrawn                                         subject:record_owners
 *
 * The same two tiers as the rest of the exit case (reads for HR, an executive and an auditor; writes for the people who own the record). The case is looked up INSIDE the caller's own
 * organisation only, so another organisation's case is a plain 404. Every rule lives in `ExitAccessService`, which the daily command also uses, so a press and a run cannot disagree. The
 * caller's own id is passed down: nobody closes their own access.
 */
class ExitAccessController extends Controller
{
    use ResolvesOffboardingContext;

    public function __construct(private readonly ExitAccessService $service)
    {
    }

    /** GET /api/offboarding/cases/{id}/access */
    public function show(Request $request, $id)
    {
        $context = $this->offboardingContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $card = $this->service->card((int) $context['sub_institute_id'], (int) $id, (int) $context['user_id']);

        return $card === null ? $this->offboardingError('Exit case not found', 404) : $this->offboardingResponse($card);
    }

    /** GET /api/offboarding/cases/{id}/handover */
    public function handover(Request $request, $id)
    {
        $context = $this->offboardingContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $tenant = (int) $context['sub_institute_id'];
        $case = DB::table('talent_offboarding_cases')->where('sub_institute_id', $tenant)->where('id', (int) $id)->whereNull('deleted_at')->first(['id', 'employee_id']);
        if ($case === null) {
            return $this->offboardingError('Exit case not found', 404);
        }

        $person = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', (int) $case->employee_id)->first(['id', 'first_name', 'last_name']);
        if ($person === null) {
            return $this->offboardingError('Employee not found', 404);
        }

        $name = trim(trim((string) $person->first_name) . ' ' . trim((string) $person->last_name));

        return $this->offboardingResponse(app(ExitHandover::class)->forPerson($tenant, (int) $person->id, $name !== '' ? $name : 'This person'));
    }

    /** POST /api/offboarding/cases/{id}/access/close-work */
    public function closeWork(Request $request, $id)
    {
        return $this->act($request, (int) $id, fn (int $tenant, int $actor) => $this->service->closeWork($tenant, (int) $id, $actor));
    }

    /** POST /api/offboarding/cases/{id}/access/switch-off-login */
    public function switchOffLogin(Request $request, $id)
    {
        return $this->act($request, (int) $id, fn (int $tenant, int $actor) => $this->service->switchOffLogin($tenant, (int) $id, $actor));
    }

    /** POST /api/offboarding/cases/{id}/access/restore */
    public function restore(Request $request, $id)
    {
        return $this->act($request, (int) $id, fn (int $tenant, int $actor) => $this->service->restore($tenant, (int) $id, $actor));
    }

    /**
     * One button: resolve who is pressing it, run the service, and answer with the fresh card and one plain sentence (a refusal is the sentence and the status the service chose).
     *
     * @param  callable(int, int): array{ok: bool, status: int, changed: bool, message: string}  $action
     */
    private function act(Request $request, int $caseId, callable $action)
    {
        $context = $this->offboardingContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $tenant = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];

        $result = $action($tenant, $actor);
        if (! $result['ok']) {
            return $this->offboardingError($result['message'], $result['status']);
        }

        return $this->offboardingResponse($this->service->card($tenant, $caseId, $actor), $result['message']);
    }
}
