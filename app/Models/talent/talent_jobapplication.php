<?php

namespace App\Models\talent;

use App\Services\Talent\RecruitmentEvents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use app\Http\Controllers\talent\talent_jobapplicationcontroller;
use app\Http\Controllers\talent\candidate\candidateController;
use App\Http\Controllers\talent\feedback\feedbackController;
class talent_jobapplication extends Model
{
	protected $table = 'talent_job_applications';
    protected $fillable = [
        'job_id',
        'first_name',
        'middle_name',
        'last_name',
        'email',
        'mobile',
        'current_location',
        'employment_type',
        'experience',
        'education',
        'expected_salary',
        'skills',
        'certifications',
        'resume_path',
        'applied_date',
        'status',
        'sub_institute_id',
        'created_by',
    ];

    /**
     * The pipeline, in the order a candidate moves through it. 'Rejected' is deliberately not in it: it can happen at any point and is a dead end.
     * `advanceTo()` only ever moves FORWARD along this list.
     */
    public const PIPELINE = [
        'pending review' => 0,
        'under review' => 1,
        'shortlisted' => 2,
        'assessment' => 3,
        'interview scheduled' => 4,
        'completed' => 5,
        'offered' => 6,
        'hired' => 7,
    ];

    /** The offer of this application has been ACCEPTED: an employee exists for it (talent_offer_acceptances, see OfferStatus). */
    public function hasAcceptedOffer(): bool
    {
        return DB::table('talent_offer_acceptances')
            ->where('application_id', $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->where('decision', 'accepted')
            ->whereNull('deleted_at')
            ->exists();
    }

    /** An offer is out or being prepared for this application (a rejected or expired one does not count). */
    public function hasOpenOffer(): bool
    {
        return DB::table('talent_offers')
            ->where('application_id', $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->whereIn('status', ['draft', 'sent'])
            ->exists();
    }

    /**
     * Why a PERSON may not move this application to $target, or null when they may.
     *
     *  - 'Hired' is earned by an accepted offer (which also creates the employee), never chosen: on 21 Dec 2026, 30 of the 32 'Hired' applications of tenants 3 and 6 had no
     *    accepted offer and no employee behind them, because the board let anybody drag a card there.
     *  - 'Offered' needs an offer to exist; creating the offer moves the candidate by itself.
     *  - Once an offer was accepted an employee exists, so the application is frozen. (A legacy 'Hired' with NO accepted offer is not frozen: HR must be able to correct it.)
     */
    public function statusChangeRefusal(string $target): ?string
    {
        $current = (string) $this->status;

        if (strcasecmp($current, $target) === 0) {
            return null;
        }

        if (strcasecmp($current, 'Hired') === 0 && $this->hasAcceptedOffer()) {
            return 'This candidate was hired: their offer was accepted and an employee record exists, so the application can no longer be moved.';
        }

        if (strcasecmp($target, 'Hired') === 0 && !$this->hasAcceptedOffer()) {
            return 'A candidate becomes Hired when their offer is accepted. Create the offer, then choose "Accept offer" on it.';
        }

        if (strcasecmp($target, 'Offered') === 0 && !$this->hasOpenOffer()) {
            return 'Create the offer first - the candidate moves to Offered by itself once the offer exists.';
        }

        return null;
    }

    /**
     * Move FORWARD to $target and never backwards, never out of Rejected, never past an accepted offer. For the steps the system takes by itself (an offer was created, an
     * interview was scheduled, feedback was given), which used to be left to whatever the screen remembered to send.
     */
    public function advanceTo(string $target): bool
    {
        $order = self::PIPELINE;
        $to = $order[strtolower($target)] ?? null;
        $from = $order[strtolower(trim((string) $this->status))] ?? null;

        if ($to === null || $from === null || $to <= $from) {
            return false;
        }

        $was = (string) $this->status;

        $moved = DB::table($this->table)
            ->where('id', $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->where('status', (string) $this->status)   // compare-and-set: if somebody changed it meanwhile (a reject), do not overwrite it
            ->update(['status' => $target, 'updated_at' => now()]);

        if ($moved) {
            $this->status = $target;
            // Workflows (finish run D11): the stage moved. Never fails the move (the recorder swallows what it cannot write).
            RecruitmentEvents::applicationStageChanged($this, $was, $target);
        }

        return (bool) $moved;
    }

    /**
     * This application has an interview that is still on the calendar: status Scheduled (or the legacy `active`), not deleted. A Cancelled interview is not one, and neither is one that
     * was completed or decided. `$except` leaves one interview out (the one being cancelled right now).
     *
     * `talent_interview_schedules.applicant_id` holds the application's id as text on some hosts and as a number on others, so it is compared as text. The status is compared lower-case:
     * MariaDB answers that way anyway, sqlite (the tests) does not.
     */
    public function hasLiveScheduledInterview(?int $except = null): bool
    {
        return DB::table('talent_interview_schedules')
            ->where('applicant_id', (string) $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->whereNull('deleted_at')
            ->whereIn(DB::raw('LOWER(status)'), ['scheduled', 'active'])
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->exists();
    }

    /**
     * The ONE step BACKWARDS the system takes by itself (finish run of 24 Dec 2026, decision D2): the candidate's last live interview was cancelled, so they are no longer at
     * "Interview Scheduled" and go back to "Shortlisted". Deliberately NOT a general backward move (advanceTo() stays forward-only, and nothing else may call this one for another stage):
     *
     *  - only from `Interview Scheduled` (a candidate who is already further on, rejected, or still earlier is left exactly where they are), and
     *  - only when no other live Scheduled interview of the application remains (a second round that is still on the calendar keeps the candidate where they are).
     *
     * Compare-and-set, like advanceTo(): if somebody moved the application meanwhile (a reject, a decision), nothing is overwritten. Returns whether the application moved.
     */
    public function fallBackToShortlisted(): bool
    {
        if (strcasecmp(trim((string) $this->status), 'Interview Scheduled') !== 0 || $this->hasLiveScheduledInterview()) {
            return false;
        }

        $moved = DB::table($this->table)
            ->where('id', $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->where('status', (string) $this->status)
            ->update(['status' => 'Shortlisted', 'updated_at' => now()]);

        if ($moved) {
            $this->status = 'Shortlisted';
        }

        return (bool) $moved;
    }

    public function hasReachedOfferOrHiredStage(): bool
    {
        $status = strtolower(trim((string) $this->status));
        if (str_contains($status, 'hired') || str_contains($status, 'offer')) {
            return true;
        }

        return DB::table('talent_offers')
            ->where('application_id', $this->id)
            ->whereIn(DB::raw('LOWER(status)'), ['sent', 'accepted'])
            ->exists();
    }
}


