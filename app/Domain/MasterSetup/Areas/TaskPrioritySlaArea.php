<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\AI\Reports\ModuleDataSourceCatalog;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\Crm\Support\TicketSlaClock;
use App\Domain\Crm\Support\TicketSlaEscalator;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\Reports\ReportQueryExecutionService;
use App\Http\Controllers\Api\Crm\CrmTicketController;
use App\Http\Controllers\Api\TaskManagement\DeadlineExtensionController;
use App\Http\Controllers\Api\TaskManagement\LegacyTaskController;
use App\Http\Controllers\Api\TaskManagement\MyTasksController;
use App\Http\Controllers\Api\TaskManagement\SlaDefaultController;
use App\Http\Controllers\front_desk\BulkTaskController;
use App\Services\Dashboard\MeDashboardService;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Task > Task priorities and deadlines: how fast each priority is meant to be done, counted in working hours.
 *
 * The owner's answers of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D17): the clock counts WORKING hours only (the organisation writes its working hours, 09:00 to 18:00 until it changes them; the
 * weekly offs and the holidays are NOT settings here, they come from the Holiday calendar); ONE list of priorities for everybody, Low, Medium, High and Urgent in that fixed order, and the
 * organisation writes the hours each level is given. Not an area with an on / off (`liveState` stays null): a saved version applies from its effective day, and before any version the defaults
 * apply (`TaskSla::defaults`: no hours for any level, so nothing is filled in, exactly as tasks were made before).
 *
 * Settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible):
 *   - `work_start`, `work_end`: the working day the clock runs in (`TaskSla::deadline`);
 *   - `levels.<urgent|high|medium|low>.sla_hours`: the hours a task of that level is given. A new task whose maker typed no due date gets one from it (`TaskSla::applyDefault`, called by
 *     `LegacyTaskController::store` and `MyTasksController::quickAdd`), the Create Task modal shows it before the task is made (`SlaDefaultController::show`, `GET /api/task-management/sla-default`)
 *     and the priority lists show the hours (`TaskOptionSetService::priorities`);
 *   - `tickets_working_hours` (a yes / no, no until the organisation says yes): the SUPPORT TICKET response time AND, since 24 Dec 2026 (B9), its finish time are counted in the same working hours (the owner's answer D17 covers Task AND
 *     Support). It is read by `TicketSlaCalculator::forTicket` (through the organisation's `TicketSlaClock`), so the due time of a ticket, its badge and the escalation sweep follow, and the
 *     preview below works its example out with the same `TicketSlaCalculator::dueAtFor`. It is read from the organisation's own rule (a ticket has no person yet), and it is stored only when it
 *     is yes: an organisation that never turns it on keeps exactly the rule it had.
 *   - `levels.<urgent|high|medium|low>.label` (optional, the owner's answers D17 and D34 of 22 and 23 Dec 2026): the number and the order of the four levels are fixed, the WORDS are the
 *     organisation's ("Urgent" can be called "P1"), and the word shows everywhere the product prints one: the task screens, My dashboard, the CSV import, Automation, reports, exports and AI
 *     answers. The stored word stays the KEY ("Urgent" in `task.task_type`; nothing is migrated and a word is never stored there): the word is a label saved in this payload and read through
 *     `TaskSla::labelsFor`. It is 1 to 30 characters, tidied, with no `<` or `>`; the four words must all be different (capitals do not count), must not be the standard word of ANOTHER level
 *     and must not be the name of any priority the organisation made itself; an empty box, or the level's own standard word, is the standard word and is not stored. For the whole organisation
 *     only: a department, a category or a person cannot call a level something else (a task list is read by people of every department).
 * All of it is read through `TaskSla`, which the preview below also uses, so what the screen shows is what the task screens do. Tasks already made are not changed.
 */
final class TaskPrioritySlaArea extends Area
{
    public const KEY = TaskSla::AREA;

    /** The yes / no of the support ticket clock. */
    public const TICKETS_KEY = 'tickets_working_hours';

    /** The response time the preview's example ticket is given: an example, not the organisation's own (those are set in Support). */
    private const TICKET_EXAMPLE_HOURS = 4.0;

    private const NOT_A_SETTING = 'This is not a setting of task priorities and deadlines.';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'task';
    }

    public function title(): string
    {
        return 'Task priorities and deadlines';
    }

    public function purpose(): string
    {
        return 'How fast each priority is meant to be done, counted in working hours.';
    }

    public function scopes(): array
    {
        return [Scope::ORGANISATION, Scope::DEPARTMENT, Scope::CATEGORY, Scope::EMPLOYEE];
    }

    public function settings(): array
    {
        $sla = TaskSla::class;
        $create = [$sla . '::applyDefault', LegacyTaskController::class . '::store', MyTasksController::class . '::quickAdd', SlaDefaultController::class . '::show'];

        $settings = [
            new SettingDef(
                'work_start', 'Opening time', 'time',
                [$sla . '::policyFor', $sla . '::deadline', ...$create],
                null, null, null, TaskSla::DEFAULT_START, [], 'The time the working day begins.',
            ),
            new SettingDef(
                'work_end', 'Closing time', 'time',
                [$sla . '::policyFor', $sla . '::deadline', ...$create],
                null, null, null, TaskSla::DEFAULT_END, [], 'The time the working day ends. Weekly offs and holidays come from the Holiday calendar.',
            ),
        ];

        foreach (TaskSla::LEVELS as $key) {
            $settings[] = new SettingDef(
                'levels.' . $key . '.sla_hours', 'Working hours to finish ' . strtolower(self::article($key)) . ' ' . ucfirst($key) . ' task', 'whole',
                [$sla . '::policyFor', $sla . '::hoursFor', TaskOptionSetService::class . '::priorities', ...$create],
                'working hours', 1, TaskSla::MAX_HOURS, null, [], 'Leave empty for no automatic due time.',
            );
        }

        // Last, so the order of the six above is the one they always had. Off until the organisation says yes: tickets are timed round the clock, as they were.
        $settings[] = new SettingDef(
            self::TICKETS_KEY, 'Count support ticket response time in working hours only', 'flag',
            [
                $sla . '::ticketClockFor', TicketSlaCalculator::class . '::policiesFor', TicketSlaCalculator::class . '::forTicket', TicketSlaEscalator::class . '::escalateOverdue',
                CrmTicketController::class . '::index', CrmTicketController::class . '::show',
            ],
            null, null, null, false, [], 'Weekly offs and holidays are skipped, as for tasks. It covers the reply time and the finish time.',
        );

        // After those, so the seven above keep their places. One word for each level; every reader that shows a priority, or turns a typed word back into the stored one, is named.
        $options = TaskOptionSetService::class;
        $words = [
            $sla . '::labelsFor', $sla . '::labelFor', $sla . '::keyForWord', $options . '::priorities', $options . '::resolvePriority',
            SlaDefaultController::class . '::show', MeDashboardService::class . '::taskSummary', ReportQueryExecutionService::class . '::execute',
            ModuleDataSourceCatalog::class . '::run', DeadlineExtensionController::class . '::export', BulkTaskController::class . '::import', CoreProvider::class . '::createTask',
        ];
        foreach (TaskSla::LEVELS as $key) {
            $word = ucfirst($key);
            $settings[] = new SettingDef(
                'levels.' . $key . '.label', 'Word for ' . $word, 'text', $words,
                'characters', 1, TaskSla::LABEL_MAX, $word, [], 'What ' . $word . ' is called on screens, in reports, in exports and in answers. The stored word stays ' . $word . '.',
            );
        }

        return $settings;
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{work_start: "HH:MM", work_end: "HH:MM", levels: {urgent: {sla_hours: int|null}, high: ..., medium: ..., low: ...}}` and nothing else, plus `tickets_working_hours: true` when the
     * organisation counts support ticket response time in working hours. The opening and closing times must be given
     * and make a working day of 1 to 16 hours; a level's hours are a whole number from 1 to 720, and an empty box means "no automatic due time" (stored as null). A level left out is empty.
     * The stored payload always has all four levels, in the order Urgent, High, Medium, Low.
     *
     * A level may also carry `label`, the organisation's own word for it (`levels.urgent.label: "P1"`): tidied (outer spaces gone, a run of spaces one space), 1 to 30 characters, no `<` or `>`.
     * The four words must all be different, capitals not counting; a word may not be the standard word of ANOTHER level (renaming Urgent to "High" is refused) and may not be the name of a
     * priority the organisation made itself, active or switched off. An empty box, a missing word and the level's own standard word are all "no word": the level keeps its standard word and
     * NOTHING is stored, so a version saved without a word is byte for byte what it was before words existed. Every mistake is named next to its own box (`levels.urgent.label`).
     *
     * `tickets_working_hours` must be a real yes or no (`true` or `false`; anything else is refused next to its own switch). Left out, or `false`, it is no, and a no is NOT stored: an organisation
     * that never turns it on keeps the very rule (and the very stored text) it had before the switch existed.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['work_start', 'work_end', 'levels', self::TICKETS_KEY]) as $extra) {
            $errors[(string) $extra] = self::NOT_A_SETTING;
        }

        $tickets = false;
        if (array_key_exists(self::TICKETS_KEY, $payload)) {
            if (is_bool($payload[self::TICKETS_KEY])) {
                $tickets = $payload[self::TICKETS_KEY];
            } else {
                $errors[self::TICKETS_KEY] = 'Choose yes or no.';
            }
        }

        $start = TaskSla::time($payload['work_start'] ?? null);
        if ($start === null) {
            $errors['work_start'] = 'Enter the opening time as hours and minutes, like 09:00.';
        }
        $end = TaskSla::time($payload['work_end'] ?? null);
        if ($end === null) {
            $errors['work_end'] = 'Enter the closing time as hours and minutes, like 18:00.';
        }
        if ($start !== null && $end !== null && ! TaskSla::dayLengthOk($start, $end)) {
            $errors['work_end'] = TaskSla::minutes($end) - TaskSla::minutes($start) < TaskSla::MIN_DAY_MINUTES
                ? 'The closing time must be at least 1 hour after the opening time.'
                : 'A working day can be at most 16 hours long: the closing time must be no more than 16 hours after the opening time.';
        }

        $hours = array_fill_keys(TaskSla::LEVELS, null);
        $words = [];   // level key => the word that was typed for it, only for a level that is really renamed
        $levels = $payload['levels'] ?? [];
        if (! is_array($levels)) {
            $errors['levels'] = 'Give the working hours for Urgent, High, Medium and Low.';
        } else {
            foreach (array_diff(array_keys($levels), TaskSla::LEVELS) as $extra) {
                $errors['levels.' . $extra] = self::NOT_A_SETTING;
            }

            foreach (TaskSla::LEVELS as $key) {
                if (! array_key_exists($key, $levels)) {
                    continue;   // a level left out has no clock
                }
                $entry = $levels[$key];
                if (! is_array($entry)) {
                    $errors['levels.' . $key] = 'Give the working hours for this priority.';

                    continue;
                }
                foreach (array_diff(array_keys($entry), ['sla_hours', 'label']) as $extra) {
                    $errors['levels.' . $key . '.' . $extra] = self::NOT_A_SETTING;
                }

                // the organisation's own word for this level; an empty box is no word and is not a mistake
                $tidy = TaskSla::tidyLabel($entry['label'] ?? null);
                if ($tidy === null) {
                    if (($entry['label'] ?? null) !== null) {
                        $errors['levels.' . $key . '.label'] = 'Enter the word as text, 1 to ' . TaskSla::LABEL_MAX . ' characters.';
                    }
                } elseif ($tidy !== '') {
                    $problem = TaskSla::labelProblem($tidy);
                    if ($problem === TaskSla::LABEL_TOO_LONG) {
                        $errors['levels.' . $key . '.label'] = 'Use at most ' . TaskSla::LABEL_MAX . ' characters.';
                    } elseif ($problem === TaskSla::LABEL_BAD_CHARACTERS) {
                        $errors['levels.' . $key . '.label'] = 'Do not use < or > in a word.';
                    } elseif ($tidy !== ucfirst($key)) {
                        $words[$key] = $tidy;   // a level's own standard word is no word at all
                    }
                }

                $asked = $entry['sla_hours'] ?? null;
                if ($asked === null || (is_string($asked) && trim($asked) === '')) {
                    continue;   // an empty box: no automatic due time
                }
                $n = TaskSla::hours($asked);
                if ($n === null) {
                    $errors['levels.' . $key . '.sla_hours'] = 'Enter a whole number of working hours from 1 to ' . TaskSla::MAX_HOURS . ', or leave it empty for no automatic due time.';
                } else {
                    $hours[$key] = $n;
                }
            }
        }

        // The words that were typed must be told apart on every screen and in every report: not another level's standard word, not another typed word, and not the name of a priority the
        // organisation made itself (it may have switched that one off: tasks still carry its name). A box that is wrong already is left out, so one mistake does not hide another.
        foreach (TaskSla::sharedLabels($words) as $key) {
            $errors['levels.' . $key . '.label'] = self::takenMessage($key, $words[$key]);
        }
        if ($words !== []) {
            $own = $this->customNames($tenant);
            foreach ($words as $key => $word) {
                if (! isset($errors['levels.' . $key . '.label']) && in_array(mb_strtolower($word), $own, true)) {
                    $errors['levels.' . $key . '.label'] = 'A priority of your own is already called this. Choose a different word.';
                }
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        $clean = ['work_start' => $start, 'work_end' => $end, 'levels' => []];
        foreach (TaskSla::LEVELS as $key) {
            $clean['levels'][$key] = ['sla_hours' => $hours[$key]];
            if (isset($words[$key])) {
                $clean['levels'][$key]['label'] = $words[$key];   // only a word that was really chosen is stored
            }
        }
        if ($tickets) {
            $clean[self::TICKETS_KEY] = true;
        }

        return $clean;
    }

    /**
     * The support ticket switch belongs to the whole organisation: a ticket has no department, category or person when it is made, so only the organisation's own rule is ever read for it
     * (`TaskSla::ticketClockFor`). Saved on a department, a category or a person it would do nothing, so it is refused THERE, next to the switch, instead of being accepted and ignored.
     */
    public function beforeSave(int $tenant, string $scopeType, string $scopeId, array $payload, string $today): void
    {
        if ($scopeType === Scope::ORGANISATION) {
            return;
        }

        $errors = [];
        if (($payload[self::TICKETS_KEY] ?? false) === true) {
            $errors[self::TICKETS_KEY] = 'Support tickets are timed for the whole organisation. Turn this on in the rule for everyone, not for one department, category or person.';
        }
        // The words of the four levels are the organisation's: a task list is read by people of every department, so one department calling Urgent "P1" would make the same task say two things.
        foreach (TaskSla::LEVELS as $key) {
            if (is_array($payload['levels'][$key] ?? null) && ($payload['levels'][$key]['label'] ?? '') !== '') {
                $errors['levels.' . $key . '.label'] = 'The words for priorities are the same for the whole organisation. Set them in the rule for everyone, not for one department, category or person.';
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        [$start, $end, $hours, $tickets] = self::read($payload);

        $work = 'Working hours are ' . $start . ' to ' . $end . '.';
        $out = [['key' => 'work', 'label' => 'Working hours', 'sentence' => $work, 'short' => $work]];

        // each level is said with the organisation's own word for it ("A P1 task"), and the article is picked from that word
        $words = self::wordsOf($payload);
        foreach (TaskSla::LEVELS as $key) {
            $word = $words[$key];
            $sentence = $hours[$key] !== null
                ? self::article($word) . ' ' . $word . ' task is due ' . $hours[$key] . ' working ' . self::plural($hours[$key], 'hour') . ' after it is made.'
                : self::article($word) . ' ' . $word . ' task gets no automatic due time.';
            $out[] = ['key' => $key, 'label' => $word, 'sentence' => $sentence, 'short' => $sentence];
        }

        // last, so each sentence above keeps its place
        $out[] = ['key' => 'tickets', 'label' => 'Support tickets', 'sentence' => self::ticketsSentence($tickets), 'short' => self::ticketsSentence($tickets)];

        return $out;
    }

    /**
     * What this policy does, worked out by the SAME functions the task screens use (`TaskSla::deadline`).
     *
     * A typical task is made two hours before closing time on the first working day on or after `as_of` (the screen sends today), so a clock that runs over a night shows; each level that has
     * hours gets one example. A named person only says whose calendar it is (their department's holidays): the working hours and the hours of each level come from the policy being looked at,
     * exactly as the leave preview applies the policy being edited to the person.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id`, `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        [$start, $end, $hours, $tickets] = self::read($payload);
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);

        $person = null;
        $department = null;
        $userId = (int) ($subject['user_id'] ?? 0);
        if ($userId > 0) {
            $row = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', $userId)->first(['id', 'first_name', 'last_name', 'department_id']);
            if ($row !== null) {
                $person = ['id' => (int) $row->id, 'name' => trim($row->first_name . ' ' . $row->last_name)];
                $department = $row->department_id !== null && (int) $row->department_id > 0 ? (int) $row->department_id : null;
            }
        }

        $sla = app(TaskSla::class);
        $made = $sla->exampleMadeAt($tenant, $department, $asOf, $start, $end);

        $examples = [];
        $lines = ['work' => 'Working hours are ' . $start . ' to ' . $end . '.'];
        $words = self::wordsOf($payload);
        foreach (TaskSla::LEVELS as $key) {
            $name = $words[$key];   // the organisation's own word for the level, or its standard word
            $lines[$key] = self::article($name) . ' ' . $name . ' task gets no automatic due time.';
            if ($hours[$key] === null) {
                continue;
            }

            $due = null;
            if ($made !== null) {
                try {
                    $due = $sla->deadline($tenant, $department, $made, $hours[$key], $start, $end);
                } catch (UnexpectedValueException) {
                    // no working time at all in the calendar: said below
                }
            }
            if ($due === null) {
                $lines[$key] = 'No example can be shown for ' . strtolower(self::article($name)) . ' ' . $name . ' task: the calendar has no working day in the next year.';

                continue;
            }

            $examples[] = ['level' => $key, 'name' => $name, 'sla_hours' => $hours[$key], 'made' => $made->format('Y-m-d H:i'), 'due' => $due->format('Y-m-d H:i')];
            $lines[$key] = self::article($name) . ' ' . $name . ' task made on ' . self::say($made) . ' is due on ' . self::say($due) . '.';
        }

        // The support ticket example. A ticket belongs to the organisation and not to a person, so it is made on the first working day of the organisation's own calendar (no department),
        // and its due moment is worked out by the SAME `TicketSlaCalculator::dueAtFor` the Tickets screens and the escalation sweep use, with the rule being edited on screen.
        $lines['tickets'] = self::ticketsSentence($tickets);
        $ticket = null;
        $ticketMade = $department === null ? $made : $sla->exampleMadeAt($tenant, null, $asOf, $start, $end);
        if ($ticketMade !== null) {
            $clock = TicketSlaClock::given($tenant, $tickets, $start, $end, $sla->calendar($tenant, null));
            $ticketDue = CarbonImmutable::instance(TicketSlaCalculator::dueAtFor(Carbon::instance($ticketMade), self::TICKET_EXAMPLE_HOURS, $clock));

            $ticket = ['working_hours' => $tickets, 'response_hours' => self::TICKET_EXAMPLE_HOURS, 'made' => $ticketMade->format('Y-m-d H:i'), 'due' => $ticketDue->format('Y-m-d H:i')];
            $lines['tickets'] = 'A support ticket with a ' . self::sayHours(self::TICKET_EXAMPLE_HOURS) . '-hour response made on ' . self::say($ticketMade) . ' is due on ' . self::say($ticketDue) . '.';
        } elseif ($tickets) {
            $lines['tickets'] = 'No example can be shown for a support ticket: the calendar has no working day in the next year.';
        }

        // Said once, and only when the organisation has really renamed a level (the owner's answer D34): the new word is printed everywhere, the stored word is not changed.
        if (TaskSla::cleanLabels($payload) !== []) {
            $lines['words'] = 'Reports, exports and answers use these words too. The stored word is not changed.';
        }

        return [
            'as_of' => $asOf,
            'typical' => $person === null,
            'person' => $person,
            'work' => ['start' => $start, 'end' => $end],
            'examples' => $examples,
            'ticket' => $ticket,
            'lines' => $lines,
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What "Applies to" needs (departments, the employee categories and whether the organisation has the category field), served exactly as the Leave policy serves them. `months` and
     * `leave_types` belong to the Leave form; they are empty here so the screen's one `AreaPickers` shape holds for every area.
     */
    public function pickers(int $tenant): array
    {
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->orderBy('department')->get(['id', 'department'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => (string) $d->department])->all();

        $categoryField = (new DbSubjectFacts())->categoryFieldId($tenant);
        $categories = [];
        if ($categoryField !== null) {
            $categories = DB::table('tblfields_data')->where('field_id', $categoryField)->orderBy('id')->get(['display_value', 'display_text'])
                ->map(fn ($o) => ['value' => (string) $o->display_value, 'label' => (string) $o->display_text])->all();
        }

        return [
            'months' => [],
            'leave_types' => [],
            'departments' => $departments,
            'categories' => $categories,
            'category_field' => $categoryField !== null,
        ];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A payload as the words and the preview read it: the two times, the hours of each level and whether support tickets are timed in working hours, each falling back to the default when it
     * is missing or not valid (a stored payload is always clean, but the sentences of an old version are read through here too; only a real `true` is yes).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, ?int>, 3: bool}
     */
    private static function read(array $payload): array
    {
        $start = TaskSla::time($payload['work_start'] ?? null) ?? TaskSla::DEFAULT_START;
        $end = TaskSla::time($payload['work_end'] ?? null) ?? TaskSla::DEFAULT_END;

        $hours = [];
        foreach (TaskSla::LEVELS as $key) {
            $entry = is_array($payload['levels'] ?? null) ? ($payload['levels'][$key] ?? null) : null;
            $hours[$key] = is_array($entry) ? TaskSla::hours($entry['sla_hours'] ?? null) : null;
        }

        return [$start, $end, $hours, ($payload[self::TICKETS_KEY] ?? false) === true];
    }

    /** What the organisation has chosen for support tickets, in one sentence. */
    private static function ticketsSentence(bool $workingHours): string
    {
        return $workingHours ? 'Support tickets are timed in working hours.' : 'Support tickets are timed round the clock.';
    }

    /** "4" for 4.0 and "2.5" for 2.5: a number of hours as a person writes it. */
    private static function sayHours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    /** "Mon 4 Jan at 4:00 PM": the way a person writes a moment. */
    private static function say(CarbonImmutable $moment): string
    {
        return $moment->format('D j M') . ' at ' . $moment->format('g:i A');
    }

    /**
     * "An Urgent" / "A High" / "A P1" / "An S1": the article that goes before the name of a level, picked from the word as it is SPOKEN. A word is read by its first letter (a, e, i, o, u: "An
     * Urgent", "An Express"); a one-letter-plus-digits code such as "P1" is read by the NAME of its letter, so "S1", "F1", "M1", "L1", "N1", "R1", "X1" (and "A1", "E1", "H1", "I1", "O1") take "An" and
     * every other letter ("P1", "B2", "U1") takes "A".
     */
    private static function article(string $word): string
    {
        $first = mb_strtolower(mb_substr($word, 0, 1));
        $spoken = preg_match('/^\p{L}\d+$/u', $word) === 1 ? ['a', 'e', 'f', 'h', 'i', 'l', 'm', 'n', 'o', 'r', 's', 'x'] : ['a', 'e', 'i', 'o', 'u'];

        return in_array($first, $spoken, true) ? 'An' : 'A';
    }

    /**
     * The word each level has under a payload: the organisation's own where it chose one, the standard word everywhere else. Always all four, by level key (`urgent`), so a sentence or a preview
     * can always be made, even from an old or half-written payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private static function wordsOf(array $payload): array
    {
        $saved = TaskSla::cleanLabels($payload);
        $words = [];
        foreach (TaskSla::LEVELS as $key) {
            $words[$key] = $saved[ucfirst($key)] ?? ucfirst($key);
        }

        return $words;
    }

    /** Why a word that is taken cannot be used: it is the standard word of another level, or another level was given it too. */
    private static function takenMessage(string $key, string $word): string
    {
        foreach (TaskSla::LEVELS as $other) {
            if ($other !== $key && mb_strtolower(ucfirst($other)) === mb_strtolower($word)) {
                return ucfirst($other) . ' is the standard word of another priority. Choose a different word.';
            }
        }

        return 'Two priorities cannot have the same word.';
    }

    /**
     * The names of the priorities this organisation made itself, switched on or off, in lower case: a word that is one of them would make two priorities read the same. A host without the
     * priorities table has none.
     *
     * @return list<string>
     */
    private function customNames(int $tenant): array
    {
        try {
            return DB::table('task_management_priorities')->where('sub_institute_id', $tenant)->pluck('name')->map(static fn ($name): string => mb_strtolower(trim((string) $name)))->all();
        } catch (QueryException $e) {
            if (TaskSla::isMissingSchema($e)) {
                return [];
            }

            throw $e;
        }
    }

    private static function plural(int $n, string $word): string
    {
        return $n === 1 ? $word : $word . 's';
    }
}
