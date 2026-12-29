<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\talent\talent_jobpostingcontroller as JobPostings;
use App\Services\Talent\ApplicationTrackingService;
use App\Support\CandidateLink;
use App\Support\MailGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;

/**
 * The candidate's surface. Public, unauthenticated, deliberately narrow.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────
 *
 * The audit found the candidate had no surface at all: no screen, no login, no
 * way to apply. Every route in the product sat inside the authenticated layer,
 * so the only thing that ever reached a candidate was an emailed PDF they could
 * not reply to. Recruitment began with an application that somebody inside the
 * company had to type in on the candidate's behalf.
 *
 * ── HOW TENANCY WORKS HERE, AND WHY IT IS NOT THE USUAL DEFECT ──────────────
 *
 * Everywhere else in this codebase, taking the tenant from the request is the
 * bug: a token identifies its owner, so trusting a request parameter lets a
 * caller name somebody else's organisation.
 *
 * Here there is no token, by design - a candidate is not a user. The tenant is
 * resolved from the careers slug in the PATH, which is:
 *
 *   - the resource identifier itself, not a parameter alongside one;
 *   - uniquely indexed, so it resolves to exactly one organisation;
 *   - only ever used to SCOPE reads and to STAMP the tenant on a new
 *     application - never to widen access to anything already stored.
 *
 * What a caller can reach through it is bounded to: an organisation's display
 * name, its ACTIVE job postings, and the ability to add a row to
 * talent_job_applications. No candidate data is ever returned - not their own,
 * because without a login there is no "their own" to prove.
 *
 * Every route is rate limited. The application had no throttling anywhere before
 * this, so `throttle` on these routes is a new control, not an existing pattern.
 */
class CareersController extends Controller
{
    /*
     * The publish rule, the public column allow-list and the presenter now live
     * in ResolvesPublicCareers, because the hiring poster needs exactly the same
     * three and a copy of a security predicate is a predicate that drifts. The
     * behaviour here is unchanged - the methods moved, not their contents.
     */
    use \App\Http\Controllers\talent\Concerns\ResolvesPublicCareers;

    /** talent_candidates.source — VARCHAR + const, never ENUM. */
    public const CANDIDATE_SOURCES = ['careers', 'internal'];

    /**
     * GET /api/careers/{slug}
     * The organisation and its open roles.
     */
    public function organisation(Request $request, string $slug)
    {
        $org = $this->resolveOrganisation($slug);
        if (!$org) {
            return response()->json(['status' => 0, 'message' => 'Careers page not found.'], 404);
        }

        $postings = $this->openPostings($org->sub_institute_id)->get();

        return response()->json([
            'status' => 1,
            'data' => [
                'organisation' => [
                    'name'     => $org->organization_name,
                    'slug'     => $org->careers_slug,
                    'industry' => $org->industry_type,
                    'website'  => $org->organization_website,
                    'address'  => $org->address,
                ],
                'postings' => $postings->map(fn ($p) => $this->presentPosting($p))->values(),
                'total'    => $postings->count(),
            ],
        ], 200);
    }

    /**
     * GET /api/careers/{slug}/postings/{id}
     * One role, in full.
     */
    public function posting(Request $request, string $slug, $id)
    {
        $org = $this->resolveOrganisation($slug);
        if (!$org) {
            return response()->json(['status' => 0, 'message' => 'Careers page not found.'], 404);
        }

        // The tenant predicate is inside the lookup, so a posting belonging to a
        // different organisation is indistinguishable from one that does not exist.
        $posting = $this->openPostings($org->sub_institute_id)->where('p.id', (int) $id)->first();

        if (!$posting) {
            return response()->json(['status' => 0, 'message' => 'This role is no longer open.'], 404);
        }

        return response()->json([
            'status' => 1,
            'data'   => [
                'organisation' => ['name' => $org->organization_name, 'slug' => $org->careers_slug],
                'posting'      => $this->presentPosting($posting, true),
            ],
        ], 200);
    }

    /**
     * POST /api/careers/{slug}/postings/{id}/apply
     * A candidate applies, with no account and no login.
     */
    public function apply(Request $request, string $slug, $id)
    {
        $org = $this->resolveOrganisation($slug);
        if (!$org) {
            return response()->json(['status' => 0, 'message' => 'Careers page not found.'], 404);
        }

        $posting = $this->openPostings($org->sub_institute_id)->where('p.id', (int) $id)->first();
        if (!$posting) {
            return response()->json(['status' => 0, 'message' => 'This role is no longer open.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'first_name'       => 'required|string|max:100',
            'middle_name'      => 'nullable|string|max:100',
            'last_name'        => 'required|string|max:100',
            'email'            => 'required|email|max:255',
            'mobile'           => 'required|string|max:15',
            'current_location' => 'nullable|string|max:255',
            // What the CANDIDATE wants, beside what the posting offers. The
            // column has always existed; the public form never sent it.
            'employment_type'  => 'nullable|string|in:'
                . implode(',', JobPostings::EMPLOYMENT_TYPES),
            'work_mode'        => 'nullable|string|in:'
                . implode(',', JobPostings::WORK_MODES),
            'experience'       => 'nullable|string|max:100',
            'education'        => 'nullable|string|max:255',
            'expected_salary'  => 'nullable|numeric|min:0',
            'skills'           => 'nullable|string|max:2000',
            'certifications'   => 'nullable|string|max:2000',
            'resume'           => 'required|file|mimes:pdf,doc,docx|max:5120',
            // Keeping someone's CV for roles they have not applied for is a
            // separate thing from processing this application, so it is asked
            // separately and defaults to no.
            'consent_to_retain' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => 'Please check the highlighted fields.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // One application per person per role. Without a login this is the only
        // identity a candidate has, so it is also the only duplicate check
        // available - and it is friendlier than letting them apply twice and
        // wonder which one counted.
        $already = DB::table('talent_job_applications')
            ->where('sub_institute_id', $org->sub_institute_id)
            ->where('job_id', $posting->id)
            ->where('email', $request->input('email'))
            ->whereNull('deleted_at')
            ->exists();

        if ($already) {
            return response()->json([
                'status'  => 0,
                'message' => 'You have already applied for this role. We have your application.',
            ], 409);
        }

        $resumeUrl = null;
        try {
            // Wave 4 (slice S8b): ResumeStore names the file (the same readable prefix as before, organisation + posting + the moment, and a random end so two candidates who apply in the
            // same second can never overwrite each other) and stores it with the visibility the setting says; the address it answers is the one stored here until now.
            $resumeUrl = app(\App\Services\Talent\ResumeStore::class)->put($request->file('resume'), $org->sub_institute_id, [$posting->id, time()]);
        } catch (\Throwable $e) {
            // The CV is required, so a failed upload has to fail the application -
            // silently storing a candidate with no CV would look like success and
            // leave a recruiter with nothing to read.
            return response()->json([
                'status'  => 0,
                'message' => 'We could not upload your CV. Please try again.',
            ], 503);
        }

        // The person, kept once per organisation. A returning applicant updates
        // their record rather than arriving as a stranger with an unreachable CV.
        $candidateId = $this->upsertCandidate($org->sub_institute_id, $request, $resumeUrl);

        $applicationId = DB::table('talent_job_applications')->insertGetId([
            'job_id'           => $posting->id,
            'candidate_id'     => $candidateId,
            'first_name'       => $request->input('first_name'),
            'middle_name'      => $request->input('middle_name'),
            'last_name'        => $request->input('last_name'),
            'email'            => $request->input('email'),
            'mobile'           => $request->input('mobile'),
            'current_location' => $request->input('current_location'),
            'employment_type'  => $request->input('employment_type'),
            'work_mode'        => $request->input('work_mode'),
            'experience'       => $request->input('experience'),
            'education'        => $request->input('education'),
            'expected_salary'  => $request->input('expected_salary'),
            'skills'           => $request->input('skills'),
            'certifications'   => $request->input('certifications'),
            'resume_path'      => $resumeUrl,
            'applied_date'     => now(),
            // The vocabulary lives in one place; a public application enters the
            // pipeline exactly where an internally-typed one does.
            'status'           => talent_jobapplicationcontroller::STATUSES[0],
            // From the slug, which IS the resource - never from request input.
            'sub_institute_id' => $org->sub_institute_id,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        /*
         * The candidate's only way back to their own application.
         *
         * Minted even when the email cannot go out, and returned in the
         * response, so the page can show the link on screen rather than leaving
         * somebody with no route at all if mail is off for this organisation.
         */
        $tracking = app(ApplicationTrackingService::class)
            ->mint((int) $applicationId, (int) $org->sub_institute_id, $candidateId);

        $trackUrl = CandidateLink::to('careers/track', $tracking['token']);

        $emailed = false;
        if (!CandidateLink::pointsAtApi() && MailGate::allowedForTenant((int) $org->sub_institute_id)) {
            try {
                \App\Support\MailSender::mailer((int) $org->sub_institute_id, 'talent_recruitment')->raw(
                    'Hello ' . $request->input('first_name') . ",\n\n"
                    . 'Thank you for applying for ' . $posting->title . ' at '
                    . $org->organization_name . ".\n\n"
                    . "You can follow your application here at any time:\n\n"
                    . $trackUrl . "\n\n"
                    . 'This link is personal to you and works until '
                    . $tracking['expires_at']->format('j M Y') . ".\n",
                    function ($m) use ($request, $posting) {
                        $m->to($request->input('email'))
                          ->subject('We have your application: ' . $posting->title);
                    }
                );
                $emailed = true;
            } catch (\Throwable $e) {
                // A failed send must never lose the application or the link.
                Log::error('Application tracking email failed: ' . $e->getMessage());
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Thank you. Your application has been received.',
            'data'    => [
                'application_id' => $applicationId,
                'track_url'      => $trackUrl,
                'track_expires'  => $tracking['expires_at']->toDateString(),
                'emailed'        => $emailed,
            ],
        ], 201);
    }

    /**
     * Record the person behind the application, or update the one already there.
     *
     * Keyed on (tenant, sha256 of the lowercased email) — the address itself is
     * varchar(255) and an index on it would exceed live's 767-byte prefix cap.
     *
     * Consent is only ever RAISED here, never lowered: someone who said yes on a
     * previous application has not withdrawn it by leaving the box unticked on
     * the next one. Withdrawal is a deliberate act and belongs on its own path.
     */
    private function upsertCandidate(int $tenantId, Request $request, ?string $resumeUrl): int
    {
        $email = trim((string) $request->input('email'));
        $key = hash('sha256', mb_strtolower($email));
        $consent = (bool) $request->boolean('consent_to_retain');

        $existing = DB::table('talent_candidates')
            ->where('sub_institute_id', $tenantId)
            ->where('email_key', $key)
            ->first(['id', 'consent_to_retain', 'consent_at', 'applications_count']);

        $shared = [
            'first_name'       => $request->input('first_name'),
            'middle_name'      => $request->input('middle_name'),
            'last_name'        => $request->input('last_name'),
            'mobile'           => $request->input('mobile'),
            'current_location' => $request->input('current_location'),
            'experience'       => $request->input('experience'),
            'education'        => $request->input('education'),
            'expected_salary'  => $request->input('expected_salary'),
            'skills'           => $request->input('skills'),
            'certifications'   => $request->input('certifications'),
            'resume_path'      => $resumeUrl,
            'last_applied_at'  => now(),
            'updated_at'       => now(),
        ];

        if ($existing) {
            DB::table('talent_candidates')->where('id', $existing->id)->update($shared + [
                'consent_to_retain' => $existing->consent_to_retain || $consent ? 1 : 0,
                'consent_at'        => $existing->consent_at ?: ($consent ? now() : null),
                'applications_count' => (int) $existing->applications_count + 1,
            ]);

            return (int) $existing->id;
        }

        return (int) DB::table('talent_candidates')->insertGetId($shared + [
            'sub_institute_id'   => $tenantId,
            'syear'              => (string) ($request->input('syear') ?: date('Y')),
            'email'              => $email,
            'email_key'          => $key,
            'consent_to_retain'  => $consent ? 1 : 0,
            'consent_at'         => $consent ? now() : null,
            'source'             => self::CANDIDATE_SOURCES[0],
            'applications_count' => 1,
            'created_at'         => now(),
        ]);
    }

    /**
     * GET /api/careers/track/{token}
     *
     * One candidate's own application. PUBLIC and unauthenticated - the token IS
     * the credential, exactly as it is for the offer and assessment links.
     *
     * ── WHAT IT DELIBERATELY DOES NOT RETURN ────────────────────────────────
     *
     * No internal status string, no recruiter names, no interview feedback, no
     * other applications by the same person, and no assessment SCORE. The
     * candidate is shown a coarse stage and whether an assessment is waiting -
     * enough to know where they stand, nothing that belongs to the hiring team's
     * private deliberation.
     */
    public function track(Request $request, string $token)
    {
        $tracking = app(ApplicationTrackingService::class);
        $resolved = $tracking->resolve($token);

        if (!$resolved['row']) {
            // 410 and one message for unknown, expired and malformed alike, so
            // the endpoint cannot be used to test whether a token ever existed.
            return response()->json([
                'status'  => 0,
                'message' => 'This tracking link is no longer valid. '
                    . 'Links expire, and a new one replaces the last. '
                    . 'Ask the hiring team to send you a fresh one.',
            ], 410);
        }

        $link = $resolved['row'];

        $application = DB::table('talent_job_applications as a')
            ->leftJoin('talent_job_postings as p', function ($join) use ($link) {
                $join->on('p.id', '=', 'a.job_id')
                     ->where('p.sub_institute_id', '=', $link->sub_institute_id);
            })
            ->leftJoin('hrms_departments as d', function ($join) use ($link) {
                $join->on('d.id', '=', 'p.department_id')
                     ->where('d.sub_institute_id', '=', $link->sub_institute_id);
            })
            ->where('a.id', $link->application_id)
            ->where('a.sub_institute_id', $link->sub_institute_id)
            ->whereNull('a.deleted_at')
            ->first([
                'a.id', 'a.first_name', 'a.last_name', 'a.email', 'a.status', 'a.applied_date',
                'p.id as job_id', 'p.title as job_title', 'p.location', 'p.employment_type',
                'd.department as department_name',
            ]);

        if (!$application) {
            return response()->json([
                'status'  => 0,
                'message' => 'This tracking link is no longer valid.',
            ], 410);
        }

        $org = DB::table('institute_detail')
            ->where('sub_institute_id', $link->sub_institute_id)
            ->whereNull('deleted_at')
            ->first(['organization_name', 'careers_slug', 'organization_website']);

        $tracking->noteView((int) $link->id);

        /*
         * Whether an assessment is WAITING - never the score.
         *
         * A candidate who has been marked but not told the outcome must not read
         * it here before the recruiter has decided what to do with it.
         */
        // The CURRENT sittings only: an attempt that a retake replaced is the hiring team's record, not something the candidate is waiting on. A plan of several tests has one current sitting per test.
        $sittings = DB::table('talent_candidate_assessments')
            ->where('application_id', $application->id)
            ->where('sub_institute_id', $link->sub_institute_id)
            ->whereNull('deleted_at')
            ->when(\App\Services\Talent\RoundSchema::sittings(), fn ($q) => $q->whereNull('superseded_at'))
            ->orderBy('id')
            ->get(['status', 'token_expires_at', 'submitted_at']);
        $waiting = $sittings->first(fn ($sitting) => in_array($sitting->status, ['invited', 'started'], true));
        $assessment = $sittings->isEmpty() ? null : (object) [
            // 'waiting' is the only state that asks anything of them: a test they have been sent and have not handed in
            'waiting'    => $waiting !== null,
            'submitted'  => $sittings->contains(fn ($sitting) => $sitting->submitted_at !== null),
            'expires_at' => ($waiting ?? $sittings->last())->token_expires_at,
        ];

        // Whether an offer is out. The letter itself stays behind its own link.
        // Only an offer that was actually SENT is out: a draft (still awaiting sign-off, or not yet mailed) and a rejected or expired one are not something
        // the candidate has been given, so the tracking page must not announce them.
        $offer = DB::table('talent_offers')
            ->where('application_id', $application->id)
            ->where('sub_institute_id', $link->sub_institute_id)
            ->where(function ($q) use ($link) {
                // out = sent AND not past its last day (an offer is valid for 14 days): one that ran out is not something the candidate can still answer, so it is not announced
                $q->where(fn ($out) => \App\Services\Talent\OfferStatus::whereStillValid($out->where('status', 'sent'), 'talent_offers.expires_at'))->orWhereExists(function ($sub) use ($link) {
                    $sub->select(DB::raw(1))->from('talent_offer_acceptances as x')
                        ->whereColumn('x.offer_id', 'talent_offers.id')
                        ->where('x.sub_institute_id', $link->sub_institute_id)
                        ->whereIn('x.decision', ['accepted', 'declined'])
                        ->whereNull('x.deleted_at');
                });
            })
            ->orderByDesc('id')
            ->first(['id', 'position', 'start_date', 'status']);

        // "Responded" comes from talent_offer_acceptances. talent_offers.status is an ENUM that can never hold 'accepted' or 'declined', so reading it for
        // those values (as this did) made `responded` permanently false.
        $offerResponded = $offer && DB::table('talent_offer_acceptances')
            ->where('offer_id', $offer->id)
            ->where('sub_institute_id', $link->sub_institute_id)
            ->whereIn('decision', ['accepted', 'declined'])
            ->whereNull('deleted_at')
            ->exists();

        return response()->json([
            'status' => 1,
            'data' => [
                'candidate' => [
                    'name'  => trim($application->first_name . ' ' . $application->last_name),
                    'email' => $application->email,
                ],
                'organisation' => [
                    'name'    => $org->organization_name ?? null,
                    'slug'    => $org->careers_slug ?? null,
                    'website' => $org->organization_website ?? null,
                ],
                'application' => [
                    'reference'    => 'APP-' . str_pad((string) $application->id, 6, '0', STR_PAD_LEFT),
                    'job_id'       => $application->job_id ? (int) $application->job_id : null,
                    'job_title'    => $application->job_title,
                    'department'   => $application->department_name,
                    'location'     => $application->location,
                    'employment_type' => $application->employment_type,
                    'applied_date' => $application->applied_date,
                ],
                'timeline' => $tracking->timeline($application->status, (int) $link->sub_institute_id),
                'assessment' => $assessment ? [
                    'waiting'    => $assessment->waiting,
                    'submitted'  => $assessment->submitted,
                    'expires_at' => $assessment->expires_at,
                ] : null,
                'offer' => $offer ? [
                    'position'   => $offer->position,
                    'start_date' => $offer->start_date,
                    'responded'  => (bool) $offerResponded,
                ] : null,
                'expires_at' => $link->expires_at,
            ],
        ], 200);
    }

    /** Shape a posting for public consumption. */
}
