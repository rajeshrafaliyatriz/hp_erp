<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Support\CandidateLink;
use App\Services\Talent\OfferStatus;
use App\Services\Talent\OfferApprovalWorkflow;
use App\Services\Talent\OfferLetterRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\talent\TalentOffer;
use App\Models\talent\talent_jobapplication;
use App\Models\talent\talent_jobposting;
use App\Models\settings\organizationDetails;
use App\Models\auth\tbluserModel;
use App\Mail\OfferLetterMail;
use Barryvdh\DomPDF\Facade\Pdf as PDF;

class TalentOfferController extends Controller
{
    use ResolvesApiIdentity;
    use \App\Http\Controllers\Concerns\ResolvesG2gActor;

    public function __construct(
        private \App\Services\HRMS\EmployeeFactory $employees,
        private \App\Services\Talent\OfferAcceptanceService $acceptance,
        private \App\Services\Talent\OfferLinkService $links,
    ) {
    }

    /**
     * A candidate's answer to an offer.
     *
     * VARCHAR + const, never ENUM - talent_offers.status is a real MySQL ENUM and
     * that is exactly why acceptance could not be recorded on it.
     */
    public const DECISIONS = ['pending', 'accepted', 'declined'];

    /**
     * The ACTING user, resolved from the token and never from the request.
     *
     * G-SEC-12. created_by / updated_by were taken from request input, so a caller
     * could attribute their own write to another user and the audit trail would
     * record it as fact. A leak exposes data; this corrupts the record of who did
     * what - the evidence you would rely on when investigating a leak.
     *
     * Blocks the event store: actor_id on every event has to be trustworthy or the
     * store inherits a corrupted audit trail on day one.
     *
     * Same shape as payrollActorId (D-004): token first, session fallback.
     */


    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $type = $request->input('type');

        // Allow execution only if request type is API
        if ($type !== "API") {
            return response()->json(['message' => 'Invalid request type'], 400);
        }

        // Check and validate token
        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = PersonalAccessToken::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $sub_institute_id = $this->apiTenantId($request);

        // Fetch organization details
        $org = organizationDetails::where('sub_institute_id', $sub_institute_id)->first();

        // Fetch job posting to get created_by
        $job = talent_jobposting::where('id', $request->job_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $signerUser = null;
        if ($job && $job->created_by) {
            $signerUser = tbluserModel::find($job->created_by);
        }

        // Validation rules
        $validator = Validator::make($request->all(), [
            'application_id' => 'required|exists:talent_job_applications,id',
            'job_id' => 'required|exists:talent_job_postings,id',
            'position' => 'required|string|max:255',
            'salary' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'sub_institute_id' => 'required|integer',
            'user_id' => 'required|integer',
            /*
             * AN ID, NOT A STRING - and it must exist.
             *
             * The column is bigint(20) unsigned, but this rule was
             * `nullable|string` while the field was a free-text box asking HR to
             * type a raw user id. A recruiter typing a NAME instead would error
             * on the app host (STRICT_TRANS_TABLES) and, on LIVE - which is not
             * strict - be silently coerced to 0: an offer letter reporting to
             * employee zero. That is the same failure as F-73 and F-78, a
             * plausible value from the wrong space written into an id column.
             *
             * The picker makes it unreachable from the UI; this makes it
             * unreachable from the API, which is where it has to be closed.
             */
            'reportmanager' => 'nullable|integer|exists:tbluser,id',
            'punchintime' => 'nullable|date_format:H:i',
            'punchouttime' => 'nullable|date_format:H:i',
            /*
             * A LETTER TEMPLATE OF THIS ORGANISATION, AND AN ACTIVE ONE.
             *
             * The offer form always posted template_id and nothing read it. It now chooses the wording of the letter (OfferLetterRenderer), so the id has to be one
             * the caller may use: it must exist in talent_offer_templates, belong to the caller's own organisation (an id from another organisation's list would put
             * their wording into this letter) and not be archived (archiving only hides a template from the picker; it is checked here, on the way in, and an offer
             * that already chose a template keeps rendering from it). Empty is the standard letter.
             */
            'template_id' => ['nullable', 'integer', Rule::exists('talent_offer_templates', 'id')
                ->where('sub_institute_id', $sub_institute_id)
                ->where('status', 1)],
        ], [
            'template_id.integer' => "Choose one of this organisation's letter templates.",
            'template_id.exists' => "Choose one of this organisation's letter templates.",
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->messages()->first()
            ], 422);
        }

        // HR's own choice of the last day the offer can be accepted (`expires_at` as a date, or `valid_days` 1 to 90), checked before anything is written. Without one, the offer is valid for
        // 14 days from the day it is SENT (sendOfferLetter).
        [$lastDay, $lastDayProblem] = OfferStatus::requestedLastDay($request->input('expires_at'), $request->input('valid_days'));
        if ($lastDayProblem !== null) {
            return response()->json(['status' => 0, 'message' => $lastDayProblem], 422);
        }

        $application = talent_jobapplication::where('id', $request->application_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $job = talent_jobposting::where('id', $request->job_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->first();

        if (!$application || !$job) {
            return response()->json(['message' => 'Application or job posting not found'], 404);
        }

        if ((int) $application->job_id !== (int) $job->id) {
            return response()->json(['message' => 'Application does not belong to this job posting'], 422);
        }

        // An offer is made to someone still in the running. A rejected candidate gets none; a candidate whose offer was already accepted is an employee - a second offer
        // would, and used to, delete the first one's rows (the acceptance included) while the employee stayed.
        if (strcasecmp((string) $application->status, 'Rejected') === 0) {
            return response()->json(['message' => 'This candidate was rejected, so an offer cannot be made.'], 422);
        }
        if ($application->hasAcceptedOffer()) {
            return response()->json(['message' => 'This candidate already accepted an offer and is an employee.'], 422);
        }

        if ($request->filled('reportmanager') && !tbluserModel::where('id', $request->reportmanager)
            ->where('sub_institute_id', $sub_institute_id)
            ->exists()) {
            return response()->json(['message' => 'Reporting manager not found'], 404);
        }

        try {
            // Create new talent offer entry
            $offer = new TalentOffer([
                'application_id' => $request->application_id,
                'job_id' => $request->job_id,
                'position' => $request->position,
                'salary' => $request->salary,
                'start_date' => $request->start_date,
                'notes' => $request->notes,
                'sub_institute_id' => $sub_institute_id,
                'created_by' => $this->g2gActorId($request),
                'reportmanager' => $request->reportmanager,
                'punchintime' => $request->punchintime,
                'punchouttime' => $request->punchouttime,
                // validated above: an active template of this organisation, or nothing (the standard letter). Kept on the offer so a letter made later
                // (after an approval chain, or again) is made from the same template.
                'template_id' => $request->filled('template_id') ? (string) (int) $request->template_id : null,
                // HR's own last day, kept on the offer from the start so that an offer held for sign-off is still valid until the day HR chose when it is sent later. Empty = the default at the send.
                'expires_at' => $lastDay,
                'status' => 'draft', // default status
            ]);

            // ONE transaction for the new offer and the closing of the earlier ones: a failure while closing them used to leave the new offer saved beside the old ones that were
            // meant to give way to it (two open offers for one candidate), or the old ones closed with no new offer.
            $saved = DB::transaction(function () use ($offer, $request, $sub_institute_id) {
                if (!$offer->save()) {
                    return false;
                }

                // Set updated_at to null for new records
                DB::table('talent_offers')->where('id', $offer->id)->update(['updated_at' => null]);

                // A newer offer SUPERSEDES the earlier open ones: they can no longer be accepted (expired), but they stay - rows, letters and links - as the record of what
                // was offered. This used to DELETE the old rows (and their letters), which the foreign key from talent_offer_acceptances turned into deleting a recorded answer.
                $supersededIds = TalentOffer::where('application_id', $request->application_id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->where('id', '!=', $offer->id)
                    ->whereIn('status', ['draft', 'sent'])
                    ->pluck('id');
                if ($supersededIds->isNotEmpty()) {
                    TalentOffer::whereIn('id', $supersededIds)->update(['status' => 'expired']);
                    // an offer that was waiting for sign-off must not stay approvable
                    foreach ($supersededIds as $supersededId) {
                        app(OfferApprovalWorkflow::class)->closeOpenSteps((int) $supersededId);
                    }
                }

                return true;
            });

            if ($saved) {
                // Creating the offer is what moves the candidate to Offered (forward only), not something each screen has to remember to send.
                $application->advanceTo('Offered');

                /*
                 * ROUND 4. HOLD THE SEND WHEN A PLATFORM CHAIN IS ACTIVE.
                 *
                 * `talent.recruitment.offer` is "sign-off before an offer is
                 * sent" — and until this, store() created AND emailed an
                 * offer in one action with no internal sign-off of any kind.
                 * A tenant with an active chain now gets the offer created as
                 * 'draft' and the chain opened, with the PDF/link/email block
                 * below deferred to decideOffer() once the chain approves.
                 * Every other tenant is completely unchanged — openFor()
                 * opens nothing and this falls straight through.
                 */
                $offerWorkflow = app(\App\Services\Talent\OfferApprovalWorkflow::class);
                $chainOpened = $offerWorkflow->openFor(
                    (int) $offer->id,
                    (int) $sub_institute_id,
                    $offerWorkflow->conditionContextFor($offer->salary)
                );

                if ($chainOpened !== []) {
                    return response()->json([
                        'status' => 1,
                        'message' => 'Talent offer created and awaiting approval before it is sent to the candidate.',
                        'data' => $offer,
                        'mail' => ['sent' => false],
                    ], 200);
                }

                $application = talent_jobapplication::find($offer->application_id);
                $sendResult = $this->sendOfferLetter($offer, $application, $org, $signerUser, (int) $sub_institute_id, $request);

                if ($sendResult['link_error'] !== null) {
                    return response()->json([
                        'status' => 0,
                        'message' => 'The offer was saved, but the candidate\'s accept/decline link could not '
                            . 'be generated after 2 attempts, so the email was not sent. Please try sending '
                            . 'this offer again.',
                        'data' => $offer,
                    ], 500);
                }

                return response()->json([
                    'status' => 1,
                    'message' => $sendResult['mailed']
                        ? 'Talent offer created and emailed to the candidate.'
                        // An empty reason means mail is allowed for this organisation but the send itself failed: say that, not "()".
                        : 'Talent offer created. Email was not sent'
                            . (($mailGateReason = \App\Support\MailGate::reasonForTenant($sub_institute_id)) ? ' (' . $mailGateReason . ')' : ' (the mail server did not accept it)')
                            . '. Use "Send / copy candidate link" on the offer to hand it over.',
                    'data' => $offer,
                    'mail' => ['sent' => $sendResult['mailed']],
                ], 200);
            }

            return response()->json(['message' => 'Failed to save offer'], 500);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 0,
                'error' => $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Generate the PDF, mint the candidate's accept/decline link, and email
     * the offer letter. Extracted verbatim from store()'s own inline block
     * (Round 4) so the identical real side effects can be triggered from two
     * places: store() itself when no approval chain is active (unchanged
     * behaviour), and decideOffer() once a chain reaches final approval.
     *
     * Returns the outcome rather than a response directly, so each caller
     * shapes its own HTTP response around the same real work.
     *
     * @return array{mailed: bool, link_error: ?string}
     */
    private function sendOfferLetter(
        TalentOffer $offer,
        ?talent_jobapplication $application,
        object $org,
        ?tbluserModel $signerUser,
        int $sub_institute_id,
        Request $request
    ): array {
        if (!$application || !$application->email) {
            return ['mailed' => false, 'link_error' => null];
        }

        // Prepare data for blade view
        $userName = $application->first_name . ' ' . $application->last_name;
        $deadlineDate = $offer->start_date ? \Carbon\Carbon::parse($offer->start_date)->subDays(3)->format('F j, Y') : now()->addDays(7)->format('F j, Y');
        // A detail nobody has filled in (the author of the posting, the organisation's address and registration number) is EMPTY in the letter, never a stand-in word. It is an empty
        // string and not null: the letter's view prints a sample word of its own ("Address", "Signer Name") for a null.
        $signerName = $signerUser ? ($signerUser->first_name . ' ' . ($signerUser->middle_name ? $signerUser->middle_name . ' ' : '') . $signerUser->last_name) : '';

        $data = [
            'candidate_name' => $userName,
            'position' => $offer->position,
            'start_date' => $offer->start_date ? \Carbon\Carbon::parse($offer->start_date)->format('F d, Y') : null,
            'salary' => $offer->salary,
            'deadline' => $deadlineDate,
            'company_name' => $org->legal_name ?? 'Company Name',
            'company_address' => $org->registered_address ?? '',
            'cin' => $org->cin ?? '',
            'signer_name' => $signerName,
            'mobile_no' => $org->mobile_no ?? null,
            'country_code' => $org->country_code ?? '+91',
            'email' => $org->email ?? null,
            'website' => $org->website ?? null,
        ];

        // Render the letter: the organisation's template when the offer chose one, the standard letter otherwise
        $html = OfferLetterRenderer::html($offer, $data);

        // Generate PDF
        $pdf = PDF::loadHTML($html);
        $fileName = 'offer_letter_' . $offer->id . '_' . str_replace(' ', '_', $userName) . '.pdf';
        $pdfPath = storage_path('app/public/' . $fileName);
        $pdf->save($pdfPath);

        // Store PDF in DigitalOcean Space
        try {
            $file_path = 'public/offerLetter/' . $fileName;
            Log::info('Attempting to store offer letter: ' . $file_path);
            $result = Storage::disk('digitalocean')->put($file_path, file_get_contents($pdfPath), 'public', [
                'Cache-Control' => 'max-age=0, no-cache, no-store'
            ]);
            Log::info('Storage result: ' . ($result ? 'success' : 'failed'));
        } catch (\Exception $e) {
            Log::error('Failed to store offer letter in DigitalOcean: ' . $e->getMessage());
        }

        if (isset($result) && $result) {
            $url = 'https://' . env('DO_SPACES_BUCKET') . '.' . env('DO_SPACES_REGION') . '.digitaloceanspaces.com/' . $file_path;
            $offer->offer_letter_url = $url;
            $offer->save();
        }

        // MINT THE ACCEPT LINK BEFORE SENDING — see the original inline note
        // (still true here) on why this happens outside the mail gate and
        // why one retry (CRA-007) before giving up.
        $responseUrl = null;
        $linkExpires = null;
        $mintError = null;

        for ($mintAttempt = 1; $mintAttempt <= 2; $mintAttempt++) {
            try {
                $minted = $this->links->mint(
                    $offer,
                    $sub_institute_id,
                    (string) ($request->input('syear') ?: date('Y')),
                    $this->g2gActorId($request),
                    $application->email
                );
                $responseUrl = CandidateLink::to('offer', $minted['token']);
                $linkExpires = $minted['expires_at'];
                $mintError = null;
                break;
            } catch (\Throwable $e) {
                $mintError = $e;
                Log::error('Offer link could not be minted (attempt ' . $mintAttempt . ' of 2): ' . $e->getMessage());
            }
        }

        if ($mintError !== null) {
            return ['mailed' => false, 'link_error' => 'link_mint_failed'];
        }

        if ($responseUrl !== null && CandidateLink::pointsAtApi()) {
            Log::warning('Offer response link suppressed: FRONTEND_URL is not set, so '
                . 'the link would point at the API and not open.');
            $responseUrl = null;
            $linkExpires = null;
        }

        $mailed = false;

        if (\App\Support\MailGate::allowedForTenant($sub_institute_id)) {
            try {
                \App\Support\MailSender::mailer($sub_institute_id, 'talent_recruitment')->to($application->email)->send(new OfferLetterMail(
                    $offer,
                    $pdfPath,
                    trim($application->first_name . ' ' . $application->last_name),
                    $org->legal_name ?? null,
                    $responseUrl,
                    $linkExpires
                ));
                $offer->status = 'sent';
                $offer->sent_at = now();
                // VALID FOR 14 DAYS (24 Dec 2026): the last day it can be accepted is the day 14 days after it is sent, unless HR chose another day (kept: a value set earlier is never overwritten).
                if (empty($offer->expires_at)) {
                    $offer->expires_at = OfferStatus::lastDayFor();
                }
                $offer->save();
                $mailed = true;
            } catch (\Throwable $e) {
                Log::error('Offer letter email failed: ' . $e->getMessage());
            }
        }

        // Workflows (finish run D11): the offer reached the candidate (ids and the word "sent" only; never fails the send).
        if ($mailed) {
            \App\Services\Talent\RecruitmentEvents::offerSent($offer, $this->g2gActorId($request), $request);
        }

        return ['mailed' => $mailed, 'link_error' => null];
    }

    /**
     * POST /api/talent-offers/{id}/decision
     *
     * The internal sign-off `talent.recruitment.offer` declares — distinct
     * from accept()/reject() above, which are the CANDIDATE's own answer.
     * Only reachable when a real step is awaiting a decision; a tenant with
     * no active chain has no steps, so this always 422s for them, the same
     * as every other unenforced tenant's request would if it somehow called
     * an endpoint this build did not expose before Round 4.
     */
    public function decideOffer(Request $request, $id)
    {
        $type = $request->input('type');
        if ($type !== "API") {
            return response()->json(['message' => 'Invalid request type'], 400);
        }

        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = \App\Support\PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $user = $accessToken->tokenable;
        $sub_institute_id = $this->apiTenantId($request) ?? $user->sub_institute_id;

        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:approve,reject',
            'remarks' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $offer = TalentOffer::where('id', $id)->where('sub_institute_id', $sub_institute_id)->first();
        if (!$offer) {
            return response()->json(['status' => 0, 'message' => 'Offer not found'], 404);
        }

        // Only an open draft is waiting for sign-off. An offer that a newer one replaced (expired) or that was closed (rejected) must not be revived and emailed by a late approval.
        if ($offer->status !== 'draft') {
            return response()->json(['status' => 0, 'message' => 'This offer is ' . $offer->status . ' and is no longer waiting for approval.'], 422);
        }

        $workflow = app(\App\Services\Talent\OfferApprovalWorkflow::class);
        $current = $workflow->currentStep((int) $id);

        if ($current === null) {
            return response()->json([
                'status' => 0,
                'message' => 'This offer has no approval step awaiting a decision.',
            ], 422);
        }

        $actorId = $this->g2gActorId($request);
        $actorRoleKey = \App\Support\RoleKey::forUserId((int) $actorId);

        if (!$workflow->roleMayDecide($current, $actorRoleKey, (int) $actorId)) {
            return response()->json([
                'status' => 0,
                'message' => 'You are not the approver for this step.',
            ], 403);
        }

        // The same rule a requisition has (decideRequisition): nobody but the administrator signs off what they created themselves. The approval engine matches a step by role
        // only, so without this the HR person who made an offer could approve it whenever the chain named their role.
        if ($actorRoleKey !== 'administrator' && !empty($offer->created_by) && (int) $offer->created_by === (int) $actorId) {
            return response()->json([
                'status' => 0,
                'message' => 'You created this offer, so someone else has to approve it.',
            ], 403);
        }

        $decision = $request->input('decision') === 'approve' ? 'approved' : 'rejected';

        $progress = $workflow->recordDecision(
            (int) $id,
            $current,
            $decision,
            ['user_id' => (int) $actorId],
            $request->input('remarks')
        );

        if (!empty($progress['conflict'])) {
            return response()->json([
                'status' => 0,
                'message' => 'Somebody else just decided this step. Refresh and try again.',
            ], 409);
        }

        if (!$progress['final']) {
            return response()->json([
                'status' => 1,
                'message' => "Step {$progress['step']} of {$progress['of']} decided. Now awaiting {$progress['next']}.",
            ]);
        }

        if ($decision === 'rejected') {
            $offer->status = 'rejected';
            $offer->save();

            return response()->json([
                'status' => 1,
                'message' => 'Offer rejected internally. It was not sent to the candidate.',
            ]);
        }

        // Approved, and the chain just finished — actually send it now.
        $org = organizationDetails::where('sub_institute_id', $sub_institute_id)->first();
        $job = talent_jobposting::find($offer->job_id);
        $signerUser = ($job && $job->created_by) ? tbluserModel::find($job->created_by) : null;
        $application = talent_jobapplication::find($offer->application_id);

        $sendResult = $this->sendOfferLetter($offer, $application, $org, $signerUser, (int) $sub_institute_id, $request);

        if ($sendResult['link_error'] !== null) {
            return response()->json([
                'status' => 0,
                'message' => 'The offer was approved, but the candidate\'s accept/decline link could not be '
                    . 'generated after 2 attempts, so the email was not sent. Try sending it again.',
                'data' => $offer,
            ], 500);
        }

        return response()->json([
            'status' => 1,
            'message' => $sendResult['mailed']
                ? 'Offer approved and emailed to the candidate.'
                : 'Offer approved. Email was not sent (' . \App\Support\MailGate::reasonForTenant($sub_institute_id) . ').',
            'data' => $offer,
            'mail' => ['sent' => $sendResult['mailed']],
        ]);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $type = $request->input('type');

        // Allow execution only if request type is API
        if ($type !== "API") {
            return response()->json(['message' => 'Invalid request type'], 400);
        }

        // Check and validate token
        $token = $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = \App\Support\PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        $user = $accessToken->tokenable;
        $sub_institute_id = $this->apiTenantId($request) ?? $user->sub_institute_id;

        if (!$sub_institute_id) {
            return response()->json(['message' => 'sub_institute_id not provided'], 400);
        }

        try {
            // An offer keeps its row when its requisition is deleted (talent_offers has no deleted_at), but the application it was made for is deleted with it: the list
            // must not show an offer with nobody behind it.
            $offers = TalentOffer::where('sub_institute_id', $sub_institute_id)
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))->from('talent_job_applications as deleted_application')
                        ->whereColumn('deleted_application.id', 'talent_offers.application_id')
                        ->whereNotNull('deleted_application.deleted_at');
                })
                ->get();

            /*
             * The presented status, not the stored one.
             *
             * talent_offers.status is ENUM('draft','sent','rejected','expired') and
             * cannot hold 'accepted', so acceptance lives in talent_offer_acceptances
             * and is folded in here. The frontend already maps 'accepted' -> Accepted
             * (use-recruitment.ts:139-146) and already counts it in the Offers KPI, so
             * nothing downstream needs to change for the badge to flip.
             */
            $accepted = OfferStatus::accepted((int) $sub_institute_id);

            $offers->each(function ($offer) use ($accepted) {
                if ($accepted->has($offer->id)) {
                    $offer->status = 'accepted';
                    $offer->accepted_employee_id = $accepted->get($offer->id);

                    return;
                }

                // A SENT offer past its last day is expired in effect (an offer is valid for 14 days): shown as such, though nothing is stored.
                $offer->status = OfferStatus::effective($offer);
            });

            /*
             * ROUND 4 FOLLOW-UP. Surface the chain a draft offer is actually
             * waiting on, so the frontend can offer decideOffer() instead of
             * leaving a gated draft with no visible way forward. `null` for
             * every offer with no active chain — completely unchanged for
             * every unenforced tenant.
             */
            $offerWorkflow = app(\App\Services\Talent\OfferApprovalWorkflow::class);
            $offers->each(function ($offer) use ($offerWorkflow) {
                $offer->approval = null;
                if ($offer->status !== 'draft') {
                    return;
                }
                $steps = $offerWorkflow->stepsFor((int) $offer->id);
                if ($steps === []) {
                    return;
                }
                $current = $offerWorkflow->currentStep((int) $offer->id);
                $offer->approval = [
                    'pending' => $current !== null,
                    'step_name' => $current['step_name'] ?? null,
                    'approver_role' => $current['approver_role'] ?? null,
                    'step' => $current['step_order'] ?? null,
                    'of' => count($steps),
                ];
            });

            return response()->json([
                'status' => 1,
                'message' => 'Offers retrieved successfully!',
                'data' => $offers
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 0,
                'error' => $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Reject a talent offer.
     */
    public function reject(Request $request, $id)
    {
        $type = $request->input('type');

        // Allow execution only if request type is API
        if ($type !== "API") {
            return response()->json(['message' => 'Invalid request type'], 400);
        }

        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        try {
            // The tenant predicate belongs in the lookup. Before Sprint 1 this was
            // TalentOffer::find($id), so any token from any organisation could reject
            // any offer by id and cascade that rejection onto the application.
            $offer = TalentOffer::where('id', $id)
                ->where('sub_institute_id', $tenantId)
                ->first();

            if (!$offer) {
                return response()->json([
                    'status' => 0,
                    'message' => 'Offer not found'
                ], 404);
            }

            // An offer the candidate (or HR for them) already accepted has produced an employee. Rejecting it now would mark the application Rejected
            // beside a live employee and leave the acceptance row saying 'accepted'. Withdrawing a hire is a separate, deliberate action.
            if (in_array($offer->status, ['expired', 'rejected'], true)) {
                return response()->json(['status' => 0, 'message' => 'This offer is already ' . $offer->status . '.'], 422);
            }
            if (OfferStatus::isAccepted((int) $tenantId, (int) $offer->id)
                || DB::table('talent_offer_acceptances')->where('application_id', $offer->application_id)->where('sub_institute_id', $tenantId)
                    ->where('decision', 'accepted')->whereNull('deleted_at')->exists()) {
                return response()->json([
                    'status' => 0,
                    'message' => 'This offer was already accepted and an employee record exists, so it cannot be rejected here.',
                ], 422);
            }

            // 'rejected' is correct for talent_offers, whose enum is lower case.
            // talent_job_applications.status is Title Case, and sql_mode carries
            // STRICT_TRANS_TABLES, so the previous lower-case write raised a
            // truncation error and this endpoint returned 500 instead of rejecting.
            $statusBefore = (string) $offer->status;
            $offer->status = 'rejected';
            DB::table('talent_job_applications')
                ->where('id', $offer->application_id)
                ->where('sub_institute_id', $tenantId)
                ->update(['status' => 'Rejected']);
            $offer->rejected_at = now();
            $offer->save();

            // Workflows (finish run D11): HR recorded that the offer is declined (the audit log calls this route "Offer declined"). Ids and the word "hr"; never fails the rejection.
            \App\Services\Talent\RecruitmentEvents::offerDeclined($offer, (int) $tenantId, (int) $identity['user_id'], 'hr', $request, $statusBefore);

            return response()->json([
                'status' => 1,
                'message' => 'Offer rejected successfully!',
                'data' => $offer
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 0,
                'error' => $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    /**
     * Accept an offer, and turn the candidate into an employee.
     *
     * ── THE JOINT THE LIFECYCLE WAS SEVERED AT ──────────────────────────────
     *
     * This controller had store(), index() and reject() and no accept(). A
     * candidate could be rejected but never accepted, so the hire stopped at the
     * offer and somebody retyped the person into the Employee Directory by hand.
     * Everything downstream - onboarding, the directory, a job role, a first task -
     * waited on a step the product could not perform.
     *
     * talent_offers.status is an ENUM with no 'accepted' member, so acceptance is
     * recorded in talent_offer_acceptances and index() derives the presented status
     * from it. No ALTER on a live table, and the acceptance keeps its own audit
     * trail: who answered, when, through which surface, and which employee resulted.
     *
     * IDEMPOTENT, in two independent ways, because an accepted offer must never
     * produce two employees:
     *   1. an acceptance already marked accepted returns the employee it created;
     *   2. failing that, an existing employee with the candidate's email in this
     *      tenant is adopted rather than duplicated.
     */
    public function accept(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $syear    = (string) ($request->input('syear') ?: date('Y'));

        $offer = TalentOffer::where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->first();

        if (!$offer) {
            return response()->json(['status' => 0, 'message' => 'Offer not found'], 404);
        }

        if ($blocked = $this->refusedWhileAwaitingApproval($offer, 'accepted')) {
            return $blocked;
        }

        // The sequence lives in OfferAcceptanceService so that HR recording the
        // answer and the candidate answering their own link cannot drift apart.
        $result = $this->acceptance->accept(
            $offer, $tenantId, $syear, $identity['user_id'], 'hr', $request->input('note')
        );

        if (!$result['ok']) {
            return response()->json(['status' => 0, 'message' => $result['message']], $result['status']);
        }

        return response()->json([
            'status'  => 1,
            'message' => $result['message'],
            'data'    => [
                'offer_id'     => (int) $offer->id,
                'employee_id'  => $result['employee_id'],
                'created'      => $result['created'],
                'invite_sent'  => $result['invite']['sent'],
                'invite_error' => $result['invite']['error'],
                // When mail is gated or failed the new hire has NO other way to set a password: the link has to reach HR so it can be handed over (the candidate's own
                // answer path never returns it). `delivered` is 'email' only when an email was really sent.
                'invite_delivered'     => $result['invite']['delivered'] ?? null,
                // a recruiter must not receive the link: it sets the new employee's password. Only the record owners (administrator, HR) may hand it over.
                'invite_link'          => (($result['invite']['delivered'] ?? null) === 'email' || !\App\Support\SubjectAuthority::userSatisfies((int) $identity['user_id'], \App\Support\SubjectAuthority::RECORD_OWNERS))
                    ? null
                    : ($result['invite']['link'] ?? null),
                'invite_expires_hours' => $result['invite']['expires_hours'] ?? null,
            ],
        ], 200);
    }

    /**
     * Mint a candidate link for an offer, and try to email it.
     *
     * Returns the link to HR regardless of whether the email went out. Outbound
     * mail is gated per tenant (see MailGate), so the honest thing is to hand the
     * recruiter something they can paste into their own message rather than fail
     * the whole action because a send was refused - the same shape
     * EmployeeFactory::issueInvite() uses.
     *
     * Re-issuing invalidates the previous link: the hash is overwritten.
     */
    public function candidateLink(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $syear    = (string) ($request->input('syear') ?: date('Y'));

        $offer = TalentOffer::where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->first();

        if (!$offer) {
            return response()->json(['status' => 0, 'message' => 'Offer not found'], 404);
        }

        if ($blocked = $this->refusedWhileAwaitingApproval($offer, 'sent to a candidate')) {
            return $blocked;
        }

        // what the offer is in effect: one that ran out of its 14 days has a link nobody could use
        $inEffect = OfferStatus::effective($offer);
        if (in_array($inEffect, ['rejected', 'expired'], true)) {
            return response()->json([
                'status'  => 0,
                'message' => 'This offer is ' . $inEffect . ' and cannot be sent to a candidate.',
            ], 422);
        }

        // A DRAFT has no clock, but handing it over makes it `sent` (below), and a sent offer whose last day has passed is expired: the last day HR chose when the offer was made can have gone by
        // while the draft waited for its sign-off. Refused in the words of the check above, instead of marking it sent and giving the candidate a link that opens a closed page.
        if ($offer->status === 'draft' && OfferStatus::isPastItsLastDay($offer)) {
            return response()->json([
                'status'  => 0,
                'message' => 'This offer is expired and cannot be sent to a candidate.',
            ], 422);
        }

        $application = DB::table('talent_job_applications')
            ->where('id', $offer->application_id)
            ->where('sub_institute_id', $tenantId)
            ->first(['id', 'email', 'first_name']);

        if (!$application || !$application->email) {
            return response()->json([
                'status'  => 0,
                'message' => 'This candidate has no email address, so a link cannot be issued.',
            ], 422);
        }

        // A DRAFT handed over by the candidate's link COUNTS AS SENT (finish run of 24 Dec 2026, decision D13), like an offer that was mailed (sendOfferLetter): it becomes `sent`, with the moment
        // it was handed over and its last day (HR's own, if they chose one when it was made; else 14 days, OfferStatus::lastDayFor). Without it the offer stayed a draft that a candidate could
        // already answer, with no clock on it. An offer that is already `sent` keeps its dates: pressing the button again only issues a new link. The change and the link are one unit:
        // if the link cannot be made, the offer is still a draft. The status is in the WHERE too, so an offer somebody else just closed is not overwritten.
        $minted = DB::transaction(function () use ($offer, $tenantId, $syear, $identity, $application, $request) {
            if ($offer->status === 'draft') {
                $flipped = TalentOffer::where('id', $offer->id)
                    ->where('sub_institute_id', $tenantId)
                    ->where('status', 'draft')
                    ->update(['status' => 'sent', 'sent_at' => now()] + (empty($offer->expires_at) ? ['expires_at' => OfferStatus::lastDayFor()] : []));

                // Workflows (finish run D11): a draft handed over counts as sent (D13), so the offer was sent. Only when this press made the change; never fails it.
                if ($flipped === 1) {
                    \App\Services\Talent\RecruitmentEvents::offerSent($offer, (int) $identity['user_id'], $request);
                }
            }

            return $this->links->mint($offer, $tenantId, $syear, $identity['user_id'], $application->email);
        });
        // Front end origin, not this API's - see F-89.
        $url = CandidateLink::to('offer', $minted['token']);

        $mail = ['sent' => false, 'error' => \App\Support\MailGate::reasonForTenant($tenantId)];

        /*
         * This email is nothing but the link, so an unopenable one makes the
         * whole message pointless - and reporting "emailed to the candidate"
         * would be false. The link is still minted and returned for HR to copy.
         */
        if ($linkProblem = CandidateLink::unreachableForCandidates()) {
            $mail = [
                'sent' => false,
                // The specific reason. FRONTEND_URL being unset is only one
                // spelling of this fault, and not the one in force today.
                'error' => $linkProblem . ' The offer link would not open, so the email is held '
                    . 'back. Fix the setting, or copy the link to the candidate yourself.',
            ];
        } elseif (\App\Support\MailGate::allowedForTenant($tenantId)) {
            try {
                \App\Support\MailSender::mailer((int) $tenantId, 'talent_recruitment')->raw(
                    "Hello " . ($application->first_name ?: 'there') . ",\n\n"
                    . "Your offer for " . $offer->position . " is ready. You can accept or decline it here:\n\n"
                    . $url . "\n\n"
                    . "This link expires on " . $minted['expires_at']->format('j M Y') . ".\n",
                    function ($m) use ($application, $offer) {
                        $m->to($application->email)->subject('Your offer: ' . $offer->position);
                    }
                );
                $mail = ['sent' => true, 'error' => null];
            } catch (\Throwable $e) {
                // A failed send must not lose the link - HR can still copy it.
                $mail = ['sent' => false, 'error' => $e->getMessage()];
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => $mail['sent']
                ? 'Link created and emailed to the candidate.'
                : 'Link created. Copy it to the candidate - email was not sent.',
            'data'    => [
                'offer_id'   => (int) $offer->id,
                'url'        => $url,
                'expires_at' => $minted['expires_at']->toDateTimeString(),
                'email_sent' => $mail['sent'],
                'email_error' => $mail['error'],
            ],
        ], 200);
    }

    /**
     * Open a stored offer letter.
     *
     * routes/api.php:212 has pointed at this method since the route was added, but
     * the method did not exist - so "View offer letter" in the Offers tab and
     * "Open offer letter" in the offer drawer were both live 500s. Every one of the
     * 68 offers on the application database already carries an offer_letter_url
     * written by store(), so there was a file to serve the whole time.
     *
     * Returns a redirect rather than JSON because the frontend opens this URL in a
     * new tab (recruitment-center.tsx:892, recruitment-action-drawer.tsx:307).
     */
    public function getOfferLetter(Request $request, $offerId)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $offer = TalentOffer::where('id', $offerId)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->first();

        if (!$offer || !$offer->offer_letter_url) {
            return response()->json([
                'status' => 0,
                'message' => 'Offer letter not found.'
            ], 404);
        }

        return redirect()->away($offer->offer_letter_url);
    }

    /**
     * Offer letter templates for the caller's organisation.
     *
     * routes/api.php:213 pointed at a method that did not exist, so the template
     * picker in the offer drawer (recruitment-action-drawer.tsx:89) always failed.
     * talent_offer_templates holds zero rows on the application database today, so
     * this correctly returns an empty list rather than an error - an empty picker is
     * the truth, a 500 was not.
     */
    public function getTemplates(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $templates = DB::table('talent_offer_templates')
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get(['id', 'module_name', 'title', 'sort_order']);

        return response()->json([
            'status' => 1,
            'message' => 'Templates retrieved successfully!',
            'data' => $templates,
        ], 200);
    }

    /**
     * An offer whose internal sign-off (`talent.recruitment.offer`) is still pending has not been agreed by anyone yet: it must be neither accepted for the candidate nor
     * handed over as a link. A draft that is merely UNSENT (mail gated or failed) has no open step and is not affected - HR still pastes its link by hand.
     */
    private function refusedWhileAwaitingApproval(TalentOffer $offer, string $action): ?\Illuminate\Http\JsonResponse
    {
        $step = app(OfferApprovalWorkflow::class)->currentStep((int) $offer->id);

        if ($step === null) {
            return null;
        }

        return response()->json([
            'status'  => 0,
            'message' => 'This offer is still waiting for approval (' . ($step['step_name'] ?? 'internal sign-off') . ') and cannot be ' . $action . ' yet.',
        ], 422);
    }
}
