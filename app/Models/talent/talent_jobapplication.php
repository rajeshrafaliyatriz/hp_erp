<?php

namespace App\Models\talent;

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

        $moved = DB::table($this->table)
            ->where('id', $this->id)
            ->where('sub_institute_id', $this->sub_institute_id)
            ->where('status', (string) $this->status)   // compare-and-set: if somebody changed it meanwhile (a reject), do not overwrite it
            ->update(['status' => $target, 'updated_at' => now()]);

        if ($moved) {
            $this->status = $target;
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


