<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/task-management/sla-default?priority=<name>&assignee_id=<id, optional>&from=<Y-m-d H:i, optional>
 *
 * What an organisation's own Master Setup > Task priorities and deadlines says about ONE priority for ONE person at one moment: the working hours it is given, the due date and time a task
 * made then would get, and which level of the organisation said so. The Create Task modal asks it when a priority is picked, so the due date it shows BEFORE the task is made is the one
 * the task gets: both come from `TaskSla::dueFor`, the same call `TaskSla::applyDefault` fills a new task from.
 *
 *   data: { hours: int|null, due_date: 'Y-m-d'|null, time_end: 'HH:MM'|null, source: 'organisation'|'department'|'category'|'employee'|'custom'|'default', label: string }
 *
 * `priority` may be the key ("Urgent") or the word the organisation calls it ("P1"), in any capitals (`TaskOptionSetService::resolvePriority`); `label` is the word a person reads for it.
 *
 * `hours`, `due_date` and `time_end` are all null when the priority has no clock (no hours for that level, a custom priority with none, or a calendar with no working time): the screen
 * says nothing then. The person is `assignee_id` when it names someone of the caller's organisation (their policy and their department's holidays), the caller when it is left out; a person of
 * another organisation (or no one at all) is "not found", never "forbidden", so ids cannot be probed. `from` is the moment the task would be made on the ORGANISATION's own clock (now by
 * default). A priority that is not one of the four levels or an active custom priority of the organisation is refused (422), exactly as creating a task with it would be.
 * It lives in `routes/master_setup.php` with the middleware of the other `/task-management` reads (`task.sanitize`); the caller and the organisation come from the token only.
 */
final class SlaDefaultController extends Controller
{
    use ResolvesApiIdentity;

    public function show(Request $request, TaskOptionSetService $options, TaskSla $sla)
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenant = (int) $identity['sub_institute_id'];

        $asked = trim((string) $request->query('priority', ''));
        if ($asked === '') {
            return $this->refuse('Choose a priority.', ['priority' => 'Choose a priority.']);
        }
        $priority = $options->resolvePriority($tenant, $asked);
        if ($priority === null) {
            return $this->refuse('Unknown priority for this organisation.', ['priority' => 'Unknown priority for this organisation.']);
        }

        $subject = (int) $identity['user_id'];
        $assignee = $request->query('assignee_id');
        if ($assignee !== null && trim((string) $assignee) !== '') {
            $assignee = trim((string) $assignee);
            if (! ctype_digit($assignee) || (int) $assignee <= 0) {
                return $this->refuse('Choose the person the task is for.', ['assignee_id' => 'Choose the person the task is for.']);
            }
            // 404 for a person who is not in the caller's organisation, and for no one at all: the same answer, so ids cannot be probed.
            if (! DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', (int) $assignee)->exists()) {
                return response()->json(['status' => 0, 'message' => 'That person was not found.'], 404);
            }
            $subject = (int) $assignee;
        }

        $zone = TenantClock::timezone($tenant);
        $from = null;
        $given = trim((string) $request->query('from', ''));
        if ($given !== '') {
            $from = self::moment($given, $zone);
            if ($from === null) {
                return $this->refuse('Write the time as year-month-day hours:minutes, like 2027-01-04 16:00.', ['from' => 'Write the time as year-month-day hours:minutes, like 2027-01-04 16:00.']);
            }
        }

        $clock = $sla->dueFor($tenant, $subject, $priority, $from);

        return response()->json([
            'status' => 1,
            'message' => 'Default due time.',
            'data' => [
                'hours' => $clock['hours'],
                'due_date' => $clock['due']?->toDateString(),
                'time_end' => $clock['due']?->format('H:i'),
                'source' => $clock['source'],
                // The word a person reads for the priority asked about (the organisation's own word for Urgent, High, Medium or Low, a custom priority's own name). The key is what was asked.
                'label' => $sla->labelFor($tenant, $priority),
            ],
        ]);
    }

    /** "2027-01-04 16:00" (or "2027-01-04T16:00", what a time box sends) on the organisation's clock, or null when it is not a real moment written that way. */
    private static function moment(string $text, string $zone): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})$/', $text, $m) !== 1) {
            return null;
        }
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i', $m[1] . ' ' . $m[2], $zone);
        } catch (\Throwable) {
            return null;   // an hour 25 or a 30th of February: not a moment
        }

        return $parsed !== false && $parsed->format('Y-m-d H:i') === $m[1] . ' ' . $m[2] ? $parsed : null;
    }

    /** @param array<string, string> $errors */
    private function refuse(string $message, array $errors)
    {
        return response()->json(['status' => 0, 'message' => $message, 'errors' => $errors], 422);
    }
}
