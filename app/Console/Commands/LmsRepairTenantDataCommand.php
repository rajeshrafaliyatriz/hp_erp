<?php

namespace App\Console\Commands;

use App\Services\Lms\CourseCompletion;
use App\Services\Lms\CourseLifecycle;
use App\Support\ColumnExists;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repairs the wrong LMS rows of ONE organisation (owner decision D4, 9 Dec 2026: "do it on db3, tenant 6 only"). Dry run by default.
 *
 *   php artisan lms:repair-tenant-data --tenant=6                         DRY RUN: every row it would touch, before -> after; only SELECT is sent
 *   php artisan lms:repair-tenant-data --tenant=6 --apply                 before-image first, then the changes in ONE transaction, then a summary
 *   php artisan lms:repair-tenant-data --rollback=<before-image.json> --apply     puts every changed value back, removes the history rows it added
 *   --connection=<name>     without it only the default connection (dev / sqlite test) is used; the live host must be named, and the owner must have said go for that tenant
 *   --image-dir=<directory> where the before-image and the summary are written (default Docs/lms-audit/_evidence/repair)
 *
 * It repairs only what is wrong beyond argument, and it MARKS rather than removes (soft delete; nothing is hard-deleted; each change is in the before-image):
 *   R1  progress rows that point at a lesson that was deleted (or belongs to another course): soft-deleted, so the learner's percentage can no longer exceed what exists.
 *   R4  an assignment whose status disagrees with the learner's enrolment (Completed vs not completed, In Progress vs never opened): status and progress are re-derived FROM THE ENROLMENT
 *       (Completed 100 / In Progress with the lesson percentage / Not Started 0). No event is written, nothing is completed that was not.
 *   R5  duplicate live enrolments of one person on one course: the most advanced row stays (completed, in-progress, enrolled, pending; then the oldest), the others are soft-deleted.
 *   R7  a completed enrolment with no row in lms_course_completion_history (only where that table exists): one history row, source `override` (or `assessment` when a certificate exists).
 * It REPORTS and never changes:
 *   R2  published courses with no lesson (website cards of category "Product Learning" are empty BY DESIGN and are not listed);
 *   R3  completed enrolments on courses that have lessons but show no lesson done and no certificate (an unearned completion: the owner decides);
 *   R6  competency-map rows of deleted courses (the table has no soft delete).
 * Re-running changes nothing. Rows of other organisations are never selected.
 */
class LmsRepairTenantDataCommand extends Command
{
    public const FORMAT = 'lms-repair-tenant-data/1';

    private const RANK = ['completed' => 4, 'in-progress' => 3, 'enrolled' => 2, 'pending' => 1];

    protected $signature = 'lms:repair-tenant-data
        {--tenant= : The ONE organisation id to repair (required)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a before-image written by an earlier --apply (needs --apply)}
        {--connection= : Connection name. Without it only the default connection is used}
        {--image-dir= : Directory for the before-image and the summary}';

    protected $description = 'Dry run by default: repair the wrong LMS rows of ONE organisation (progress on deleted lessons, assignment vs enrolment drift, duplicate enrolments, missing history). --apply writes (before-image first); --rollback restores.';

    public function handle(): int
    {
        $connection = (string) ($this->option('connection') ?: config('database.default'));
        if ($connection !== config('database.default')) {
            // CourseCompletion and the rest of the LMS services read through the default connection.
            config(['database.default' => $connection]);
            DB::setDefaultConnection($connection);
        }
        $db = DB::connection($connection);
        $apply = (bool) $this->option('apply');
        $dir = (string) ($this->option('image-dir') ?: base_path('Docs/lms-audit/_evidence/repair'));

        if ($this->option('rollback')) {
            return $this->rollback($db, (string) $this->option('rollback'), $apply);
        }

        $tenant = (int) $this->option('tenant');
        if ($tenant <= 0) {
            $this->error('Name the ONE organisation: --tenant=<id>.');

            return 1;
        }

        $plan = [
            'R1_progress_on_deleted_lessons' => $this->r1($db, $tenant),
            'R4_assignment_vs_enrolment' => $this->r4($db, $tenant),
            'R5_duplicate_enrolments' => $this->r5($db, $tenant),
            'R7_history_backfill' => $this->r7($db, $tenant),
        ];
        $report = [
            'R2_published_courses_without_a_lesson' => $this->r2($db, $tenant),
            'R3_completed_without_any_lesson_done' => $this->r3($db, $tenant),
            'R6_stale_competency_map_rows' => $this->r6($db, $tenant),
        ];

        $this->info(($apply ? 'APPLY' : 'DRY RUN') . " on connection '{$connection}', organisation {$tenant}.");
        $total = 0;
        foreach ($plan as $name => $rows) {
            $total += count($rows);
            $this->line(sprintf('  %-40s %d row(s) to change', $name, count($rows)));
            foreach (array_slice($rows, 0, 12) as $r) {
                $this->line('      ' . json_encode($r, JSON_UNESCAPED_SLASHES));
            }
            if (count($rows) > 12) {
                $this->line('      ... and ' . (count($rows) - 12) . ' more (all are in the before-image on --apply)');
            }
        }
        foreach ($report as $name => $rows) {
            $this->line(sprintf('  %-40s %d row(s) REPORTED, never changed', $name, count($rows)));
            foreach (array_slice($rows, 0, 8) as $r) {
                $this->line('      ' . json_encode($r, JSON_UNESCAPED_SLASHES));
            }
        }

        if (!$apply || $total === 0) {
            return 0;
        }

        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->error("Cannot create {$dir}; nothing was changed.");

            return 1;
        }
        $stamp = date('Ymd-His');
        $imagePath = "{$dir}/before-image-t{$tenant}-{$stamp}.json";
        file_put_contents($imagePath, json_encode(['format' => self::FORMAT, 'connection' => $connection, 'tenant' => $tenant, 'taken_at' => date('c'), 'plan' => $plan, 'reported' => $report], JSON_PRETTY_PRINT));

        $added = [];
        $db->transaction(function () use ($db, $plan, &$added) {
            $now = now();
            foreach ($plan['R1_progress_on_deleted_lessons'] as $r) {
                $db->table('lms_content_progress')->where('id', $r['id'])->whereNull('deleted_at')->update(['deleted_at' => $now]);
            }
            foreach ($plan['R4_assignment_vs_enrolment'] as $r) {
                $db->table('lms_assignments')->where('id', $r['id'])->update(['status' => $r['status_after'], 'progress' => $r['progress_after']]);
            }
            foreach ($plan['R5_duplicate_enrolments'] as $r) {
                $db->table('lms_course_enroll')->where('id', $r['id'])->whereNull('deleted_at')->update(['deleted_at' => $now]);
            }
            foreach ($plan['R7_history_backfill'] as $r) {
                $added[] = $db->table(CourseLifecycle::HISTORY_TABLE)->insertGetId([
                    'sub_institute_id' => $r['tenant'], 'user_id' => $r['user_id'], 'course_id' => $r['course_id'], 'course_version' => null,
                    'completed_at' => $r['completed_at'], 'source' => $r['source'], 'certificate_id' => $r['certificate_id'], 'created_at' => $now,
                ]);
            }
        });

        // the history ids added are part of what a rollback must remove: rewrite the image with them
        $image = json_decode((string) file_get_contents($imagePath), true);
        $image['history_rows_added'] = $added;
        file_put_contents($imagePath, json_encode($image, JSON_PRETTY_PRINT));
        file_put_contents("{$dir}/summary-t{$tenant}-{$stamp}.json", json_encode(['format' => self::FORMAT, 'connection' => $connection, 'tenant' => $tenant, 'applied_at' => date('c'), 'changed' => array_map('count', $plan), 'reported' => array_map('count', $report), 'before_image' => basename($imagePath)], JSON_PRETTY_PRINT));
        $this->info("Changed {$total} row(s). Before-image: {$imagePath}");

        return 0;
    }

    /** R1 */
    private function r1($db, int $tenant): array
    {
        return array_map(fn ($r) => ['id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'course_id' => (int) $r->course_id, 'content_id' => (int) $r->content_id, 'action' => 'soft-delete'],
            $db->select('SELECT p.id, p.user_id, p.course_id, p.content_id FROM lms_content_progress p JOIN sub_std_map s ON s.id = p.course_id
                LEFT JOIN content_master m ON m.id = p.content_id
                WHERE s.sub_institute_id = ? AND p.deleted_at IS NULL AND (m.id IS NULL OR m.deleted_at IS NOT NULL OR m.subject_id <> p.course_id)', [$tenant]));
    }

    /** R4 */
    private function r4($db, int $tenant): array
    {
        $out = [];
        $rows = $db->select("SELECT a.id, a.user_id, a.course_id, a.status AS a_status, a.progress AS a_progress, e.status AS e_status
            FROM lms_assignments a JOIN lms_course_enroll e ON e.user_id = a.user_id AND e.course_id = a.course_id AND e.deleted_at IS NULL
            WHERE a.sub_institute_id = ? AND a.deleted_at IS NULL AND a.approval_status = 'approved'", [$tenant]);
        $figures = app(CourseCompletion::class);

        foreach ($rows as $r) {
            if ($r->e_status === 'completed') {
                $status = 'Completed';
                $progress = 100;
            } elseif ($r->e_status === 'in-progress') {
                $f = $figures->lessonFigures((int) $r->user_id, (int) $r->course_id);
                $status = 'In Progress';
                $progress = $f['total'] > 0 ? (int) min(99, round($f['done'] / $f['total'] * 100)) : 0;
            } elseif ($r->e_status === 'enrolled') {
                $status = $r->a_status === 'Overdue' ? 'Overdue' : 'Not Started';
                $progress = 0;
            } else {
                continue; // pending: not a learning state
            }
            $wrong = ($r->a_status === 'Completed') !== ($status === 'Completed')
                || ($status === 'In Progress' && $r->a_status === 'Not Started')
                || ($status === 'Not Started' && $r->a_status === 'In Progress');
            if ($wrong) {
                $out[] = ['id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'course_id' => (int) $r->course_id, 'enrolment_status' => $r->e_status,
                    'status_before' => $r->a_status, 'progress_before' => (int) $r->a_progress, 'status_after' => $status, 'progress_after' => $progress];
            }
        }

        return $out;
    }

    /** R5 */
    private function r5($db, int $tenant): array
    {
        $groups = [];
        foreach ($db->select('SELECT id, user_id, course_id, status FROM lms_course_enroll WHERE sub_institute_id = ? AND deleted_at IS NULL ORDER BY id', [$tenant]) as $r) {
            $groups[$r->user_id . ':' . $r->course_id][] = $r;
        }
        $out = [];
        foreach ($groups as $rows) {
            if (count($rows) < 2) {
                continue;
            }
            usort($rows, fn ($a, $b) => (self::RANK[$b->status] ?? 0) <=> (self::RANK[$a->status] ?? 0) ?: $a->id <=> $b->id);
            $keep = array_shift($rows);
            foreach ($rows as $drop) {
                $out[] = ['id' => (int) $drop->id, 'user_id' => (int) $drop->user_id, 'course_id' => (int) $drop->course_id, 'status' => $drop->status, 'kept_id' => (int) $keep->id, 'action' => 'soft-delete'];
            }
        }

        return $out;
    }

    /** R7 */
    private function r7($db, int $tenant): array
    {
        if (!$this->tableThere(CourseLifecycle::HISTORY_TABLE)) {
            return [];
        }
        $hasCompletedAt = ColumnExists::all('lms_course_enroll') && in_array('completed_at', ColumnExists::all('lms_course_enroll'), true);
        $out = [];
        $completedAt = $hasCompletedAt ? 'e.completed_at' : 'NULL';
        foreach ($db->select("SELECT e.id, e.user_id, e.course_id, e.end_date, e.updated_at, {$completedAt} AS completed_at,
                (SELECT c.id FROM lms_certificates c WHERE c.user_id = e.user_id AND c.course_id = e.course_id AND c.deleted_at IS NULL ORDER BY c.id LIMIT 1) AS certificate_id
            FROM lms_course_enroll e
            WHERE e.sub_institute_id = ? AND e.deleted_at IS NULL AND e.status = 'completed'
              AND NOT EXISTS (SELECT 1 FROM " . CourseLifecycle::HISTORY_TABLE . ' h WHERE h.sub_institute_id = e.sub_institute_id AND h.user_id = e.user_id AND h.course_id = e.course_id)', [$tenant]) as $r) {
            $when = $r->completed_at ?: ($r->end_date ?: $r->updated_at);
            $out[] = ['tenant' => $tenant, 'user_id' => (int) $r->user_id, 'course_id' => (int) $r->course_id, 'completed_at' => $when ? date('Y-m-d H:i:s', strtotime((string) $when)) : date('Y-m-d H:i:s'),
                'source' => $r->certificate_id ? CourseLifecycle::SOURCE_ASSESSMENT : CourseLifecycle::SOURCE_OVERRIDE, 'certificate_id' => $r->certificate_id ? (int) $r->certificate_id : null];
        }

        return $out;
    }

    /** R2 (report) */
    private function r2($db, int $tenant): array
    {
        return array_map(fn ($r) => ['course_id' => (int) $r->id, 'name' => $r->display_name, 'enrolments' => (int) $r->enrol],
            $db->select("SELECT s.id, s.display_name, (SELECT COUNT(*) FROM lms_course_enroll e WHERE e.course_id = s.id AND e.deleted_at IS NULL) AS enrol
                FROM sub_std_map s WHERE s.sub_institute_id = ? AND s.deleted_at IS NULL AND s.status = 1 AND COALESCE(s.subject_category, '') <> 'Product Learning'
                AND NOT EXISTS (SELECT 1 FROM content_master m WHERE m.subject_id = s.id AND m.deleted_at IS NULL)", [$tenant]));
    }

    /** R3 (report) */
    private function r3($db, int $tenant): array
    {
        return array_map(fn ($r) => ['enrolment_id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'course_id' => (int) $r->course_id],
            $db->select("SELECT e.id, e.user_id, e.course_id FROM lms_course_enroll e
                WHERE e.sub_institute_id = ? AND e.deleted_at IS NULL AND e.status = 'completed'
                AND EXISTS (SELECT 1 FROM content_master m WHERE m.subject_id = e.course_id AND m.deleted_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM lms_content_progress p WHERE p.user_id = e.user_id AND p.course_id = e.course_id AND p.deleted_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM lms_certificates c WHERE c.user_id = e.user_id AND c.course_id = e.course_id AND c.deleted_at IS NULL)", [$tenant]));
    }

    /** R6 (report) */
    private function r6($db, int $tenant): array
    {
        if (!$this->tableThere('course_competency_map')) {
            return [];
        }

        return array_map(fn ($r) => ['map_id' => (int) $r->id, 'course_id' => (int) $r->course_id],
            $db->select('SELECT m.id, m.course_id FROM course_competency_map m JOIN sub_std_map s ON s.id = m.course_id WHERE s.sub_institute_id = ? AND s.deleted_at IS NOT NULL', [$tenant]));
    }

    private function tableThere(string $table): bool
    {
        return \App\Services\Platform\SchedulerGuards::tableExists($table) === true;
    }

    private function rollback($db, string $path, bool $apply): int
    {
        if (!is_file($path)) {
            $this->error("No such before-image: {$path}");

            return 1;
        }
        $image = json_decode((string) file_get_contents($path), true);
        if (!is_array($image) || ($image['format'] ?? null) !== self::FORMAT) {
            $this->error('This is not a before-image of this command.');

            return 1;
        }
        $plan = $image['plan'] ?? [];
        $n = array_sum(array_map('count', $plan));
        $this->info(($apply ? 'ROLLBACK' : 'DRY RUN of rollback') . ": {$n} row(s) and " . count($image['history_rows_added'] ?? []) . ' history row(s).');
        if (!$apply) {
            return 0;
        }
        $db->transaction(function () use ($db, $plan, $image) {
            foreach ($plan['R1_progress_on_deleted_lessons'] ?? [] as $r) {
                $db->table('lms_content_progress')->where('id', $r['id'])->update(['deleted_at' => null]);
            }
            foreach ($plan['R4_assignment_vs_enrolment'] ?? [] as $r) {
                $db->table('lms_assignments')->where('id', $r['id'])->update(['status' => $r['status_before'], 'progress' => $r['progress_before']]);
            }
            foreach ($plan['R5_duplicate_enrolments'] ?? [] as $r) {
                $db->table('lms_course_enroll')->where('id', $r['id'])->update(['deleted_at' => null]);
            }
            foreach ($image['history_rows_added'] ?? [] as $id) {
                $db->table(CourseLifecycle::HISTORY_TABLE)->where('id', $id)->delete();
            }
        });
        $this->info('Restored.');

        return 0;
    }
}
