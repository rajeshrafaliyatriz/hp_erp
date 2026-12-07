<?php

namespace App\Console\Commands;

use App\Services\Lms\CourseAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * THE SWEEP FOR SCENARIO B (Track EV-B, 7 Dec 2026): "which active courses have lessons and no valid assessment, and who is waiting on them?"
 *
 *   php artisan lms:sync-course-assessments --tenant=3                          DRY RUN (the default): what it would raise, reopen, resolve and close, which learners it would mark, how it would tell people
 *   php artisan lms:sync-course-assessments --tenant=3 --apply                  raises / updates the alerts of ONE organisation after saving a before-image, marks the learners who had already finished,
 *                                                                               tells the people who were waiting for an assessment that is now ready, and saves a summary
 *   --all-tenants                                                               every organisation (a dry run; --apply with it is allowed, deliberately)
 *   --course=ID                                                                 one course of the organisation
 *   --notify=auto|each|none                                                     auto (default): more than 3 NEW alerts in an organisation are raised silently and announced by ONE digest
 *   --connection=live                                                           the database (without it only the dev host is used)
 *
 * SILENT FIRST RUN. 49 courses on DB3 would raise an alert (35 in organisation 3). A notice per course would be 35 messages to the same five people, so a sweep that would raise more than
 * three new alerts in one organisation raises them silently and records ONE digest notice for that organisation. Later sweeps raise one alert at a time and notify each.
 *
 * WRITES, when applied (and nothing else): `lms_course_alerts` rows, the "waiting" marker on enrolments of learners who finished the lessons of a course with no valid assessment, and
 * EVENTS (`lms.assessment_missing`, `lms.assessment_ready`) which the notification dispatcher delivers IN-APP when `events:react` runs. It never sends a message itself, never issues a
 * certificate, never records evidence or a level, and never touches progress. Idempotent: a second run changes nothing but `times_seen` / `last_seen_at`.
 *
 * Needs the draft migrations 091700 and 091800 (EV-A) on the database; without them it says so and writes nothing. Needs the two templates of the EV-B draft SQL for notices; without them it
 * still raises the alerts (the state is the truth) and says no notice was recorded.
 */
class SyncCourseAssessmentsCommand extends Command
{
    public const FORMAT = 'lms-sync-course-assessments/1';

    protected $signature = 'lms:sync-course-assessments
        {--tenant= : The organisation id}
        {--all-tenants : Every organisation}
        {--course= : One course of the organisation}
        {--apply : Write (default: a dry run that writes nothing)}
        {--notify=auto : auto | each | none}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/lms-assessment-alerts)}';

    protected $description = 'Dry run by default: raise, update and resolve the "needs an assessment" alerts of courses that have lessons and no valid assessment, mark the learners who are waiting, and tell people once.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $mode = (string) $this->option('notify');
        if (! in_array($mode, ['auto', 'each', 'none'], true)) {
            $this->error('--notify must be auto, each or none.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $all = (bool) $this->option('all-tenants');
        $tenantOption = (string) $this->option('tenant');
        if (! $all && ($tenantOption === '' || ! ctype_digit($tenantOption) || (int) $tenantOption <= 0)) {
            $this->error('Name the organisation with --tenant=<id> (or --all-tenants). A sweep of one organisation never touches another.');

            return self::INVALID;
        }
        $course = $this->option('course');
        if ($course !== null && $course !== '' && (! ctype_digit((string) $course) || (int) $course <= 0)) {
            $this->error('--course must be a course id (a whole number above 0).');

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            $label = $explicit ?? $previous;
            if (! CourseAlerts::ready()) {
                $this->error("Connection {$label} has no `lms_course_alerts` table or no `awaiting_assessment_since` column yet: the EV-A migrations 091700 and 091800 have not run there, so nothing was read or written.");

                return self::FAILURE;
            }

            $alerts = app(CourseAlerts::class);
            $tenants = $all ? $alerts->tenants() : [(int) $tenantOption];
            $this->line('lms:sync-course-assessments - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $label . ' - ' . ($all ? count($tenants) . ' organisation(s)' : 'organisation ' . $tenants[0]));

            foreach ($tenants as $sid) {
                if ($apply) {
                    $before = $this->beforeImage($label, $sid);
                    if ($before === null) {
                        return self::FAILURE;
                    }
                }

                $options = ['notify' => $mode] + ($course !== null && $course !== '' ? ['course' => (int) $course] : []);
                $report = $alerts->sweep($sid, $apply, $options);
                $this->report($report, $apply);

                if ($apply) {
                    $summary = $this->summaryPath($label, $sid, $before ?? '');
                    $this->save($summary, ['format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $label, 'tenant' => $sid, 'before_image' => $before, 'report' => $report]);
                    $this->line("  summary saved to {$summary}");
                }
            }

            if (! $apply) {
                $this->line('Nothing was written. Add --apply to write; a before-image is saved first.');
            }

            return self::SUCCESS;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /** @param  array<string, mixed>  $r */
    private function report(array $r, bool $apply): void
    {
        $out = $r['outcomes'];
        $n = fn (string $k) => (int) ($out[$k] ?? 0);

        $this->line("organisation {$r['tenant']}: {$r['courses']} course(s) looked at");
        $this->line('  ' . ($apply ? 'raised ' : 'would raise ') . $n('raised') . ', ' . ($apply ? 'reopened ' : 'would reopen ') . $n('reopened') . ', ' . ($apply ? 'resolved ' : 'would resolve ') . $n('resolved')
            . ', ' . ($apply ? 'closed ' : 'would close ') . $n('closed') . ', seen again ' . ($n('bumped') + $n('kept_dismissed')) . ' (' . $n('kept_dismissed') . ' of them dismissed), nothing needed ' . ($n('ok') + $n('skipped')));

        if ($r['reasons'] !== []) {
            ksort($r['reasons']);
            $this->line('  why: ' . implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($r['reasons']), $r['reasons'])));
        }
        $this->line('  ' . $r['would_mark'] . ' learner' . ($r['would_mark'] === 1 ? '' : 's') . ($apply ? ' marked' : ' would be marked') . ' as waiting (they finished the lessons and hold no certificate); ' . $r['waiting'] . ' waiting in all');

        $newly = (int) $r['newly'];
        if ($r['silent']) {
            $this->line("  notices: {$newly} new alert(s) is more than " . CourseAlerts::DIGEST_ABOVE . ', so they are raised silently and announced by ONE digest to the organisation\'s administrators and HR'
                . ($apply ? ($r['digest'] ? ' (recorded)' : ' (NOT recorded: see the template line)') : ''));
        } else {
            $this->line('  notices: ' . ($apply ? $r['missing_notices'] : $newly) . ' "needs an assessment" notice(s), one per new alert; no digest');
        }
        $this->line('  learners to tell that an assessment is ready: ' . ($apply ? $r['ready_notified'] . ' told, ' . $r['ready_pending'] . ' still to tell' : $r['ready_pending'] . ' (once each, 200 per batch)'));

        foreach ($r['templates'] as $event => $ready) {
            if (! $ready) {
                $this->warn("  template: no active in-app template for {$event} on this database, so no notice is recorded for it (the alerts are still raised). Load the EV-B template SQL first.");
            }
        }

        foreach (array_slice($r['rows'], 0, 15) as $row) {
            $this->line(sprintf('    course %d  %-40s %-14s %-20s waiting %d', $row['course_id'], mb_substr($row['course'], 0, 40), $row['outcome'], (string) $row['reason'], $row['waiting']));
        }
        if (count($r['rows']) > 15) {
            $this->line('    ... and ' . (count($r['rows']) - 15) . ' more');
        }
    }

    /** Save what is about to change; null (and an error line) when it cannot be saved, so nothing is written. */
    private function beforeImage(string $connection, int $tenant): ?string
    {
        $path = $this->folder() . '/lms-assessment-alerts-' . now()->format('Ymd-His') . "-org{$tenant}-before.json";
        $data = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'tenant' => $tenant,
            'alerts' => DB::table(CourseAlerts::TABLE)->where('sub_institute_id', $tenant)->get()->map(fn ($r) => (array) $r)->all(),
            'marked_enrolment_ids' => DB::table('lms_course_enroll')->where('sub_institute_id', $tenant)->whereNotNull('awaiting_assessment_since')->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'notified_enrolment_ids' => DB::table('lms_course_enroll')->where('sub_institute_id', $tenant)->whereNotNull('assessment_ready_notified_at')->pluck('id')->map(fn ($v) => (int) $v)->all(),
        ];
        if (! $this->save($path, $data)) {
            $this->error("The before-image could not be saved to {$path}, so nothing was written.");

            return null;
        }
        $this->line("  before-image saved to {$path}");

        return $path;
    }

    private function summaryPath(string $connection, int $tenant, string $before): string
    {
        return $before !== '' ? preg_replace('/-before\.json$/', '-summary.json', $before) : $this->folder() . "/lms-assessment-alerts-org{$tenant}-summary.json";
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');
        $dir = is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/lms-assessment-alerts');
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    private function save(string $path, array $data): bool
    {
        return file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
    }
}
