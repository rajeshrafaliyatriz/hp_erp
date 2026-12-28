<?php

namespace App\Http\Controllers\Api\Performance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Performance\Concerns\ResolvesPerformanceContext;
use App\Models\Performance\PerformanceAttachment;
use App\Models\Performance\PerformanceNote;
use App\Services\Performance\CycleLock;
use App\Support\SubjectAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The five tabs below the table: Activity Feed, Comments, Notes, Attachments and
 * Audit Trail.
 *
 * Activity Feed and Audit Trail read the same s_performance_activity_log; they
 * differ in what they show - the feed is the narrative, the audit trail is the
 * subset of rows that carry a field-level `changes` payload (that IS the version
 * history). The "Module" label and the action verb are DERIVED from subject_type
 * and action rather than stored, so they can never drift from the data.
 */
class PerformanceActivityController extends Controller
{
    use ResolvesPerformanceContext;

    /** subject_type => the label the Audit Trail's Module column shows. */
    private const SUBJECTS = [
        'cycle'        => 'Review Cycles',
        'review'       => 'Employee Reviews',
        'goal'         => 'Goals',
        'appraisal'    => 'Appraisals',
        'compensation' => 'Compensation',
        'bonus'        => 'Bonus',
        'calibration'  => 'Calibration',
        'note'         => 'Notes & Comments',
        'attachment'   => 'Attachments',
        'saved_view'   => 'Saved Views',
    ];

    /** log subject_type => the table of the rows its entries are about. A person's own row that is not decided (DECIDED_STATUSES) is not in their lists, so its entries are not in their feed. */
    private const DECIDED_TABLES = [
        'appraisal'    => 's_performance_appraisals',
        'compensation' => 's_performance_compensation_revisions',
        'bonus'        => 's_performance_bonus_awards',
    ];

    /** log subject_type => the table of the rows about ONE person whose log entries carry only the row's id (a goal), so a team's feed can tell whose they are. */
    private const PERSON_ROW_TABLES = [
        'goal' => 's_performance_goals',
    ];

    /**
     * The entries a line manager never reads in the feed or the audit trail. They carry pay AMOUNTS (current and proposed CTC, increment, bonus amount) and the outcome of an appraisal (final rating,
     * recommendation) in `changes`, and the lists of these three kinds give a line manager their own rows only: what the team is paid and what HR decides about them is not something "team nu" gave
     * (cold review of 24 Dec 2026, CR-2). HR, executives and auditors read them.
     */
    private const HR_ONLY_SUBJECTS = ['appraisal', 'compensation', 'bonus'];

    /** The kinds of file a performance attachment may be, as the extensions they are stored under. */
    private const ATTACHMENT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'png', 'jpg', 'txt', 'csv'];

    /**
     * GET /api/performance/activity
     *
     * tab = feed | audit. `review_id` scopes it to one employee's review, which
     * is what the screen's Activity Feed panel does when a row is selected.
     */
    public function index(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        ['page' => $page, 'per_page' => $perPage] = $this->performancePaging($request, 20);

        $tab = strtolower((string) ($request->input('tab') ?: 'feed'));

        $query = DB::table('s_performance_activity_log as l')
            ->where('l.sub_institute_id', $tenant);
        $this->narrowFeedToCaller($query, $context, $tenant);

        // What is still being decided about the caller is not in their own feed or audit trail (cold review, 23 Dec 2026).
        $held = $this->ownUnfinishedReviewIds($context, $tenant);
        $this->leaveOutWhatIsStillBeingDecided($query, $context, $tenant, $held);

        if ($reviewId = $this->activePerfFilter($request->input('review_id'))) {
            $query->where('l.review_id', $reviewId);
        }

        if ($cycleId = $this->activePerfFilter($request->input('cycle_id'))) {
            $query->where('l.cycle_id', $cycleId);
        }

        if ($subjectType = $this->activePerfFilter($request->input('subject_type'))) {
            $query->where('l.subject_type', $subjectType);
        }

        if ($actorId = $this->activePerfFilter($request->input('actor_id'))) {
            $query->where('l.user_id', $actorId);
        }

        // The Audit Trail tab is the rows that recorded a field-level diff.
        if ($tab === 'audit') {
            $query->whereNotNull('l.changes');

            // An entry of an unfinished review of the caller's own whose every change is a field the review holds back has nothing left to show: it is not an audit entry for them.
            $nothingLeft = $this->auditEntriesWithNothingLeftToShow($tenant, $held);
            if ($nothingLeft !== []) {
                $query->whereNotIn('l.id', $nothingLeft);
            }
        }

        if ($search = $this->activePerfFilter($request->input('search'))) {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('l.description', 'like', $like)
                    ->orWhere('l.subject_name', 'like', $like)
                    ->orWhere('l.actor_name', 'like', $like)
                    ->orWhere('l.action', 'like', $like);
            });
        }

        if ($from = $this->activePerfFilter($request->input('date_from'))) {
            $query->whereDate('l.created_at', '>=', $from);
        }

        if ($to = $this->activePerfFilter($request->input('date_to'))) {
            $query->whereDate('l.created_at', '<=', $to);
        }

        $total = (clone $query)->count();

        $rows = $query
            ->orderByDesc('l.created_at')
            ->orderByDesc('l.id')
            ->forPage($page, $perPage)
            ->get();

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->presentEntry($row, $held))->all(),
            'Success',
            200,
            [
                'pagination' => [
                    'page'      => $page,
                    'per_page'  => $perPage,
                    'total'     => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
            ]
        );
    }

    /**
     * The person a review, a pay revision, a bonus or an appraisal is about does not read about it in their own feed while it is still being decided (cold review, 23 Dec 2026).
     *
     * Their lists already leave out their own appraisals, pay revisions and bonuses that are not decided, and their review holds back the manager's and the calibrated view until it is
     * completed; the feed said the same things in another place. So, for everybody but the people who read the whole organisation, it leaves out:
     *  - the entries about an appraisal, a pay revision or a bonus of their own that is not decided;
     *  - the entries that calibrated a review of their own that is not completed (the review row hides when it was calibrated).
     * The values an entry of such a review carries (`changes`) are taken out when it is presented, see presentEntry().
     *
     * @param  array<int, int>  $held  ownUnfinishedReviewIds()
     */
    private function leaveOutWhatIsStillBeingDecided($query, array $context, int $tenant, array $held): void
    {
        if (!$this->performanceWaitsForDecision($context)) {
            return;
        }

        $me = (int) $context['user_id'];

        $query->whereNotIn('l.id', function ($hidden) use ($tenant, $me, $held) {
            $hidden->select('h.id')->from('s_performance_activity_log as h')->where('h.sub_institute_id', $tenant)->where(function ($any) use ($tenant, $me, $held) {
                foreach (self::DECIDED_TABLES as $type => $table) {
                    $any->orWhere(function ($entry) use ($type, $table, $tenant, $me) {
                        $entry->where('h.subject_type', $type)->whereIn('h.subject_id', function ($undecided) use ($type, $table, $tenant, $me) {
                            $undecided->select('id')->from($table)
                                ->where('sub_institute_id', $tenant)
                                ->where('user_id', $me)
                                ->whereNotIn('status', self::DECIDED_STATUSES[$type]);
                        });
                    });
                }

                if ($held !== []) {
                    $any->orWhere(fn ($entry) => $entry->where('h.subject_type', 'calibration')->whereIn('h.review_id', $held));
                }
            });
        });
    }

    /**
     * The audit entries of the caller's own unfinished reviews whose every change is a field the review holds back.
     *
     * Read in PHP, not in SQL: `changes` is a JSON text and the database of record cannot search inside it. It is a small set (the entries of the caller's own unfinished reviews).
     *
     * @param  array<int, int>  $held  ownUnfinishedReviewIds()
     * @return array<int, int>
     */
    private function auditEntriesWithNothingLeftToShow(int $tenant, array $held): array
    {
        if ($held === []) {
            return [];
        }

        return DB::table('s_performance_activity_log')
            ->where('sub_institute_id', $tenant)
            ->whereIn('review_id', $held)
            ->whereNotNull('changes')
            ->get(['id', 'changes'])
            ->filter(fn ($entry) => $this->withoutHeldBackChanges((array) json_decode((string) $entry->changes, true)) === [])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * AU-016 (15 Dec 2026). The feed and the audit trail were tenant-only: any signed-in employee could read every review, rating and compensation entry of
     * every colleague. Those who read the whole organisation's people records (administrator, HR, executive, auditor) still see the whole organisation; a reporting
     * manager or a department head sees what they did themselves and what happened to their TEAM (23 Dec 2026, the owner's "team nu": until that day the two line-management
     * roles read the whole organisation's feed); anybody else sees what they did themselves and what happened on their own review (as the employee or as its manager).
     * The empty answer for them is therefore honest, not an error, and the screen keeps working.
     *
     * For a line manager "what happened to their team" is: the entries of a review of a person in their team or one that names them as its manager (the review's notes,
     * attachments, calibration and stage moves all carry the review), and the entries about a GOAL of a person in their team (many of those carry no review, only the id of the row).
     * Never the entries about an appraisal, a pay revision or a bonus (HR_ONLY_SUBJECTS), not even those that carry the review that names them. An entry about nobody (a cycle
     * launched, a saved view, a bulk action) is not about their team and is not in their feed.
     */
    private function narrowFeedToCaller($query, array $context, $tenant): void
    {
        if ($this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);
        $team = $this->performanceLineManagerTeam($context);

        if ($team !== null) {
            $query->whereNotIn('l.subject_type', self::HR_ONLY_SUBJECTS);

            $query->where(function ($q) use ($me, $tenant, $team) {
                $q->where('l.user_id', $me)
                    // the review's own entries for a review of the team or one that names them; a goal entry only through the person it is about (below), so the goal of an outsider whose review names
                    // them is not in their feed, as it is not in their goals list
                    ->orWhere(function ($entry) use ($me, $tenant, $team) {
                        $entry->whereNotIn('l.subject_type', array_keys(self::PERSON_ROW_TABLES))
                            ->whereIn('l.review_id', function ($reviews) use ($me, $tenant, $team) {
                                $reviews->select('id')->from('s_performance_reviews')
                                    ->where('sub_institute_id', $tenant)
                                    ->where(fn ($theirs) => $theirs->whereIn('user_id', $team)->orWhere('manager_id', $me));
                            });
                    });

                foreach (self::PERSON_ROW_TABLES as $type => $table) {
                    $q->orWhere(function ($entry) use ($type, $table, $tenant, $team) {
                        $entry->where('l.subject_type', $type)->whereIn('l.subject_id', function ($rows) use ($table, $tenant, $team) {
                            $rows->select('id')->from($table)->where('sub_institute_id', $tenant)->whereIn('user_id', $team);
                        });
                    });
                }
            });

            return;
        }

        $query->where(function ($q) use ($me, $tenant) {
            $q->where('l.user_id', $me)
                ->orWhereIn('l.review_id', function ($reviews) use ($me, $tenant) {
                    $reviews->select('id')->from('s_performance_reviews')
                        ->where('sub_institute_id', $tenant)
                        ->where(fn ($owner) => $owner->where('user_id', $me)->orWhere('manager_id', $me));
                });
        });
    }

    /**
     * GET /api/performance/activity/filters
     * Actor and module options for the feed's own filters.
     */
    public function filters(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $held = $this->ownUnfinishedReviewIds($context, $tenant);

        $actorQuery = DB::table('s_performance_activity_log as l')->where('l.sub_institute_id', $tenant);
        $this->narrowFeedToCaller($actorQuery, $context, $tenant);
        $this->leaveOutWhatIsStillBeingDecided($actorQuery, $context, $tenant, $held);

        $actors = $actorQuery
            ->whereNotNull('l.user_id')
            ->select('l.user_id', 'l.actor_name')
            ->distinct()
            ->orderBy('l.actor_name')
            ->get()
            ->map(fn ($row) => [
                'value' => (string) $row->user_id,
                'label' => $row->actor_name ?: ('User #' . $row->user_id),
            ])
            ->unique('value')
            ->values()
            ->all();

        // Only modules that actually have entries, each mapped to ONE label.
        $moduleQuery = DB::table('s_performance_activity_log as l')->where('l.sub_institute_id', $tenant);
        $this->narrowFeedToCaller($moduleQuery, $context, $tenant);
        $this->leaveOutWhatIsStillBeingDecided($moduleQuery, $context, $tenant, $held);

        $modules = $moduleQuery
            ->whereNotNull('l.subject_type')
            ->distinct()
            ->pluck('l.subject_type')
            ->map(fn ($type) => [
                'value' => $type,
                'label' => self::SUBJECTS[$type] ?? ucwords(str_replace('_', ' ', (string) $type)),
            ])
            ->all();

        return $this->performanceResponse([
            'actors'  => $actors,
            'modules' => $modules,
        ]);
    }

    /* ------------------------------------------------------------------ *
     * Comments and Notes (one table, discriminated by note_type)
     * ------------------------------------------------------------------ */

    /**
     * GET /api/performance/reviews/{reviewId}/notes
     * `note_type` = comment | note; omit it to get both.
     *
     * Same authority as opening the review (cold review, 23 Dec 2026: this read was tenant-only, so any employee read every note on any colleague's review, the ones written so that the
     * person they are about cannot read them included). What the caller reads of the notes follows the visibility the author chose, see restrictNotesToWhatCallerMayRead().
     */
    public function notes(Request $request, $reviewId)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $review = $this->reviewToRead($context, $reviewId);
        if ($review instanceof JsonResponse) {
            return $review;
        }

        $noteType = $this->activePerfFilter($request->input('note_type'));

        $notes = DB::table('s_performance_notes as n')
            ->leftJoin('tbluser as author', 'author.id', '=', 'n.author_id')
            ->where('n.sub_institute_id', $tenant)
            ->whereNull('n.deleted_at')
            ->where('n.review_id', $reviewId)
            ->when($noteType, fn ($q) => $q->where('n.note_type', $noteType));
        $this->restrictNotesToWhatCallerMayRead($notes, $context, $review, 'n.');

        $rows = $notes
            ->orderByDesc('n.created_at')
            ->orderByDesc('n.id')
            ->get([
                'n.*',
                'author.first_name as author_first_name',
                'author.last_name as author_last_name',
                'author.user_name as author_user_name',
            ]);

        // counted over the notes the caller may read: a count over all of them would say how many were written for managers and HR
        $counted = DB::table('s_performance_notes')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where('review_id', $reviewId);
        $this->restrictNotesToWhatCallerMayRead($counted, $context, $review);

        $counts = $counted
            ->select('note_type', DB::raw('COUNT(*) as total'))
            ->groupBy('note_type')
            ->pluck('total', 'note_type');

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->presentNote($row))->all(),
            'Success',
            200,
            [
                'counts' => [
                    'comment' => (int) ($counts['comment'] ?? 0),
                    'note'    => (int) ($counts['note'] ?? 0),
                ],
            ]
        );
    }

    /** POST /api/performance/reviews/{reviewId}/notes */
    /**
     * May this caller attach anything to this review?
     *
     * An employee commenting on their OWN review is legitimate - it is the
     * conversation the review exists to hold. Commenting on a colleague's is
     * not, and `storeNote` was tenant-only, so it was possible.
     *
     * Same three paths as PerformanceReviewController::reviewWritableFields():
     * the subject, the row's own manager (`manager_id`, which a real line
     * manager holds even when their profile says `employee`), or an elevated
     * caller. Duplicated as a small predicate rather than shared, because the
     * field matrix over there is about columns on s_performance_reviews and
     * this is only about reachability.
     *
     * READING is wider than writing, as it is everywhere else in this module: with `$reading` the people who read the whole organisation (HR_ELEVATED: an executive, an auditor) are let
     * in too, which is exactly who PerformanceReviewController::show() lets in. They write nothing here. Notes and attachments were read tenant-only before the cold review (23 Dec 2026).
     *
     * @return \Illuminate\Http\JsonResponse|null  A refusal, or null to proceed.
     */
    private function refuseUnlessReviewIsTheirs(array $context, $review, bool $reading = false)
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        if ($callerId > 0 && (int) ($review->user_id ?? 0) === $callerId) {
            return null;
        }

        if ($callerId > 0 && (int) ($review->manager_id ?? 0) === $callerId) {
            return null;
        }

        // HR and administrators reach every review; a reporting manager or a department head only the reviews of the people of their TEAM (23 Dec 2026), and the manager named
        // on a review has been let in above.
        if ($this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS)) {
            return $this->performanceReaches($context, (int) ($review->user_id ?? 0)) ? null : $this->performanceOutsideTeam();
        }

        if ($reading && $this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return null;
        }

        return $this->performanceError($reading ? 'You may only view your own review.' : 'You may only comment on your own review.', 403);
    }

    /**
     * The review the notes or the attachments of are asked for, or the refusal to answer: 404 when it is not in the caller's organisation (or was removed), 403 when it is not theirs to open.
     *
     * @return object|JsonResponse
     */
    private function reviewToRead(array $context, $reviewId)
    {
        $review = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->find($reviewId);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        return $this->refuseUnlessReviewIsTheirs($context, $review, true) ?? $review;
    }

    /**
     * Only the author, or an elevated caller, may change a note or attachment.
     *
     * These were tenant-only: `where('sub_institute_id', $tenant)->find($id)`
     * and nothing else. So any authenticated employee could edit or delete ANY
     * note on ANY colleague's review - including notes written with
     * `visibility = 'hr'`, which exist precisely so the subject cannot read
     * them.
     *
     * The pattern is PerformanceSavedViewController:148 verbatim, which the
     * audit correctly identified as the only ownership boundary anywhere in
     * this namespace. It is now the second.
     *
     * One difference from that precedent, deliberately: it guards with
     * `$context['user_id'] && ...`, so a falsy actor id SKIPS the ownership
     * test rather than failing it. Here a caller we cannot identify is refused,
     * because an unknown author is not the author.
     *
     * @return \Illuminate\Http\JsonResponse|null  A refusal, or null to proceed.
     */
    private function refuseUnlessAuthor(array $context, $row, string $noun)
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        if ($callerId > 0 && (int) ($row->created_by ?? 0) === $callerId) {
            return null;
        }

        // HR and administrators change anybody's; a reporting manager or a department head only the notes and attachments on the review of a person in their TEAM, or on a review that
        // names them as its manager (23 Dec 2026). The row's own person is the review's person: a note or an attachment written before the column was filled has no person of its own (the
        // column is nullable), and then it is about the review's person (cold review 24 Dec 2026, CR-4: HR was refused such rows). A row about nobody at all is reached by those who reach everybody.
        if ($this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS)) {
            $review = DB::table('s_performance_reviews')
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('id', (int) ($row->review_id ?? 0))
                ->first(['user_id', 'manager_id']);

            $personId = (int) ($row->user_id ?? 0) > 0 ? (int) $row->user_id : (int) ($review->user_id ?? 0);

            // On the review that is ABOUT the caller, a person who is not HR changes only what they wrote themselves, whatever their role (24 Dec 2026). A reporting manager or a department head
            // reaches themself, so the line below let them edit and delete what HR wrote on their own review, which an Employee cannot: as the subject of a review they have exactly an
            // Employee's rights here (SELF-REVIEW-AND-AUDIT-CONTRACT C5). HR, the administrator, an executive and an auditor keep every key of their own records.
            if ($this->performanceIsOwnRecordOfNonHr($context, $personId)) {
                return $this->performanceError('You may only change your own ' . $noun . '.', 403);
            }

            if ($this->performanceReaches($context, $personId)) {
                return null;
            }

            return $callerId > 0 && (int) ($review->manager_id ?? 0) === $callerId ? null : $this->performanceOutsideTeam();
        }

        return $this->performanceError('You may only change your own ' . $noun . '.', 403);
    }

    public function storeNote(Request $request, $reviewId)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $review = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->find($reviewId);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        if ($refusal = $this->refuseUnlessReviewIsTheirs($context, $review)) {
            return $refusal;
        }

        // A note or a comment is not added to a review of a CLOSED cycle (25 Dec 2026); the way back is the cycle's reopen.
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        $validated = $request->validate([
            'body'       => 'required|string',
            'note_type'  => 'nullable|in:comment,note',
            'visibility' => 'nullable|in:all,manager,hr,private',
        ]);

        $noteType = $validated['note_type'] ?? 'comment';

        $note = PerformanceNote::create([
            'sub_institute_id' => $tenant,
            'review_id'        => (int) $reviewId,
            'cycle_id'         => $review->cycle_id ? (int) $review->cycle_id : null,
            // The employee the note is ABOUT comes from the review, never from
            // the request's user_id (which is the actor).
            'user_id'          => (int) $review->user_id,
            'note_type'        => $noteType,
            'visibility'       => $validated['visibility'] ?? ($noteType === 'note' ? 'hr' : 'all'),
            'body'             => $validated['body'],
            'author_id'        => $context['user_id'],
            'author_name'      => $this->resolveActorName($context['user_id']),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
        ]);

        $employeeName = $this->resolveActorName((int) $review->user_id) ?? 'an employee';

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            $noteType === 'note' ? 'added_note' : 'commented',
            ($noteType === 'note' ? 'added a note on ' : 'commented on ') . $employeeName . "'s review",
            'note',
            $note->id,
            $employeeName,
            null,
            (int) $reviewId,
            $review->cycle_id ? (int) $review->cycle_id : null
        );

        return $this->performanceResponse($this->presentNoteModel($note), ucfirst($noteType) . ' added', 201);
    }

    /** PUT /api/performance/notes/{id} */
    public function updateNote(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $note = PerformanceNote::where('sub_institute_id', $tenant)->find($id);

        if (!$note) {
            return $this->performanceError('Note not found', 404);
        }

        if ($refusal = $this->refuseUnlessAuthor($context, $note, 'notes')) {
            return $refusal;
        }

        // A note of a review of a CLOSED cycle is not edited (25 Dec 2026): the note's own cycle and the cycle of its review are both asked.
        if ($closed = CycleLock::refusalAny($tenant, [$note->cycle_id], [$note->review_id])) {
            return $this->performanceError($closed, 422);
        }

        $validated = $request->validate([
            'body'       => 'sometimes|required|string',
            'visibility' => 'nullable|in:all,manager,hr,private',
        ]);

        $changes = $this->diffPerformanceChanges(
            $note->getOriginal(),
            $validated,
            ['body' => 'Body', 'visibility' => 'Visibility']
        );

        $note->fill($validated);
        $note->updated_by = $context['user_id'];
        $note->save();

        if (!empty($changes)) {
            $employeeName = $this->resolveActorName((int) $note->user_id) ?? 'an employee';

            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                $note->note_type === 'note' ? 'updated_note' : 'updated_comment',
                'edited a ' . $note->note_type . " on " . $employeeName . "'s review",
                'note',
                $note->id,
                $employeeName,
                $changes,
                (int) $note->review_id,
                $note->cycle_id ? (int) $note->cycle_id : null
            );
        }

        return $this->performanceResponse($this->presentNoteModel($note), 'Note updated');
    }

    /** DELETE /api/performance/notes/{id} */
    public function destroyNote(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $note = PerformanceNote::where('sub_institute_id', $tenant)->find($id);

        if (!$note) {
            return $this->performanceError('Note not found', 404);
        }

        if ($refusal = $this->refuseUnlessAuthor($context, $note, 'notes')) {
            return $refusal;
        }

        // A note of a review of a CLOSED cycle is not removed (25 Dec 2026).
        if ($closed = CycleLock::refusalAny($tenant, [$note->cycle_id], [$note->review_id])) {
            return $this->performanceError($closed, 422);
        }

        $noteType = $note->note_type;
        $reviewId = $note->review_id;
        $cycleId = $note->cycle_id;
        $employeeName = $this->resolveActorName((int) $note->user_id) ?? 'an employee';

        $note->deleted_by = $context['user_id'];
        $note->save();
        $note->delete();

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            $noteType === 'note' ? 'deleted_note' : 'deleted_comment',
            'deleted a ' . $noteType . " on " . $employeeName . "'s review",
            'note',
            (int) $id,
            $employeeName,
            null,
            (int) $reviewId,
            $cycleId ? (int) $cycleId : null
        );

        return $this->performanceResponse(['id' => (int) $id], ucfirst((string) $noteType) . ' deleted');
    }

    /* ------------------------------------------------------------------ *
     * Attachments
     * ------------------------------------------------------------------ */

    /**
     * GET /api/performance/reviews/{reviewId}/attachments
     *
     * Same authority as opening the review: the list carries the public address of every file (cold review, 23 Dec 2026: it was tenant-only).
     */
    public function attachments(Request $request, $reviewId)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $review = $this->reviewToRead($context, $reviewId);
        if ($review instanceof JsonResponse) {
            return $review;
        }

        $rows = DB::table('s_performance_attachments')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where('review_id', $reviewId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->presentAttachment($row))->all(),
            'Success',
            200,
            ['counts' => ['attachments' => $rows->count()]]
        );
    }

    /**
     * POST /api/performance/reviews/{reviewId}/attachments
     *
     * Accepts a real upload (`file`) or, when no file is sent, a reference to an
     * already-hosted document (`file_name` + `file_path`).
     */
    public function storeAttachment(Request $request, $reviewId)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $review = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->find($reviewId);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        if ($refusal = $this->refuseUnlessReviewIsTheirs($context, $review)) {
            return $refusal;
        }

        // A file is not attached to a review of a CLOSED cycle (25 Dec 2026), and nothing is stored: this is asked before the upload is read.
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        $validated = $request->validate([
            'file'          => 'nullable|file|max:20480',
            'title'         => 'nullable|string|max:191',
            'file_name'     => 'nullable|string|max:191',
            // the length is asked by attachmentReferenceIsAcceptable(), so that every refused reference is answered in the same sentence
            'file_path'     => 'nullable|string',
            'document_type' => 'nullable|in:goal_evidence,review_document,appraisal_letter,other',
        ]);

        $fileName = $validated['file_name'] ?? null;
        $filePath = $validated['file_path'] ?? null;
        $mimeType = null;
        $fileSize = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');

            // Only the kinds of document people really attach, and stored under the extension of what the file IS (cold review, 23 Dec 2026: it was stored under whatever extension the
            // client's file name had, so a `.php` or an `.html` with a script in it went to the public disk).
            $extension = $this->attachmentExtensionOf($file);

            if ($extension === null) {
                return $this->performanceError('That kind of file cannot be attached here. Attach a PDF, a Word, Excel or PowerPoint document, a PNG or JPG image, or a text or CSV file.', 422);
            }

            $fileName = $file->getClientOriginalName();
            $mimeType = $file->getMimeType();
            $fileSize = $file->getSize();

            $stored = $this->attachmentFolder((int) $tenant) . uniqid('perf_', true) . '.' . $extension;

            // 'public' is the disk every other upload in this app writes to.
            Storage::disk('public')->putFileAs(dirname($stored), $file, basename($stored));

            $filePath = $stored;
        } else {
            // No file came with the request: a REFERENCE to one. A reference is a name AND a path (a name alone is a record with no file behind it), and the path may only be one the server itself
            // could have written for THIS organisation (24 Dec 2026; it was stored as it came, and the list hands it back as the public address of that path).
            if (!$fileName || !$filePath) {
                return $this->performanceError('Provide a file upload, or file_name + file_path', 422);
            }

            if (!$this->attachmentReferenceIsAcceptable((string) $filePath, (int) $tenant)) {
                return $this->performanceError('That file reference is not accepted. Upload the file itself, or point at a file already stored for your organisation.', 422);
            }
        }

        if (!$fileName) {
            return $this->performanceError('Provide a file upload, or file_name + file_path', 422);
        }

        $attachment = PerformanceAttachment::create([
            'sub_institute_id' => $tenant,
            'review_id'        => (int) $reviewId,
            'cycle_id'         => $review->cycle_id ? (int) $review->cycle_id : null,
            // The document belongs to the employee under review, not the uploader.
            'user_id'          => (int) $review->user_id,
            'title'            => $validated['title'] ?? $fileName,
            'file_name'        => $fileName,
            'file_path'        => $filePath,
            'mime_type'        => $mimeType,
            'file_size'        => $fileSize,
            'document_type'    => $validated['document_type'] ?? 'other',
            'uploaded_by'      => $context['user_id'],
            'uploaded_by_name' => $this->resolveActorName($context['user_id']),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
        ]);

        $employeeName = $this->resolveActorName((int) $review->user_id) ?? 'an employee';

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'uploaded_attachment',
            'attached "' . $fileName . '" to ' . $employeeName . "'s review",
            'attachment',
            $attachment->id,
            $fileName,
            null,
            (int) $reviewId,
            $review->cycle_id ? (int) $review->cycle_id : null
        );

        $row = DB::table('s_performance_attachments')->where('id', $attachment->id)->first();

        return $this->performanceResponse($this->presentAttachment($row), 'Attachment uploaded', 201);
    }

    /** DELETE /api/performance/attachments/{id} */
    public function destroyAttachment(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $attachment = PerformanceAttachment::where('sub_institute_id', $tenant)->find($id);

        if (!$attachment) {
            return $this->performanceError('Attachment not found', 404);
        }

        if ($refusal = $this->refuseUnlessAuthor($context, $attachment, 'attachments')) {
            return $refusal;
        }

        // An attachment of a review of a CLOSED cycle is not removed (25 Dec 2026): the attachment's own cycle and the cycle of its review are both asked.
        if ($closed = CycleLock::refusalAny($tenant, [$attachment->cycle_id], [$attachment->review_id])) {
            return $this->performanceError($closed, 422);
        }

        $fileName = $attachment->file_name;
        $reviewId = $attachment->review_id;
        $cycleId = $attachment->cycle_id;

        $attachment->deleted_by = $context['user_id'];
        $attachment->save();
        $attachment->delete();

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'deleted_attachment',
            'removed attachment "' . $fileName . '"',
            'attachment',
            (int) $id,
            $fileName,
            null,
            $reviewId ? (int) $reviewId : null,
            $cycleId ? (int) $cycleId : null
        );

        return $this->performanceResponse(['id' => (int) $id], 'Attachment deleted');
    }

    /* ------------------------------------------------------------------ */

    /** The folder the server writes this organisation's uploads to (storeAttachment()), and so the only folder a reference may point into. */
    private function attachmentFolder(int $tenant): string
    {
        return 'performance_attachments/' . $tenant . '/';
    }

    /**
     * May this text be stored as the path of an attachment that came without a file? Only when it can be a file the server wrote for THIS organisation: the organisation's own folder, then
     * ONE file name of letters, digits, dot, dash and underscore (what storeAttachment() writes: `perf_` and a unique id, then the extension), at most 150 characters, with no `..` in it and
     * ending in one of the kinds of file people attach. So no web address (it does not start with the folder), no other organisation's folder, no climb out of the folder (no `..`, no slash after
     * the folder, no backslash, no `%`), no script and no hidden file. The file is not looked up on the disk: this asks what the text could be, not whether it is there.
     */
    private function attachmentReferenceIsAcceptable(string $path, int $tenant): bool
    {
        $folder = $this->attachmentFolder($tenant);

        if (!str_starts_with($path, $folder)) {
            return false;
        }

        $name = substr($path, strlen($folder));

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,149}$/', $name) !== 1 || str_contains($name, '..')) {
            return false;
        }

        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ATTACHMENT_EXTENSIONS, true);
    }

    /**
     * The extension a file is stored under, or null when it is not one of the kinds a performance attachment may be.
     *
     * It is the extension of the type the file's CONTENT says it is (the same reading Laravel's `mimes` rule makes), never the one in the name the client gave it: a script saved as
     * `report.pdf` is a script and is refused, a PNG with no extension in its name is a PNG. The one thing a name is allowed to decide is between the two kinds of plain text, a text
     * file and a CSV, which have the same content type.
     */
    private function attachmentExtensionOf(UploadedFile $file): ?string
    {
        $found = strtolower((string) $file->guessExtension());

        if ($found === 'txt' && strtolower($file->getClientOriginalExtension()) === 'csv') {
            return 'csv';
        }

        return in_array($found, self::ATTACHMENT_EXTENSIONS, true) ? $found : null;
    }

    /**
     * One feed or audit entry. `$held` is ownUnfinishedReviewIds(): an entry of one of those reviews does not carry the changes the review holds back, and an entry left with none is a
     * plain line of the feed (the audit trail leaves it out, see auditEntriesWithNothingLeftToShow()).
     *
     * @param  array<int, int>  $held
     */
    private function presentEntry($row, array $held = []): array
    {
        $changes = $row->changes ? json_decode($row->changes, true) : null;

        if (is_array($changes) && $row->review_id && in_array((int) $row->review_id, $held, true)) {
            $changes = $this->withoutHeldBackChanges($changes) ?: null;
        }

        return [
            'id'           => (int) $row->id,
            'actor_id'     => $row->user_id ? (int) $row->user_id : null,
            'actor_name'   => $row->actor_name ?: 'System',
            'actor_initials' => $this->initialsOf($row->actor_name ?: 'System'),
            'action'       => $row->action,
            'action_label' => ucfirst(str_replace('_', ' ', (string) $row->action)),
            'description'  => $row->description,
            'subject_type' => $row->subject_type,
            'module'       => self::SUBJECTS[$row->subject_type] ?? ucwords(str_replace('_', ' ', (string) $row->subject_type)),
            'subject_id'   => $row->subject_id ? (int) $row->subject_id : null,
            'subject_name' => $row->subject_name,
            'review_id'    => $row->review_id ? (int) $row->review_id : null,
            'cycle_id'     => $row->cycle_id ? (int) $row->cycle_id : null,
            'changes'      => is_array($changes) ? $changes : null,
            'has_changes'  => is_array($changes) && !empty($changes),
            'created_at'   => $row->created_at,
            'created_label'=> $this->dateTimeLabel($row->created_at),
            // Drives the feed's dot colour, the way the design groups entries.
            'entry_type'   => $this->entryType((string) $row->action),
        ];
    }

    /** Feed presentation class, derived from the action verb - never stored. */
    private function entryType(string $action): string
    {
        if (str_contains($action, 'reminder')) {
            return 'reminder';
        }

        if (str_contains($action, 'advanced') || str_contains($action, 'stage') || str_contains($action, 'launched')) {
            return 'status_change';
        }

        if (str_contains($action, 'approve') || str_contains($action, 'reject') || str_contains($action, 'calibrat')) {
            return 'approval';
        }

        if (str_contains($action, 'comment') || str_contains($action, 'note')) {
            return 'comment';
        }

        return 'system';
    }

    private function presentNote($row): array
    {
        $authorName = trim(($row->author_first_name ?? '') . ' ' . ($row->author_last_name ?? ''));
        $authorName = $authorName !== '' ? $authorName : ($row->author_user_name ?? $row->author_name);

        return [
            'id'              => (int) $row->id,
            'review_id'       => (int) $row->review_id,
            'note_type'       => $row->note_type,
            'visibility'      => $row->visibility,
            'body'            => $row->body,
            'author_id'       => $row->author_id ? (int) $row->author_id : null,
            'author_name'     => $authorName ?: 'System',
            'author_initials' => $this->initialsOf($authorName ?: 'System'),
            'created_at'      => $row->created_at,
            'created_label'   => $this->dateTimeLabel($row->created_at),
            'updated_label'   => $this->dateTimeLabel($row->updated_at),
        ];
    }

    private function presentNoteModel(PerformanceNote $note): array
    {
        $row = DB::table('s_performance_notes as n')
            ->leftJoin('tbluser as author', 'author.id', '=', 'n.author_id')
            ->where('n.id', $note->id)
            ->first([
                'n.*',
                'author.first_name as author_first_name',
                'author.last_name as author_last_name',
                'author.user_name as author_user_name',
            ]);

        return $this->presentNote($row);
    }

    private function presentAttachment($row): array
    {
        return [
            'id'                  => (int) $row->id,
            'review_id'           => (int) $row->review_id,
            'title'               => $row->title,
            'file_name'           => $row->file_name,
            'file_path'           => $row->file_path,
            'url'                 => $row->file_path ? Storage::disk('public')->url($row->file_path) : null,
            'mime_type'           => $row->mime_type,
            'file_size'           => $row->file_size ? (int) $row->file_size : null,
            'file_size_label'     => $this->fileSizeLabel($row->file_size),
            'document_type'       => $row->document_type,
            'document_type_label' => ucwords(str_replace('_', ' ', (string) $row->document_type)),
            'uploaded_by'         => $row->uploaded_by_name,
            'uploaded_by_initials'=> $row->uploaded_by_name ? $this->initialsOf($row->uploaded_by_name) : null,
            'created_at'          => $row->created_at,
            'created_label'       => $this->dateTimeLabel($row->created_at),
        ];
    }

    private function fileSizeLabel($bytes): ?string
    {
        if (!$bytes) {
            return null;
        }

        $bytes = (int) $bytes;

        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1048576, 1) . ' MB';
    }
}
