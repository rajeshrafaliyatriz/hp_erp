<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\TaskManagement\LegacyTaskController;
use App\Http\Controllers\Api\TaskManagement\MyTasksController;
use App\Http\Controllers\Api\TaskManagement\SlaDefaultController;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\CarbonImmutable;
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
 *     and the priority lists show the hours (`TaskOptionSetService::priorities`).
 * All of it is read through `TaskSla`, which the preview below also uses, so what the screen shows is what the task screens do. Tasks already made are not changed.
 */
final class TaskPrioritySlaArea extends Area
{
    public const KEY = TaskSla::AREA;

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

        return $settings;
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{work_start: "HH:MM", work_end: "HH:MM", levels: {urgent: {sla_hours: int|null}, high: ..., medium: ..., low: ...}}` and nothing else. The opening and closing times must be given
     * and make a working day of 1 to 16 hours; a level's hours are a whole number from 1 to 720, and an empty box means "no automatic due time" (stored as null). A level left out is empty.
     * The stored payload always has all four levels, in the order Urgent, High, Medium, Low.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['work_start', 'work_end', 'levels']) as $extra) {
            $errors[(string) $extra] = self::NOT_A_SETTING;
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
                foreach (array_diff(array_keys($entry), ['sla_hours']) as $extra) {
                    $errors['levels.' . $key . '.' . $extra] = self::NOT_A_SETTING;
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

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        $clean = ['work_start' => $start, 'work_end' => $end, 'levels' => []];
        foreach (TaskSla::LEVELS as $key) {
            $clean['levels'][$key] = ['sla_hours' => $hours[$key]];
        }

        return $clean;
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        [$start, $end, $hours] = self::read($payload);

        $work = 'Working hours are ' . $start . ' to ' . $end . '.';
        $out = [['key' => 'work', 'label' => 'Working hours', 'sentence' => $work, 'short' => $work]];

        foreach (TaskSla::LEVELS as $key) {
            $sentence = $hours[$key] !== null
                ? self::article($key) . ' ' . ucfirst($key) . ' task is due ' . $hours[$key] . ' working ' . self::plural($hours[$key], 'hour') . ' after it is made.'
                : self::article($key) . ' ' . ucfirst($key) . ' task gets no automatic due time.';
            $out[] = ['key' => $key, 'label' => ucfirst($key), 'sentence' => $sentence, 'short' => $sentence];
        }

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
        [$start, $end, $hours] = self::read($payload);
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
        foreach (TaskSla::LEVELS as $key) {
            $name = ucfirst($key);
            $lines[$key] = self::article($key) . ' ' . $name . ' task gets no automatic due time.';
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
                $lines[$key] = 'No example can be shown for ' . strtolower(self::article($key)) . ' ' . $name . ' task: the calendar has no working day in the next year.';

                continue;
            }

            $examples[] = ['level' => $key, 'name' => $name, 'sla_hours' => $hours[$key], 'made' => $made->format('Y-m-d H:i'), 'due' => $due->format('Y-m-d H:i')];
            $lines[$key] = self::article($key) . ' ' . $name . ' task made on ' . self::say($made) . ' is due on ' . self::say($due) . '.';
        }

        return [
            'as_of' => $asOf,
            'typical' => $person === null,
            'person' => $person,
            'work' => ['start' => $start, 'end' => $end],
            'examples' => $examples,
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
     * A payload as the words and the preview read it: the two times and the hours of each level, each falling back to the default when it is missing or not valid (a stored payload is
     * always clean, but the sentences of an old version are read through here too).
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string, 2: array<string, ?int>}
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

        return [$start, $end, $hours];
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

    /** "An Urgent" / "A High": the article that goes before the name of a level. */
    private static function article(string $key): string
    {
        return in_array($key[0], ['a', 'e', 'i', 'o', 'u'], true) ? 'An' : 'A';
    }

    private static function plural(int $n, string $word): string
    {
        return $n === 1 ? $word : $word . 's';
    }
}
