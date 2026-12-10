<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * REMOVE THE EMPTY PER-ROLE COPIES OF A COMPETENCY FRAMEWORK, for ONE organisation (owner decision of 10 Dec 2026: "identify and remove the duplicate frameworks of tenant 7 from the local database
 * and DB3, after checking their dependencies; hard delete").
 *
 *   php artisan capability:frameworks-cleanup --tenant=7                              DRY RUN: what is a copy, what would be deleted, what is held back and why
 *   php artisan capability:frameworks-cleanup --tenant=7 --apply                      deletes exactly that set, in ONE transaction, and checks itself
 *   --connection=live                                                                 the database (without it only the dev host is used; any other host must be named)
 *
 * WHAT COUNTS AS A COPY (decided by the rows, never by a typed list of ids; the ids differ between hosts). A framework row F of the organisation is a copy when ALL of these hold:
 *   1. it is bound to a job role (`jobrole_id` is not NULL) and is not soft-deleted, and
 *   2. another framework of the SAME organisation with the SAME name, that is older (lower id), is NOT bound to a role and is not deleted: its original, and
 *   3. it is UNTOUCHED: the same description, version and status as that original (a copy somebody has written text into, versioned or switched on is theirs now), and
 *   4. it was created more than a day ago (a framework made today may be somebody's work in progress), and
 *   5. NOTHING refers to it: no row of any table that has a `framework_id` column (the competency membership, items, weights, assessments, cycles, plans, mapping reviews, ... found in
 *      information_schema, so a table added later is covered too), and no approval-queue row for a framework with its id.
 * A role-bound framework that fails rule 5 is HELD BACK and listed with the table that refers to it; one that fails any other rule is not a copy and is only counted. The dry run also prints
 * WHEN and BY HOW MANY PEOPLE the copies were created (the tenant-7 copies were 660 rows made in one second by one user): a spread of dates or people is the sign that a real person made them,
 * and is the cue to stop and look before --apply.
 *
 * WHY THE CHECKS ARE IN THE COMMAND. The database has no foreign key on any of these columns, so it would happily delete a framework that rows still refer to and leave them dangling. The
 * answer is a computed set, a transaction, the dependants checked again inside it, an exact row count asserted per batch, and an after-check (the originals are all still there, the
 * competencies filed under them are exactly as many as before, nothing refers to a removed id). Any mismatch rolls everything back.
 *
 * The delete is a HARD delete, on the owner's decision (the app's own "delete" only sets deleted_at). It skips the app's events; on a host with the graph tables the DELETE trigger on
 * s_competency_frameworks writes the graph outbox itself. No file and no before-image is written (the owner ordered no backup files): the rows are empty, and what was removed is described by
 * the summary this prints (the rule, the names, the counts, the id range, when and by whom they were made). That is a description, NOT a restore: the original ids, creators and timestamps
 * of removed rows are not kept anywhere, so read the dry run carefully before --apply. The activity log's "created framework" lines for removed ids are history and are left in place.
 *
 * Live is MariaDB 10.1.48: nothing here uses JSON, a CTE or a window function, and table / column existence is read from information_schema (Schema::hasTable throws there).
 */
class CapabilityFrameworksCleanupCommand extends Command
{
    private const TABLE = 's_competency_frameworks';

    /** Rows deleted per statement. */
    private const BATCH = 100;

    protected $signature = 'capability:frameworks-cleanup
        {--tenant= : The organisation id (required)}
        {--apply : Delete (default: a dry run that writes nothing)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}';

    protected $description = 'Dry run by default: hard-delete the empty, older, role-bound copies of the framework originals of ONE organisation, in one transaction, with dependency checks and an after-check.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $tenant = (string) $this->option('tenant');
        if (! ctype_digit($tenant) || (int) $tenant <= 0) {
            $this->error('--tenant must be an organisation id (a whole number above 0).');

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            return $this->cleanup((int) $tenant, (bool) $this->option('apply'), $explicit ?? $previous);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function cleanup(int $sid, bool $apply, string $connection): int
    {
        if (! $this->tableExists(self::TABLE)) {
            $this->error('There is no ' . self::TABLE . ' table on this connection, so nothing was done.');

            return self::FAILURE;
        }

        $this->line('capability:frameworks-cleanup - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' (host ' . (string) DB::connection()->getConfig('host') . ', database ' . DB::connection()->getDatabaseName() . ') - organisation ' . $sid);

        $plan = $this->plan($sid);
        $this->report($plan);

        if (! $apply) {
            $this->line('Nothing was written. Add --apply to delete the ' . count($plan['delete']) . ' copies listed above.');

            return self::SUCCESS;
        }
        if ($plan['delete'] === []) {
            $this->line('Nothing to delete.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($sid, $plan): void {
                $this->deleteInBatches($sid, $plan);
            });
        } catch (Throwable $e) {
            $this->error('ROLLED BACK, nothing was deleted: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->line('DONE. Deleted ' . count($plan['delete']) . ' copies; the ' . count($plan['keepers']) . ' originals and everything filed under them are untouched.');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ the plan

    /**
     * @return array{delete: list<int>, held: array<int,array{table:string, column:string, label:string, kind:string}>, keepers: list<int>, not_copies: int, by_name: array<string,int>, referencing: list<string>, keeper_members: int, made: array{first:?string, last:?string, seconds:int, creators:int}}
     */
    private function plan(int $sid): array
    {
        // more than a day old (the application clock is UTC: a calendar-day cut-off would let a row made in the first hours of the local day through)
        $cutoff = Carbon::now()->subDay()->toDateTimeString();

        // rules 1-4: a live, role-bound, untouched, older-than-a-day row that has an older, role-less, undeleted original of the same name, description, version and status in the same organisation
        $candidates = DB::table(self::TABLE . ' as f')
            ->where('f.sub_institute_id', $sid)
            ->whereNotNull('f.jobrole_id')
            ->whereNull('f.deleted_at')
            ->where('f.created_at', '<', $cutoff)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from(self::TABLE . ' as o')
                    ->whereColumn('o.sub_institute_id', 'f.sub_institute_id')
                    ->whereColumn('o.id', '<', 'f.id')
                    ->whereNull('o.jobrole_id')
                    ->whereNull('o.deleted_at')
                    ->whereColumn('o.name', 'f.name')
                    ->whereColumn('o.status', 'f.status')
                    ->whereRaw("COALESCE(o.version, '') = COALESCE(f.version, '')")
                    ->whereRaw("COALESCE(o.description, '') = COALESCE(f.description, '')");
            })
            ->orderBy('f.id')
            ->get(['f.id', 'f.name', 'f.created_at', 'f.created_by']);

        $ids = $candidates->pluck('id')->map(fn ($v) => (int) $v)->all();
        $names = $candidates->pluck('name', 'id')->all();
        $made = $candidates->keyBy('id');

        // rule 4: whatever refers to any of them keeps it
        $referencing = $this->referencingColumns();
        $held = [];
        foreach ($referencing as $ref) {
            foreach ($this->referencedAmong($ref, $ids) as $id) {
                $held[$id] ??= $ref;
            }
        }

        $delete = array_values(array_diff($ids, array_keys($held)));

        $byName = [];
        foreach ($delete as $id) {
            $n = (string) $names[$id];
            $byName[$n] = ($byName[$n] ?? 0) + 1;
        }

        // the originals those copies stand for, and how many competencies are filed under them (checked again afterwards)
        $deleteNames = array_values(array_unique(array_map(fn (int $id) => (string) $names[$id], $delete)));
        $keepers = $deleteNames === [] ? [] : DB::table(self::TABLE . ' as o')
            ->where('o.sub_institute_id', $sid)->whereNull('o.jobrole_id')->whereNull('o.deleted_at')
            ->whereIn('o.name', $deleteNames)
            ->orderBy('o.id')->pluck('o.id')->map(fn ($v) => (int) $v)->all();

        $total = (int) DB::table(self::TABLE)->where('sub_institute_id', $sid)->count();

        return [
            'delete'         => $delete,
            'held'           => $held,
            'keepers'        => $keepers,
            'not_copies'     => $total - count($ids),
            'by_name'        => $byName,
            'referencing'    => array_map(fn (array $r) => $r['label'], $referencing),
            'keeper_members' => $this->membersOf($keepers),
            'made'           => $this->burst(array_map(fn (int $id) => $made[$id], $delete)),
        ];
    }

    /**
     * When and by whom the copies that would be deleted were made: the first and last time, how many distinct seconds, how many distinct creators.
     *
     * @param  list<object>  $rows  objects with created_at and created_by
     * @return array{first:?string, last:?string, seconds:int, creators:int}
     */
    private function burst(array $rows): array
    {
        $times = array_values(array_filter(array_map(fn ($r) => $r->created_at === null ? null : (string) $r->created_at, $rows)));
        sort($times);

        return [
            'first'    => $times[0] ?? null,
            'last'     => $times === [] ? null : $times[count($times) - 1],
            'seconds'  => count(array_unique($times)),
            'creators' => count(array_unique(array_map(fn ($r) => (string) ($r->created_by ?? ''), $rows))),
        ];
    }

    private function report(array $plan): void
    {
        $this->line('  Checked for references: ' . implode(', ', $plan['referencing']));
        $this->line('  Originals kept (' . count($plan['keepers']) . '): ids ' . ($plan['keepers'] === [] ? 'none' : implode(', ', $plan['keepers'])) . '; competencies filed under them: ' . $plan['keeper_members']);
        $this->line('  Copies that would be deleted: ' . count($plan['delete']) . ($plan['delete'] === [] ? '' : ' (ids ' . min($plan['delete']) . ' to ' . max($plan['delete']) . ', ' . (max($plan['delete']) - min($plan['delete']) + 1 === count($plan['delete']) ? 'contiguous' : 'not contiguous') . ')'));
        foreach ($plan['by_name'] as $name => $n) {
            $this->line('    ' . $n . ' x ' . $name);
        }
        if ($plan['delete'] !== []) {
            $m = $plan['made'];
            $this->line('  Made between ' . ($m['first'] ?? '?') . ' and ' . ($m['last'] ?? '?') . ', in ' . $m['seconds'] . ' distinct ' . ($m['seconds'] === 1 ? 'second' : 'seconds') . ', by ' . $m['creators'] . ' ' . ($m['creators'] === 1 ? 'creator' : 'creators') . ' (one burst by one creator is a bulk load; a spread is a sign that people made them: stop and look)');
        }
        $this->line('  Copies HELD BACK because something refers to them: ' . count($plan['held']));
        foreach (array_slice($plan['held'], 0, 20, true) as $id => $ref) {
            $this->line('    id ' . $id . ' is referred to by ' . $ref['label']);
        }
        $this->line('  Other frameworks of this organisation that are not copies (left alone): ' . $plan['not_copies']);
    }

    // ------------------------------------------------------------------ the delete

    private function deleteInBatches(int $sid, array $plan): void
    {
        $keepersBefore = count($plan['keepers']);
        $membersBefore = $plan['keeper_members'];
        $referencing = $this->referencingColumns();
        $deleted = 0;

        foreach (array_chunk($plan['delete'], self::BATCH) as $batch) {
            // the dependants again, INSIDE the transaction, right before the delete
            foreach ($referencing as $ref) {
                $still = $this->referencedAmong($ref, $batch);
                if ($still !== []) {
                    throw new RuntimeException('framework ' . $still[0] . ' is now referred to by ' . $ref['label'] . '; nothing was deleted');
                }
            }
            $n = DB::table(self::TABLE)->where('sub_institute_id', $sid)->whereNotNull('jobrole_id')->whereIn('id', $batch)->delete();
            if ($n !== count($batch)) {
                throw new RuntimeException('expected to delete ' . count($batch) . ' rows, the database deleted ' . $n);
            }
            $deleted += $n;
        }
        if ($deleted !== count($plan['delete'])) {
            throw new RuntimeException("deleted {$deleted} of " . count($plan['delete']));
        }

        // the after-check
        $left = (int) DB::table(self::TABLE)->whereIn('id', $plan['delete'])->count();
        if ($left !== 0) {
            throw new RuntimeException("{$left} of the deleted ids still exist");
        }
        $keepersAfter = (int) DB::table(self::TABLE)->where('sub_institute_id', $sid)->whereIn('id', $plan['keepers'])->whereNull('deleted_at')->count();
        if ($keepersAfter !== $keepersBefore) {
            throw new RuntimeException("originals before {$keepersBefore}, after {$keepersAfter}");
        }
        $membersAfter = $this->membersOf($plan['keepers']);
        if ($membersAfter !== $membersBefore) {
            throw new RuntimeException("competencies filed under the originals before {$membersBefore}, after {$membersAfter}");
        }
        foreach ($referencing as $ref) {
            $dangling = $this->referencedAmong($ref, $plan['delete']);
            if ($dangling !== []) {
                throw new RuntimeException('after the delete ' . $ref['label'] . ' still refers to a removed framework (' . $dangling[0] . ')');
            }
        }
    }

    // ------------------------------------------------------------------ what refers to a framework

    /**
     * Every column named framework_id on any table of this database (but the frameworks table itself), plus the approval queue's (subject_type 'framework', subject_id).
     *
     * @return list<array{table:string, column:string, label:string, kind:string}>
     */
    private function referencingColumns(): array
    {
        $refs = [];
        if ($this->isSqlite()) {
            foreach ($this->sqliteTables() as $table) {
                if ($table !== self::TABLE && $this->sqliteHasColumn($table, 'framework_id')) {
                    $refs[] = ['table' => $table, 'column' => 'framework_id', 'label' => $table . '.framework_id', 'kind' => 'plain'];
                }
            }
        } else {
            $rows = DB::select(
                'SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = ? AND TABLE_NAME <> ? ORDER BY TABLE_NAME',
                ['framework_id', self::TABLE]
            );
            foreach ($rows as $row) {
                $refs[] = ['table' => (string) $row->t, 'column' => 'framework_id', 'label' => $row->t . '.framework_id', 'kind' => 'plain'];
            }
        }
        if ($this->tableExists('s_competency_approvals')) {
            $refs[] = ['table' => 's_competency_approvals', 'column' => 'subject_id', 'label' => 's_competency_approvals (framework)', 'kind' => 'approval'];
        }

        return $refs;
    }

    /**
     * Which of these ids does the table refer to? A plain `framework_id` is matched whatever its type (a varchar column is compared as text); the approval queue only by subject_type 'framework'.
     * Every tenant is looked at on purpose (no tenant filter): a row of another organisation that points at this organisation's framework still blocks its delete.
     *
     * @param  array{table:string, column:string, label:string, kind:string}  $ref
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function referencedAmong(array $ref, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $q = DB::table($ref['table']);
            if ($ref['kind'] === 'approval') {
                $q->where('subject_type', 'framework')->whereIn('subject_id', $chunk)->distinct();
                $col = 'subject_id';
            } else {
                $q->whereIn('framework_id', $chunk)->distinct();
                $col = 'framework_id';
            }
            foreach ($q->pluck($col) as $v) {
                $found[(int) $v] = true;
            }
        }

        return array_keys($found);
    }

    /** How many competencies are filed under these frameworks (any organisation). */
    private function membersOf(array $frameworkIds): int
    {
        if ($frameworkIds === [] || ! $this->tableExists('competency')) {
            return 0;
        }

        return (int) DB::table('competency')->whereIn('framework_id', $frameworkIds)->count();
    }

    // ------------------------------------------------------------------ small database helpers (information_schema on MariaDB: Schema::hasTable throws on 10.1)

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    private function tableExists(string $table): bool
    {
        if ($this->isSqlite()) {
            return DB::selectOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) !== null;
        }
        $row = DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);

        return (int) ($row->n ?? 0) > 0;
    }

    /** @return list<string> */
    private function sqliteTables(): array
    {
        return array_map(fn ($r) => (string) $r->name, DB::select("SELECT name FROM sqlite_master WHERE type = 'table'"));
    }

    private function sqliteHasColumn(string $table, string $column): bool
    {
        foreach (DB::select('PRAGMA table_info("' . str_replace('"', '', $table) . '")') as $c) {
            if ((string) $c->name === $column) {
                return true;
            }
        }

        return false;
    }
}
