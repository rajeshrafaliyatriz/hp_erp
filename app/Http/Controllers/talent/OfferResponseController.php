<?php

namespace App\Http\Controllers\talent;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLinkService;
use App\Services\Talent\OfferStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A candidate answering their own offer. Public, unauthenticated, one offer wide.
 *
 * ── HOW IDENTITY WORKS HERE ─────────────────────────────────────────────────
 *
 * There is no token in the Sanctum sense and no session. The candidate's only
 * identifier is the link they were sent, and that link IS the authorisation: it
 * is a 64-character CSPRNG string whose sha256 is the unique key of exactly one
 * acceptance row. Possession of it proves nothing about who they are, only that
 * they received the message we sent to the address on the application - which is
 * the same assurance a password-reset link gives.
 *
 * That is why the surface is deliberately one offer wide. The token opens a
 * single row; it cannot be used to list anything, to reach another offer, or to
 * read the candidate's own application. The response carries only what the
 * candidate was already told in their offer letter.
 *
 * The tenant comes from the acceptance row, never from the request.
 *
 * Rate limited on both verbs - see the route declarations.
 */
class OfferResponseController extends Controller
{
    /**
     * How the acceptance service starts the sentence it answers when the candidate's address belongs to an account that is DISABLED (EmployeeFactory::findByEmail). That sentence is
     * written for HR ("HR must enable it, or change the e-mail ..."): the candidate can do neither, so the public route says something else (candidateWords).
     */
    private const DISABLED_ACCOUNT = 'An account with this e-mail address exists but is disabled.';

    public function __construct(
        private OfferLinkService $links,
        private OfferAcceptanceService $acceptance,
    ) {
    }

    /** GET /api/offer-response/{token} — what am I being offered? */
    public function show(Request $request, string $token)
    {
        $resolved = $this->links->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        $row = $resolved['row'];

        $offer = DB::table('talent_offers as o')
            ->leftJoin('talent_job_postings as p', function ($join) use ($row) {
                $join->on('p.id', '=', 'o.job_id')->where('p.sub_institute_id', '=', $row->sub_institute_id);
            })
            ->leftJoin('institute_detail as d', 'd.sub_institute_id', '=', 'o.sub_institute_id')
            ->where('o.id', $row->offer_id)
            ->where('o.sub_institute_id', $row->sub_institute_id)
            ->first([
                'o.id', 'o.position', 'o.salary', 'o.start_date', 'o.status', 'o.expires_at',
                'p.location', 'p.employment_type',
                'd.organization_name',
            ]);

        if (!$offer) {
            return $this->gone('not_found');
        }

        // An offer that a newer one replaced, that its requisition's delete closed (both are `expired`) or that HR rejected can no longer be answered: the candidate is told so before they
        // read a letter, its pay and a button that could only answer "can no longer be accepted".
        // A SENT offer past its last day (valid for 14 days) is closed too, though its stored status still says sent. An offer that was ACCEPTED in time keeps its page: what was decided stays
        // readable (`already_decided`), the calendar does not undo it.
        $inEffect = $row->decision === 'accepted' ? (string) $offer->status : OfferStatus::effective($offer);

        if (in_array($inEffect, ['expired', 'rejected'], true)) {
            return $this->gone('closed');
        }

        $application = DB::table('talent_job_applications')
            ->where('id', $row->application_id)
            ->where('sub_institute_id', $row->sub_institute_id)
            ->first(['first_name']);

        return response()->json([
            'status' => 1,
            'data' => [
                'organisation'   => $offer->organization_name,
                'candidate_name' => $application->first_name ?? null,
                'position'       => $offer->position,
                'salary'         => $offer->salary,
                'start_date'     => $offer->start_date,
                'location'       => $offer->location,
                'employment_type' => $offer->employment_type,
                'expires_at'     => $row->token_expires_at,
                'already_decided' => $row->decision !== 'pending' ? $row->decision : null,
            ],
        ], 200);
    }

    /** POST /api/offer-response/{token} — accept or decline. */
    public function respond(Request $request, string $token)
    {
        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:accepted,declined',
            'note'     => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => 'Please choose whether you are accepting or declining.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $resolved = $this->links->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        $row = $resolved['row'];

        $offer = DB::table('talent_offers')
            ->where('id', $row->offer_id)
            ->where('sub_institute_id', $row->sub_institute_id)
            ->first();

        if (!$offer) {
            return $this->gone('not_found');
        }

        $decision = $request->input('decision');
        $syear = (string) ($row->syear ?: date('Y'));

        // actorId is null: nobody inside the organisation did this. The audit trail
        // records 'candidate' as the channel rather than attributing the act to a
        // member of staff who was not involved.
        $result = $decision === 'accepted'
            ? $this->acceptance->accept($offer, (int) $row->sub_institute_id, $syear, null, 'candidate', $request->input('note'))
            : $this->acceptance->decline($offer, (int) $row->sub_institute_id, $syear, null, 'candidate', $request->input('note'));

        if (!$result['ok']) {
            return response()->json(['status' => 0, 'message' => $this->candidateWords($result['message'])], $result['status']);
        }

        // Burn the token only once the answer is safely recorded. A failure above
        // leaves the link usable, which is the right way round: a candidate who
        // hits an error must be able to try again.
        $this->links->markUsed((int) $row->id);

        $this->auditAnswer((string) $decision, $row, $offer);

        // "...and the team has been notified" is said only when it is so. A hire made by accepting records `employee.hired`, which the notification dispatcher reads (the new employee's
        // reporting manager and the recruiter of the application are told, in the app). A person who ALREADY had an account is adopted and no `employee.hired` is recorded, so there is
        // nobody to notify: the candidate is told only what is true (T-C16, 24 Dec 2026).
        $accepted = $decision === 'accepted';

        return response()->json([
            'status'  => 1,
            'message' => $accepted
                ? (!empty($result['created']) ? 'Thank you. Your acceptance has been recorded and the team has been notified.' : 'Thank you. Your acceptance has been recorded.')
                : $result['message'],
            'data'    => ['decision' => $decision],
        ], 200);
    }

    /**
     * THE CANDIDATE'S OWN ANSWER IS A LINE IN THE AUDIT LOG (closure run, 24 Dec 2026, I1). This route carries no staff token, so the coverage floor cannot see it: an accepted offer left
     * only the hire's own `employee.hired`, and a declined one nothing at all.
     *
     * Written with the Audit module's own API, the way a failed sign-in is: a person who is not signed in (`anonymous()`), whose NAME is in the sentence and in the detail
     * (`with.candidate`). Nothing else about the candidate is written: no e-mail address, no phone number, no note they typed. The organisation is the one on the link's own row, never
     * one from the request. ONE answer is one line: the key is the acceptance row and the decision, so a repeat of the same answer is the same line (and an answer given after HR has re-opened a
     * closed offer would be a line of its own). It never throws and never changes what the candidate is told: this type fails open.
     */
    private function auditAnswer(string $decision, object $row, object $offer): void
    {
        $application = DB::table('talent_job_applications')
            ->where('id', $row->application_id)
            ->where('sub_institute_id', $row->sub_institute_id)
            ->first(['first_name', 'last_name']);

        $name = trim(trim((string) ($application->first_name ?? '')) . ' ' . trim((string) ($application->last_name ?? '')));

        Audit::event($decision === 'accepted' ? 'recruitment.offer_accepted_by_candidate' : 'recruitment.offer_declined_by_candidate')
            ->tenant((int) $row->sub_institute_id)
            ->anonymous()
            ->subject('job_offer', (int) $offer->id, ($offer->position ?? '') !== '' ? (string) $offer->position : null)
            ->with($name !== '' ? ['candidate' => $name] : [])
            ->idempotency('recruitment.offer_answered:' . (int) $row->id . ':' . $decision)
            ->write();
    }

    /**
     * What the candidate reads of a refusal. Every sentence of the acceptance service goes through unchanged except the one for a disabled account, which tells HR what HR must do (the staff
     * route, `POST talent-offers/{id}/accept`, still shows it as it is).
     */
    private function candidateWords(string $message): string
    {
        return str_starts_with($message, self::DISABLED_ACCOUNT)
            ? 'We could not complete your acceptance online. Please contact the hiring team.'
            : $message;
    }

    /**
     * Every failure looks the same from outside.
     *
     * Unknown, expired and already-used all return 410 so the response cannot be
     * used to probe which tokens exist. The human-readable reason is for the page
     * to show a person, not for a machine to branch on.
     */
    private function gone(?string $reason)
    {
        $message = match ($reason) {
            'expired' => 'This link has expired. Please contact the hiring team for a new one.',
            'used'    => 'This link has already been used. If you need to change your answer, contact the hiring team.',
            'closed'  => 'This offer is no longer open.',
            default   => 'This link is not valid. Please check you copied the whole address, or contact the hiring team.',
        };

        return response()->json(['status' => 0, 'message' => $message, 'reason' => $reason], 410);
    }
}
