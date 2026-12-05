<?php

namespace App\Console\Commands;

use App\Services\Group\GroupDelegates;
use App\Services\Organization\TenantProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A LABELLED DEMO GROUP: one parent institute, three branches, an administrator in each, a few employees per branch.
 *
 *   php artisan group:demo-seed                      dry run: reports what exists and what it would create. Writes nothing.
 *   php artisan group:demo-seed --apply              create what is missing
 *   php artisan group:demo-seed --apply --activity   also seed today's attendance, tasks and course enrolments (idempotent; off by default)
 *   php artisan group:demo-seed --apply --reset-passwords   also give the demo administrators new passwords
 *   ... --reset-passwords --password=VALUE                  give them exactly VALUE instead of random ones (see the warning on --password)
 *   php artisan group:demo-seed --remove --apply     retire the demo (soft-delete; reversible); --remove alone is a dry run
 *   --database=live --confirm-live                   act on production (db3). Without --confirm-live a write to `live`/`db3` is refused.
 *   --evidence=path.json                             write the ids it created (NEVER a password) for the change log
 *
 * Built on the same TenantProvisioner the platform screen uses, so a demo institute is exactly what a real one is (nine roles, menu rights, an administrator,
 * an academic term), and branches are linked with GroupAccess::attach, so the depth rule is the real one. Every demo account lives at @g2g-demo.example, every
 * demo institute has a DEMO short code and the word "Demo" in its name, and outbound email stays OFF for all of them (the column's default), so nothing here can
 * send a message.
 *
 * PASSWORDS are generated here, printed ONCE to the terminal, and written nowhere: not to a file, not to the evidence JSON, not to the log. Hand them over and
 * move on; --reset-passwords rotates them.
 *
 * --remove RETIRES rather than deletes: the demo institutes and their users get `deleted_at`, the grant and every delegate token end, the branches are
 * unlinked. A hard delete would have to walk the 96 + 260 foreign keys of school_setup and tbluser and would fail the moment somebody had used the demo.
 */
class GroupDemoSeedCommand extends Command
{
    protected $signature = 'group:demo-seed
                            {--apply : Write (the default is a dry run)}
                            {--remove : Retire the demo group instead of creating it}
                            {--employees=6 : Demo employees per branch}
                            {--activity : Also seed attendance for today, a few tasks and course enrolments per branch, so the overview has numbers to show}
                            {--reset-passwords : Give the demo administrators new passwords}
                            {--password= : With --reset-passwords, or when creating: use exactly this password for every demo administrator instead of a random one. A WEAK value on a production database is a risk you are accepting: it is guessable, and any valid token can name another tenant on the legacy routes that trust a client-sent sub_institute_id. Retire the demo (--remove --apply) or rotate (--reset-passwords) when the demo is over}
                            {--confirm-live : Required to write to the live / db3 connection}
                            {--evidence= : Write the created ids (never passwords) to this JSON file}
                            {--database= : Connection to act on (default: the app default)}';

    protected $description = 'Create (or retire) a labelled demo group of institutes for demos and tests';

    private const DOMAIN = 'g2g-demo.example';

    /** code, name, key used in emails, role in the group */
    private const INSTITUTES = [
        ['DEMOHQ', 'G2G Demo Institute (Group)', 'group', 'parent'],
        ['DEMOB1', 'G2G Demo Branch 1 (Main)', 'branch1', 'branch'],
        ['DEMOB2', 'G2G Demo Branch 2 (Mumbai)', 'branch2', 'branch'],
        ['DEMOB3', 'G2G Demo Branch 3 (Pune)', 'branch3', 'branch'],
    ];

    public function handle(TenantProvisioner $provisioner): int
    {
        if ($connection = $this->option('database')) {
            DB::setDefaultConnection($connection);
        }

        $name = DB::getDefaultConnection();
        $writes = (bool) $this->option('apply');   // --remove on its own is a dry run too

        $this->line(sprintf('database: %s (%s) | mode: %s', $name, config("database.connections.{$name}.host"), $this->option('remove') ? 'REMOVE' : ($this->option('apply') ? 'APPLY' : 'dry run')));

        if ($writes && in_array($name, ['live', 'db3'], true) && ! $this->option('confirm-live')) {
            $this->error('That is the PRODUCTION database. Re-run with --confirm-live once you have the go.');

            return self::FAILURE;
        }

        if (! $this->schemaIsReady()) {
            return self::FAILURE;
        }

        return $this->option('remove') ? $this->remove() : $this->seed($provisioner);
    }

    private function schemaIsReady(): bool
    {
        $missing = [];

        foreach (['group_admins', 'group_delegates', 'group_switch_audit'] as $table) {
            if (empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]))) {
                $missing[] = $table;
            }
        }
        foreach ([['school_setup', 'parent_sub_institute_id'], ['tbluser', 'group_home_user_id']] as [$table, $column]) {
            if (empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]))) {
                $missing[] = "{$table}.{$column}";
            }
        }

        if ($missing !== []) {
            $this->error('Run the group migrations first (one file at a time, --path). Missing: ' . implode(', ', $missing));

            return false;
        }

        return true;
    }

    private function seed(TenantProvisioner $provisioner): int
    {
        $apply = (bool) $this->option('apply');
        $created = [];
        $credentials = [];
        $parentId = null;

        foreach (self::INSTITUTES as [$code, $title, $key, $role]) {
            $existing = DB::table('school_setup')->where('ShortCode', $code)->whereNull('deleted_at')->first();
            $email = "demo.{$key}.admin@" . self::DOMAIN;

            if ($existing) {
                $parentId = $role === 'parent' ? (int) $existing->id : $parentId;
                $this->line(sprintf('  exists   #%d %s', $existing->id, $title));
                $created[$key] = ['tenant_id' => (int) $existing->id, 'new' => false];

                if ($apply && $role === 'branch' && $this->option('activity')) {
                    $this->addActivity((int) $existing->id, $key);
                }

                if ($apply && $this->option('reset-passwords')) {
                    $credentials[] = $this->resetPassword($email, $title, (int) $existing->id);
                }

                continue;
            }

            if (DB::table('tbluser')->where('email', $email)->exists()) {
                $this->error("The demo account {$email} already exists outside a demo institute; resolve that first.");

                return self::FAILURE;
            }

            $this->line(sprintf('  %s %s  (admin %s)', $apply ? 'creating' : 'would create', $title, $email));

            if (! $apply) {
                continue;
            }

            $password = $this->password();
            $result = $provisioner->provision([
                'name' => $title,
                'short_code' => $code,
                'industry' => 'Education',
                'admin_first_name' => $role === 'parent' ? 'Group' : 'Branch',
                'admin_last_name' => $role === 'parent' ? 'Admin (Demo)' : ucfirst($key) . ' Admin (Demo)',
                'admin_email' => $email,
                'admin_password' => $password,
                'parent_sub_institute_id' => $role === 'branch' ? $parentId : null,
            ], null);

            if ($role === 'parent') {
                $parentId = (int) $result['tenant_id'];
                DB::table('group_admins')->insert([
                    'user_id' => (int) $result['admin_user_id'],
                    'parent_sub_institute_id' => $parentId,
                    'note' => 'group:demo-seed',
                    'granted_by' => null,
                    'granted_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $this->addEmployees($result, $key, max(0, (int) $this->option('employees')));

                if ($this->option('activity')) {
                    $this->addActivity((int) $result['tenant_id'], $key);
                }
            }

            $created[$key] = ['tenant_id' => (int) $result['tenant_id'], 'admin_user_id' => (int) $result['admin_user_id'], 'new' => true];
            $credentials[] = [$title, $email, $password, $role === 'parent' ? 'GROUP ADMIN (can enter every branch)' : 'branch administrator'];
        }

        if (! $apply) {
            $this->warn('Dry run: nothing was written. Add --apply to create what is missing.');

            return self::SUCCESS;
        }

        $this->printCredentials($credentials);
        $this->writeEvidence($created, $parentId);

        return self::SUCCESS;
    }

    /** @param array{tenant_id:int, profiles:array<string,int>} $result */
    private function addEmployees(array $result, string $key, int $count): void
    {
        $profileId = $result['profiles']['employee'] ?? null;

        if (! $profileId || $count === 0) {
            return;
        }

        $now = now();

        for ($n = 1; $n <= $count; $n++) {
            $email = sprintf('demo.%s.employee%02d@%s', $key, $n, self::DOMAIN);

            DB::table('tbluser')->insert([
                'user_name' => $email,
                'password' => \Illuminate\Support\Facades\Hash::make(Str::random(40)),   // nobody signs in as a demo employee
                'first_name' => 'Demo',
                'last_name' => sprintf('Employee %02d (%s)', $n, $key),
                'email' => $email,
                'user_profile_id' => (int) $profileId,
                'sub_institute_id' => (int) $result['tenant_id'],
                'employee_no' => sprintf('DEMO-%s-%03d', strtoupper($key), $n),
                'is_admin' => 0,
                'status' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * What each branch "did today", so the group overview has something to add up and the differential check compares real numbers instead of zeros.
     * Different per branch on purpose (so a sum cannot be mistaken for an average). Only the columns the metrics read are written. Idempotent: a branch that
     * already has a `DEMO:` task is left alone.
     */
    private function addActivity(int $tenantId, string $key): void
    {
        if (DB::table('task')->where('sub_institute_id', $tenantId)->where('task_title', 'like', 'DEMO:%')->exists()) {
            $this->line("  activity already seeded for {$key}");

            return;
        }

        $plans = [
            'branch1' => ['present' => 5, 'overdue' => 3, 'hold' => 1, 'done' => 2, 'enrol' => ['completed' => 2, 'in-progress' => 1, 'enrolled' => 1]],
            'branch2' => ['present' => 3, 'overdue' => 1, 'hold' => 0, 'done' => 1, 'enrol' => ['completed' => 1, 'in-progress' => 2]],
            'branch3' => ['present' => 6, 'overdue' => 2, 'hold' => 2, 'done' => 0, 'enrol' => ['completed' => 2]],
        ];
        $plan = $plans[$key] ?? null;

        if (! $plan) {
            return;
        }

        DB::transaction(fn () => $this->insertActivity($tenantId, $key, $plan));
    }

    /** @param array<string, mixed> $plan */
    private function insertActivity(int $tenantId, string $key, array $plan): void
    {
        $people = DB::table('tbluser')->where('sub_institute_id', $tenantId)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $syear = \App\Services\Group\GroupAccess::currentSyear($tenantId) ?? (string) date('Y');
        $today = date('Y-m-d');

        foreach (array_slice($people, 0, $plan['present']) as $userId) {
            DB::table('hrms_attendances')->insert(['sub_institute_id' => $tenantId, 'user_id' => $userId, 'day' => $today, 'status' => 1]);
        }

        $n = 0;
        $task = function (string $label, string $status, int $daysAgo) use ($tenantId, $syear, $people, &$n) {
            DB::table('task')->insert([
                'sub_institute_id' => $tenantId,
                'SYEAR' => $syear,
                'task_title' => "DEMO: {$label} " . (++$n),
                'task_date' => date('Y-m-d', strtotime("-{$daysAgo} days")),
                'status' => $status,
                'task_allocated_to' => $people[$n % max(1, count($people))] ?? $people[0],
            ]);
        };
        for ($i = 0; $i < $plan['overdue']; $i++) {
            $task('overdue follow-up', 'PENDING', 3 + $i);
        }
        for ($i = 0; $i < $plan['hold']; $i++) {
            $task('waiting on a vendor', 'ON HOLD', 5 + $i);
        }
        for ($i = 0; $i < $plan['done']; $i++) {
            $task('closed task', 'COMPLETED', 7 + $i);
        }

        // lms_course_enroll.course_id is a foreign key to sub_std_map: the enrolments need a catalogue course to point at.
        $courseId = (int) DB::table('sub_std_map')->insertGetId([
            'sub_institute_id' => $tenantId,
            'display_name' => 'DEMO: Orientation course',
            'short_name' => 'DEMO',
            'subject_code' => 'DEMO-101',
            'status' => 1,
        ]);

        $learner = 0;
        foreach ($plan['enrol'] as $status => $count) {
            for ($i = 0; $i < $count; $i++) {
                DB::table('lms_course_enroll')->insert([
                    'sub_institute_id' => $tenantId,
                    'course_id' => $courseId,
                    'user_id' => $people[$learner++ % max(1, count($people))],
                    'status' => $status,
                    'start_date' => $today,
                ]);
            }
        }

        $this->line(sprintf('  activity   %s: %d present today, %d overdue / %d on hold / %d done, %d enrolment(s)', $key, min($plan['present'], count($people)), $plan['overdue'], $plan['hold'], $plan['done'], array_sum($plan['enrol'])));
    }

    private function resetPassword(string $email, string $title, int $tenantId): array
    {
        $password = $this->password();

        DB::table('tbluser')->where('email', $email)->where('sub_institute_id', $tenantId)->update([
            'password' => \Illuminate\Support\Facades\Hash::make($password),
            'updated_at' => now(),
        ]);
        // a new password ends every other session of that account (and, for the group admin, every delegate entry)
        $userId = (int) DB::table('tbluser')->where('email', $email)->value('id');
        DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\auth\tbluserModel::class)->where('tokenable_id', $userId)->delete();
        GroupDelegates::revokeWithAccount($userId);

        return [$title, $email, $password, 'password reset'];
    }

    private function remove(): int
    {
        $tenants = DB::table('school_setup')->whereIn('ShortCode', array_column(self::INSTITUTES, 0))->whereNull('deleted_at')->get(['id', 'ShortCode', 'SchoolName']);

        if ($tenants->isEmpty()) {
            $this->warn('No live demo institute found. Nothing to remove.');

            return self::SUCCESS;
        }

        foreach ($tenants as $t) {
            $users = DB::table('tbluser')->where('sub_institute_id', $t->id)->whereNull('deleted_at')->count();
            $this->line(sprintf('  retire   #%d %s  (%d user(s))', $t->id, $t->SchoolName, $users));
        }

        if (! $this->option('apply')) {
            $this->warn('Dry run: nothing was changed. Add --apply with --remove to retire these.');

            return self::SUCCESS;
        }

        $ids = $tenants->pluck('id')->map(fn ($v) => (int) $v)->all();
        $now = now();

        DB::transaction(function () use ($ids, $now) {
            $userIds = DB::table('tbluser')->whereIn('sub_institute_id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();

            foreach ($userIds as $userId) {
                GroupDelegates::revokeFor($userId, null, true);
            }
            DB::table('group_admins')->whereIn('parent_sub_institute_id', $ids)->whereNull('revoked_at')->update(['revoked_at' => $now, 'updated_at' => $now]);
            DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\auth\tbluserModel::class)->whereIn('tokenable_id', $userIds)->delete();
            DB::table('tbluser')->whereIn('sub_institute_id', $ids)->update(['deleted_at' => $now, 'status' => 0, 'updated_at' => $now]);
            DB::table('school_setup')->whereIn('id', $ids)->update(['parent_sub_institute_id' => null, 'deleted_at' => $now, 'updated_at' => $now]);
        });

        $this->info(sprintf('Retired %d demo institute(s) and their users. Reversible: clear deleted_at on those rows.', count($ids)));

        return self::SUCCESS;
    }

    private function password(): string
    {
        // An explicit --password wins (demos); otherwise a random one that is shown once and stored nowhere.
        $chosen = (string) $this->option('password');

        if ($chosen !== '') {
            return $chosen;
        }

        // 18 characters, letters and digits only: easy to type and paste, no symbol a form or a shell would mangle.
        return Str::random(18);
    }

    /** @param list<array{0:string,1:string,2:string,3:string}> $rows */
    private function printCredentials(array $rows): void
    {
        if ($rows === []) {
            $this->info('No new credentials were issued.');

            return;
        }

        $this->newLine();
        $this->warn('CREDENTIALS - shown once, stored nowhere. Copy them now.');
        $this->table(['institute', 'sign in as', 'password', 'what it is'], $rows);
    }

    private function writeEvidence(array $created, ?int $parentId): void
    {
        $path = (string) $this->option('evidence');

        if ($path === '') {
            return;
        }

        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        file_put_contents($path, json_encode([
            'database' => DB::getDefaultConnection(),
            'host' => config('database.connections.' . DB::getDefaultConnection() . '.host'),
            'at' => now()->toIso8601String(),
            'parent_sub_institute_id' => $parentId,
            'institutes' => $created,
            'note' => 'ids only; passwords are never recorded',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $this->line("evidence: {$path}");
    }
}
