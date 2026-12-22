<?php

namespace App\Console\Commands;

use App\Services\Competency\RatingWriter;
use App\Support\Competency\UsableRatings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Marks named ratings as TEST DATA so they stop counting and stay on file (X1; the owner's words of 7 Dec 2026: "build the mechanism to identify test ratings ... never guess employee
 * information"). A DRY RUN unless --apply. The lead runs it; nothing in the build ran it, and which ratings are test data is the OWNER'S decision, one group at a time.
 *
 *   php artisan capability:mark-test-ratings --tenant=6 --only=assessor:325           DRY RUN (the default): lists every rating the group names (id, person, competency / item, rating,
 *                                                                                    assessor, source, date) and, per person, how many of their ratings would stop counting and how
 *                                                                                    many competencies would be left unmeasured. Only SELECT is sent.
 *   php artisan capability:mark-test-ratings --tenant=6 --only=self-assessor          the other group: manual ratings a person gave THEMSELVES (source manual, assessor = the person)
 *   php artisan capability:mark-test-ratings --tenant=6 --only=assessor:325 --apply   saves a before-image (a CSV of every column of those rows), marks them in one transaction through
 *                                                                                    RatingWriter (the only writer of the table), then saves a summary that lists every id
 *   php artisan capability:mark-test-ratings --rollback=<summary.json>                DRY RUN of the undo; add --apply to take the mark off exactly those ids
 *   --connection=<name>                                                               without it only the dev host (or the sqlite test database) is used; any other host must be named
 *   --image-dir=<directory>                                                           where the before-image and the summary go (default Docs/capability-intelligence/_evidence/mark-test-ratings)
 *
 * NOTHING IS GUESSED: --tenant and --only are required, a group is the owner's to approve (the two groups are run separately), and `--only=assessor:<id>` takes a number. Only the four
 * marker columns are written; a rating's value, source, assessor, dates and note are never touched, no history line is added and no event is emitted (no value changed, so nothing is
 * assigned and nobody is told). A rating that is already marked is not touched again, so a second --apply marks 0. The rollback restores the flag to 0 for exactly the ids in the summary,
 * in the summary's organisation, and only where the mark is still there: a rating a real person gave since (RatingWriter takes the mark off in the same write) is left alone.
 *
 * It needs the draft migration 2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating. Without it the dry run still lists the rows and says so; --apply and the undo refuse.
 *
 * This is the one place besides RatingWriter and UsableRatings that must SEE marked ratings (the list says "already marked"), so it reads the table without the usual scope.
 */
class MarkTestRatingsCommand extends Command
{
    private const MIGRATION = '2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating';

    private const FORMAT = 'g2g-mark-test-ratings/1';

    protected $signature = 'capability:mark-test-ratings
        {--tenant= : The organisation (required)}
        {--only= : Which ratings (required): assessor:<account id> = everything that account rated; self-assessor = manual ratings a person gave themselves. Comma separated for both}
        {--apply : Mark them (default: show what would be marked)}
        {--rollback= : Path of a summary written by an earlier --apply: shows (and with --apply, restores) exactly those ratings}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/mark-test-ratings)}';

    protected $description = 'Dry run by default: the ratings a named group would mark as test data (they stop counting and stay on file). --apply marks them (before-image first); --rollback takes the mark off.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            // Every query below, UsableRatings' column check and RatingWriter's writes go through the default connection, so this is what makes "the named connection" the one that is read AND written.
            DB::setDefaultConnection($explicit);
        }

        try {
            $label = $explicit ?? $previous;
            $rollback = $this->option('rollback');

            return is_string($rollback) && $rollback !== ''
                ? $this->rollback($label, $rollback, (bool) $this->option('apply'))
                : $this->mark($label, (bool) $this->option('apply'));
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    // ------------------------------------------------------------------ the dry run and the apply

    private function mark(string $connection, bool $apply): int
    {
        $tenant = $this->tenant();
        if (is_string($tenant)) {
            $this->error($tenant);

            return self::INVALID;
        }
        $groups = $this->groups();
        if (is_string($groups)) {
            $this->error($groups);

            return self::INVALID;
        }

        $present = UsableRatings::present();
        $this->line('capability:mark-test-ratings - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - organisation ' . $tenant);
        if (!$present) {
            $this->line('The flag columns are not on this connection yet (the migration ' . self::MIGRATION . ' has not run). The list below is what a run would mark once they are there.');
        }

        $toMark = [];   // id => true, across the groups (a rating in both groups is listed once)
        $alreadyMarked = 0;
        foreach ($groups as $group) {
            $found = $this->groupRows($tenant, $group, $present);
            $this->line('');
            $this->line(sprintf('Group "%s": ratings to mark %d, already marked %d', $group['name'], count($found['todo']), $found['marked']));
            $alreadyMarked += $found['marked'];
            foreach ($found['todo'] as $id) {
                $toMark[$id] = true;
            }
        }

        $ids = array_map('intval', array_keys($toMark));
        sort($ids);
        $this->listRows($ids);
        $this->effect($tenant, $ids);

        $this->line('');
        if ($ids === []) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Result: %d ratings would be marked as test data. Nothing is deleted and no value, source, assessor or date is changed.', count($ids)));

        if (!$apply) {
            $this->line('Nothing was written. Add --apply to mark them; a before-image of every column is saved first.');

            return self::SUCCESS;
        }
        if (!$present) {
            $this->error('The flag columns are not on this connection yet: run the migration ' . self::MIGRATION . ' first. Nothing was written.');

            return self::INVALID;
        }

        return $this->write($connection, $tenant, $groups, $ids);
    }

    /**
     * @param  list<array{name: string, kind: string, id: int|null}>  $groups
     * @param  list<int>  $ids
     */
    private function write(string $connection, int $tenant, array $groups, array $ids): int
    {
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/mark-test-ratings-{$stamp}-before.csv";

        $rows = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->orderBy('id')->get() as $row) {
                $rows[] = (array) $row;
            }
        }
        if (!$this->saveCsv($beforePath, $rows)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $names = implode(',', array_map(fn (array $g) => $g['name'], $groups));
        try {
            app(RatingWriter::class)->markAsTestData($tenant, $ids, null, 'capability:mark-test-ratings --only=' . $names);
        } catch (\Throwable $e) {
            $this->error('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was written)');

            return self::FAILURE;
        }

        // What is marked now among the ids that were listed (a row re-rated by a real person between the list and the write is not).
        $done = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->where(UsableRatings::FLAG, '!=', 0)->pluck('id') as $id) {
                $done[] = (int) $id;
            }
        }
        sort($done);

        $summaryPath = $this->folder() . "/mark-test-ratings-{$stamp}-summary.json";
        $undo = "php artisan capability:mark-test-ratings --rollback={$summaryPath} --apply" . ($connection !== (string) config('database.default') ? " --connection={$connection}" : '');
        $this->saveJson($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $connection, 'tenant' => $tenant,
            'only' => $names, 'before_image' => $beforePath, 'rating_ids' => $done, 'undo' => $undo,
        ]);
        $this->line("Summary saved to {$summaryPath}");
        $this->line(sprintf('Ratings marked as test data: %d (organisation %d). Running it again marks 0. To undo: %s', count($done), $tenant, $undo));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ rollback

    private function rollback(string $connection, string $path, bool $apply): int
    {
        $summary = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($summary) || ($summary['format'] ?? null) !== self::FORMAT || ($summary['kind'] ?? null) !== 'summary' || !is_array($summary['rating_ids'] ?? null) || !is_numeric($summary['tenant'] ?? null)) {
            $this->error("{$path} is not a summary written by this command. Nothing was done.");

            return self::INVALID;
        }
        if (($summary['connection'] ?? $connection) !== $connection) {
            $this->error("This summary was written on connection '{$summary['connection']}'. Name it with --connection={$summary['connection']}. Nothing was done.");

            return self::INVALID;
        }
        $given = $this->option('tenant');
        if (is_string($given) && $given !== '' && (int) $given !== (int) $summary['tenant']) {
            $this->error("This summary is about organisation {$summary['tenant']}, not {$given}. Nothing was done.");

            return self::INVALID;
        }
        if (!UsableRatings::present()) {
            $this->error('The flag columns are not on this connection. Nothing was done.');

            return self::INVALID;
        }

        $tenant = (int) $summary['tenant'];
        $ids = array_values(array_unique(array_map('intval', $summary['rating_ids'])));
        $markedNow = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $markedNow += DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->where(UsableRatings::FLAG, '!=', 0)->count();
        }

        $this->line('capability:mark-test-ratings - ROLLBACK ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - organisation ' . $tenant . ' - the run of ' . ($summary['written_at'] ?? '?'));
        $this->line(sprintf('Ratings marked now and would be restored: %d of %d', $markedNow, count($ids)));
        if ($markedNow < count($ids)) {
            $this->line('The others are not marked any more (a real person rated them since, or the mark was taken off by hand): they are left exactly as they are.');
        }

        if (!$apply) {
            $this->line('Nothing was written. Add --apply to take the mark off.');

            return self::SUCCESS;
        }

        try {
            $restored = app(RatingWriter::class)->unmarkTestData($tenant, $ids);
        } catch (\Throwable $e) {
            $this->error('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line("Ratings restored: {$restored}");

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ what a group names

    /** @return int|string the organisation, or the refusal */
    private function tenant(): int|string
    {
        $given = $this->option('tenant');
        if (!is_string($given) || trim($given) === '') {
            return 'Name the organisation with --tenant=<id>.';
        }
        if (!ctype_digit(trim($given)) || (int) $given <= 0) {
            return '--tenant must be a whole number above 0 (an organisation id).';
        }

        return (int) $given;
    }

    /** @return list<array{name: string, kind: string, id: int|null}>|string the groups, or the refusal */
    private function groups(): array|string
    {
        $given = $this->option('only');
        if (!is_string($given) || trim($given) === '') {
            return 'Name the group with --only=assessor:<account id> or --only=self-assessor (nothing is chosen for you).';
        }

        $groups = [];
        foreach (explode(',', $given) as $part) {
            $part = trim($part);
            if ($part === 'self-assessor') {
                $groups['self-assessor'] = ['name' => 'self-assessor', 'kind' => 'self', 'id' => null];
            } elseif (preg_match('/^assessor:([0-9]+)$/', $part, $m) === 1 && (int) $m[1] > 0) {
                $groups[$part] = ['name' => 'assessor:' . (int) $m[1], 'kind' => 'assessor', 'id' => (int) $m[1]];
            } else {
                return "'{$part}' is not a group. Use assessor:<account id> or self-assessor.";
            }
        }

        return array_values($groups);
    }

    /**
     * The ratings of this organisation a group names.
     *
     * @param  array{name: string, kind: string, id: int|null}  $group
     * @return array{todo: list<int>, marked: int} the ids not marked yet, and how many are marked already
     */
    private function groupRows(int $tenant, array $group, bool $present): array
    {
        $query = DB::table('competency_kasba_rating as r')->where('r.sub_institute_id', $tenant);
        if ($group['kind'] === 'assessor') {
            $query->where('r.assessor_id', $group['id']);
        } else {
            $query->where('r.source', 'manual')->whereColumn('r.assessor_id', 'r.user_id');
        }

        $todo = [];
        $marked = 0;
        foreach ($query->orderBy('r.id')->get($present ? ['r.id', 'r.' . UsableRatings::FLAG] : ['r.id']) as $row) {
            if ($present && UsableRatings::isMarked($row)) {
                $marked++;
            } else {
                $todo[] = (int) $row->id;
            }
        }

        return ['todo' => $todo, 'marked' => $marked];
    }

    /** @param list<int> $ids */
    private function listRows(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->line('');
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table('competency_kasba_rating as r')
                ->leftJoin('competency_kasba_item as k', 'k.id', '=', 'r.kasba_item_id')
                ->leftJoin('competency as c', 'c.id', '=', 'k.competency_id')
                ->leftJoin('tbluser as u', function ($join) {
                    $join->on('u.id', '=', 'r.user_id')->on('u.sub_institute_id', '=', 'r.sub_institute_id');
                })
                ->whereIn('r.id', $chunk)
                ->orderBy('r.id')
                ->get(['r.id', 'r.user_id', 'r.rating', 'r.assessor_id', 'r.source', 'r.rated_at', 'r.kasba_type', 'r.item_id', 'k.item_label', 'c.name as competency_name', 'u.first_name', 'u.last_name']);

            foreach ($rows as $row) {
                $person = trim(((string) $row->first_name) . ' ' . ((string) $row->last_name));
                $what = $row->item_label !== null || $row->competency_name !== null
                    ? trim(((string) $row->competency_name) . ' / ' . ((string) $row->item_label), ' /')
                    : trim(((string) $row->kasba_type) . ' ' . ((string) $row->item_id));
                $this->line(sprintf(
                    '  #%d | user %d %s | %s | rating %s | assessor %s | %s | %s',
                    $row->id, $row->user_id, $person !== '' ? $person : '(not in this organisation)', $what !== '' ? $what : '(library item)',
                    $row->rating, $row->assessor_id ?? '-', $row->source ?? '-', $row->rated_at
                ));
            }
        }
    }

    /** @param list<int> $ids what would be marked */
    private function effect(int $tenant, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $selected = array_flip($ids);
        $users = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->pluck('user_id') as $user) {
                $users[(int) $user] = true;
            }
        }
        $users = array_keys($users);
        sort($users);

        $this->line('');
        $this->line('Effect on each person (ratings that count today, and the competencies they are the only reading of):');

        foreach (array_chunk($users, 200) as $chunk) {
            // the ratings that COUNT today: the readers' own rule
            $counting = UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')
                ->leftJoin('competency_kasba_item as k', 'k.id', '=', 'r.kasba_item_id')
                ->where('r.sub_institute_id', $tenant)
                ->whereIn('r.user_id', $chunk)
                ->get(['r.id', 'r.user_id', 'k.competency_id']);
            $names = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'first_name', 'last_name'])->keyBy('id');

            foreach ($chunk as $user) {
                $mine = $counting->where('user_id', $user);
                $before = [];
                $after = [];
                $stop = 0;
                foreach ($mine as $r) {
                    $competency = $r->competency_id === null ? null : (int) $r->competency_id;
                    if ($competency !== null) {
                        $before[$competency] = true;
                    }
                    if (isset($selected[(int) $r->id])) {
                        $stop++;
                    } elseif ($competency !== null) {
                        $after[$competency] = true;
                    }
                }
                $name = $names->get($user);
                $this->line(sprintf(
                    '  user %d (%s): ratings that stop counting %d of %d; competencies left unmeasured %d; still measured %d',
                    $user, $name ? trim(((string) $name->first_name) . ' ' . ((string) $name->last_name)) : 'not in this organisation', $stop, $mine->count(), count($before) - count($after), count($after)
                ));
            }
        }
    }

    // ------------------------------------------------------------------ files

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/mark-test-ratings'), '/\\');
    }

    /** @param list<array<string, mixed>> $rows */
    private function saveCsv(string $path, array $rows): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        if ($rows === []) {
            return false;
        }

        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            return false;
        }
        fputcsv($handle, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($handle, array_values($row));
        }

        return fclose($handle) && count(file($path, FILE_SKIP_EMPTY_LINES)) >= count($rows) + 1;
    }

    /** @param array<string, mixed> $data */
    private function saveJson(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
    }
}
