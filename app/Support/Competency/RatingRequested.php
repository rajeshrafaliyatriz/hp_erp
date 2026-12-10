<?php

namespace App\Support\Competency;

use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE PERSON ASKED TO RATE SOMEBODY IS TOLD, WHEN THE ASSESSMENT IS LAUNCHED (PL5; owner decision DEC15 = A "minimal notifications: expiring credential, overdue plan, rating requested").
 *
 * WHAT EXISTED (read in source, 7 Dec): no event for "a rating was requested", and nothing emitted `assessment.completed` either (it sits in the catalogue and the dispatcher with no emitter).
 * The one place an assessment row is created is `AssessmentController::store` (a manager or HR launches an assessment for a person and may name an assessor); 140 of 142 dev and live
 * assessments name one. Launching it IS the request, so no screen and no request flow is invented: one call from that method, `RatingRequested::announce($id, $launcherId)`, records
 * `assessment.requested` and the existing dispatcher tells the assessor. The call is the lead's to add (the controller is not this track's file); until it is, nothing emits this event.
 *
 * WHO IS TOLD: the assessor named on the row, if they are an active person of the same organisation and the assessment is still open or in progress when the notice is delivered. When the
 * assessor is the person being assessed (a self-assessment, 36 of 140 on dev) the wording says "yourself". The person being assessed is not told: nobody asked them for anything.
 *
 * ONE EVENT PER ASSESSMENT PER ASSESSOR: the idempotency key carries both, so launching is idempotent and naming a different assessor later (no code does that yet) would be a new request.
 * Unlike the two sweeps this event has an ACTOR: the person who launched it.
 *
 * `announce()` NEVER THROWS and never changes what the launcher sees: recording an event is a side effect of creating an assessment, not part of it. It also records nothing until the in-app
 * template exists (the dispatcher would otherwise mark the event delivered with nothing sent, and the key would stop it ever being recorded again). In-app only: no e-mail template.
 */
final class RatingRequested
{
    public const EVENT = 'assessment.requested';

    public const TABLE = 's_competency_assessments';

    public const REASON_ASSESSOR = 'assessor';

    /** The statuses that mean the rating has not been given yet. */
    public const OPEN_STATUSES = ['open', 'in_progress'];

    public const SUBJECT = '{term:assessment} requested: {payload.assessment_title}';

    public const BODY = "You have been asked to rate {payload.rating_for} in the {term:assessment} \"{payload.assessment_title}\".\n\nDue date: {payload.due_label}.";

    public const ACTION_PATH = null;

    /** Every key the template reads: the emitter must write each one (a test pins this). */
    public const PAYLOAD_KEYS = ['assessment_title', 'rating_for', 'due_label'];

    /** The `g2g_notification_template` row the draft migration seeds. */
    public static function template(): array
    {
        return [
            'event_type'  => self::EVENT,
            'channel'     => 'inapp',
            'locale'      => 'en',
            'subject'     => self::SUBJECT,
            'body'        => self::BODY,
            'action_path' => self::ACTION_PATH,
            'is_active'   => 1,
        ];
    }

    /** Is the rating still to be given? */
    public static function isOpen(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::OPEN_STATUSES, true);
    }

    /** The idempotency key: one request per assessment per assessor. */
    public static function key(int $tenant, int $assessmentId, int $assessorId): string
    {
        return self::EVENT . ':' . $tenant . ':' . $assessmentId . ':' . $assessorId;
    }

    /** `Due date: ...` text: the date, or a plain "not set". */
    public static function dueLabel(?string $dueDate): string
    {
        return PlanOverdue::date($dueDate) === null ? 'not set' : PlanOverdue::label($dueDate);
    }

    /** Who the assessor is asked to rate, in words: "yourself" when they assess themselves. */
    public static function ratingFor(int $assessorId, int $subjectId, string $subjectName): string
    {
        return $assessorId > 0 && $assessorId === $subjectId ? 'yourself' : $subjectName;
    }

    /**
     * The event payload: facts only.
     *
     * @return array<string, mixed>
     */
    public static function payload(int $assessmentId, int $assessorId, int $subjectId, string $title, string $subjectName, ?string $dueDate): array
    {
        return [
            'assessment_id'    => $assessmentId,
            'assessor_id'      => $assessorId,
            'user_id'          => $subjectId > 0 ? $subjectId : null,
            'assessment_title' => $title,
            'person_name'      => $subjectName,
            'rating_for'       => self::ratingFor($assessorId, $subjectId, $subjectName),
            'due_date'         => PlanOverdue::date($dueDate),
            'due_label'        => self::dueLabel($dueDate),
        ];
    }

    /**
     * Record `assessment.requested` for an assessment that has just been launched. Returns the event id, or NULL when nothing was recorded (no assessor, not open, an assessor who is not an
     * active person of the organisation, the template not yet seeded, an event already recorded for this assessor, or any failure). Never throws.
     */
    public static function announce(int $assessmentId, ?int $launcherId = null): ?int
    {
        try {
            $row = DB::table(self::TABLE)->where('id', $assessmentId)->whereNull('deleted_at')
                ->first(['id', 'sub_institute_id', 'title', 'user_id', 'assessor_id', 'status', 'due_date']);

            if (! $row || (int) $row->sub_institute_id <= 0 || (int) $row->assessor_id <= 0 || ! self::isOpen($row->status) || ! self::templateReady()) {
                return null;
            }

            $tenant = (int) $row->sub_institute_id;
            $assessorOk = DB::table('tbluser')->where('id', (int) $row->assessor_id)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();
            if (! $assessorOk) {
                return null;
            }

            $key = self::key($tenant, (int) $row->id, (int) $row->assessor_id);
            if (DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('idempotency_key', $key)->exists()) {
                return null;
            }

            $subject = (int) $row->user_id > 0
                ? DB::table('tbluser')->where('id', (int) $row->user_id)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name'])
                : null;
            $subjectName = PlanOverdue::personName($subject->first_name ?? null, $subject->last_name ?? null);

            return app(EventRecorder::class)->record(
                self::EVENT,
                $tenant,
                'assessment',
                (int) $row->id,
                $launcherId !== null && $launcherId > 0 ? $launcherId : null,
                self::payload((int) $row->id, (int) $row->assessor_id, (int) $row->user_id, (string) $row->title, $subjectName, $row->due_date),
                null,
                $key
            );
        } catch (\Throwable $e) {
            // A duplicate key (two launches racing) lands here too: the mechanism working. Anything else is logged, never shown to the launcher.
            Log::channel('single')->warning('assessment.requested not recorded', ['assessment_id' => $assessmentId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** Is there an active in-app template for this event? Never throws (a missing table is "not ready"). */
    public static function templateReady(): bool
    {
        try {
            return DB::table('g2g_notification_template')
                ->where('event_type', self::EVENT)
                ->where('channel', 'inapp')
                ->where('locale', 'en')
                ->where('is_active', true)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
