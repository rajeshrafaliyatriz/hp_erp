<?php

namespace App\Console\Commands;

use App\Services\Competency\CompetencyTaxonomy;
use App\Services\Competency\CompetencyTaxonomySeed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Starts the Competency Taxonomy from today's competency types (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026). A DRY RUN unless --apply. The rules are in App\Services\Competency\CompetencyTaxonomySeed.
 *
 *   php artisan capability:taxonomy-seed --tenant=6,7                       DRY RUN (the default): prints, per organisation, the groups today's types would become, every spelling that would be merged and why,
 *                                                                          the competencies that stay in the "needs a category" queue, and what a run would create. Only SELECT is sent. It also works
 *                                                                          while the taxonomy tables do not exist yet (it then says so): the proposal only needs the competency table.
 *   php artisan capability:taxonomy-seed --all                              DRY RUN of every organisation that has competencies (never combined with --apply)
 *   php artisan capability:taxonomy-seed --tenant=6 --case-only             merge only capitals and spacing ("Technical" / " technical "), NOT the spelling variant (Behavior / Behaviour -> Behavioural)
 *   php artisan capability:taxonomy-seed --tenant=6 --apply                 saves a before-image, then creates the groups, one "General" category in each, and files the competencies - ONE transaction per
 *                                                                          organisation, one audit row each - then saves a summary that lists every row it created
 *   php artisan capability:taxonomy-seed --rollback=<summary.json>          DRY RUN of the undo; add --apply to take back exactly what that run created (what a person has worked on since stays)
 *   --connection=<name>                                                     without it only the dev host (or the sqlite test database) is used; any other host must be named
 *   --image-dir=<directory>                                                 where the before-image and the summary are written (default Docs/capability-intelligence/_evidence/taxonomy-seed)
 *   --json                                                                  the dry-run numbers as JSON
 *
 * It never touches a competency: the old text, the approval state and the version stay exactly as they were. It never moves a competency that already has a category, never duplicates a group or category
 * that exists (found by name, capitals ignored), and running it again changes nothing. The lead runs --apply after the owner has read the dry run.
 */
class CapabilityTaxonomySeedCommand extends Command
{
    private const MIGRATION = '2027_01_10_090700_create_competency_taxonomy_tables';

    protected $signature = 'capability:taxonomy-seed
        {--tenant= : Organisation ids, comma separated (required with --apply)}
        {--all : Dry run of every organisation that has competencies (cannot be combined with --apply)}
        {--case-only : Merge only capitals and spacing, not the spelling variant (Behavior / Behaviour -> Behavioural)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a summary written by an earlier --apply: shows (and with --apply, takes back) exactly what that run created}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/taxonomy-seed)}
        {--json : Print the dry-run numbers as JSON}';

    protected $description = 'Dry run by default: the Competency Taxonomy groups today\'s competency types would become, the merged spellings and the "needs a category" queue. --apply writes (before-image first); --rollback takes it back.';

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
            DB::setDefaultConnection($explicit);
        }

        try {
            $label = $explicit ?? $previous;
            $rollback = $this->option('rollback');

            return is_string($rollback) && $rollback !== ''
                ? $this->rollback($label, $rollback, (bool) $this->option('apply'))
                : $this->seed($label, (bool) $this->option('apply'), (bool) $this->option('case-only'));
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    // ------------------------------------------------------------------ the dry run and the apply

    private function seed(string $connection, bool $apply, bool $caseOnly): int
    {
        $tenants = $this->tenants($apply);
        if (is_string($tenants)) {
            $this->error($tenants);

            return self::INVALID;
        }

        $plans = array_map(fn (int $tenant) => CompetencyTaxonomySeed::plan($tenant, $caseOnly), $tenants);

        if (! $apply && $this->option('json')) {
            $this->line((string) json_encode(['connection' => $connection, 'case_only' => $caseOnly, 'tenants' => $plans], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line('capability:taxonomy-seed - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ($caseOnly ? ' - merging capitals and spacing only' : ''));
        $present = CompetencyTaxonomy::available();
        if (! $present) {
            $this->line('The taxonomy tables are not on this connection yet (the migration ' . self::MIGRATION . ' has not run). The proposal below only needs the competency table; it shows what a run would create once they are there.');
        }

        $sums = ['groups_to_create' => 0, 'categories_to_create' => 0, 'to_file' => 0, 'already_filed' => 0];
        foreach ($plans as $plan) {
            $this->report($plan);
            foreach ($sums as $key => $_) {
                $sums[$key] += $plan['totals'][$key];
            }
        }
        if (count($plans) > 1) {
            $this->line('');
            $this->line(sprintf(
                'Total over %d organisations: %s, %s, %s to file (%d already filed).',
                count($plans), $this->plural($sums['groups_to_create'], 'group'), $this->plural($sums['categories_to_create'], 'category', 'categories'), $sums['to_file'], $sums['already_filed']
            ));
        }

        $work = array_values(array_filter($plans, fn ($p) => $p['totals']['groups_to_create'] + $p['totals']['categories_to_create'] + $p['totals']['to_file'] > 0));

        if (! $apply) {
            $this->line('');
            $this->line($work === []
                ? 'Nothing to do. Nothing was written.'
                : 'Nothing was written. Add --apply (with --tenant=...) to write it; a before-image is saved first. The competencies themselves are never changed.');

            return self::SUCCESS;
        }

        if (! $present) {
            $this->error('The taxonomy tables are not on this connection yet: run the migration ' . self::MIGRATION . ' first. Nothing was written.');

            return self::INVALID;
        }
        if ($work === []) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }

        return $this->write($connection, $work, $caseOnly);
    }

    /** @param list<array<string, mixed>> $work the plans that have something to create or file */
    private function write(string $connection, array $work, bool $caseOnly): int
    {
        $tenants = array_map(fn ($p) => (int) $p['tenant'], $work);
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/taxonomy-seed-{$stamp}-before.json";
        $before = [
            'format' => CompetencyTaxonomySeed::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'tenants' => $tenants, 'case_only' => $caseOnly,
            'nodes' => DB::table(CompetencyTaxonomy::TREE)->whereIn('sub_institute_id', $tenants)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'links' => DB::table(CompetencyTaxonomy::LINK)->whereIn('sub_institute_id', $tenants)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = [];
        $failed = false;
        foreach ($work as $plan) {
            try {
                $result = CompetencyTaxonomySeed::apply($plan);
            } catch (\Throwable $e) {
                $this->line('FAILED on organisation ' . $plan['tenant'] . ': ' . $e->getMessage() . ' (its transaction was taken back; nothing of it was written, and the organisations after it were not started)');
                $failed = true;
                break;
            }
            $done[(int) $plan['tenant']] = $result;
            $this->line(sprintf(
                '  organisation %d: %s and %s created, %s filed, %d still need a category',
                $plan['tenant'], $this->plural($result['groups'], 'group'), $this->plural($result['categories'], 'category', 'categories'), $this->plural($result['filed'], 'competency', 'competencies'), $result['queue']
            ));
        }

        $created = array_filter($done, fn ($r) => $r['created_nodes'] !== [] || $r['created_links'] !== []);
        if ($created !== []) {
            $summaryPath = $this->folder() . "/taxonomy-seed-{$stamp}-summary.json";
            $undo = "php artisan capability:taxonomy-seed --rollback={$summaryPath} --apply" . ($connection !== (string) config('database.default') ? " --connection={$connection}" : '');
            $this->save($summaryPath, [
                'format' => CompetencyTaxonomySeed::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $connection, 'case_only' => $caseOnly, 'before_image' => $beforePath,
                'tenants' => array_map(fn ($r) => ['created_nodes' => $r['created_nodes'], 'created_links' => $r['created_links'], 'groups' => $r['groups'], 'categories' => $r['categories'], 'filed' => $r['filed']], $created),
                'undo' => $undo,
            ]);
            $this->line("Summary saved to {$summaryPath}");
            if (! $failed) {
                $this->line('DONE: ' . implode('; ', array_map(fn ($r) => 'organisation ' . $r['tenant'] . ' ' . $this->plural($r['groups'], 'group') . ', ' . $this->plural($r['categories'], 'category', 'categories') . ', ' . $this->plural($r['filed'], 'competency', 'competencies') . ' filed', $created)) . ". Running it again changes nothing. To undo: {$undo}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<int>|string the organisations to look at, or a refusal */
    private function tenants(bool $apply): array|string
    {
        $given = $this->option('tenant');
        $named = is_string($given) && trim($given) !== '';

        if ((bool) $this->option('all')) {
            if ($apply) {
                return '--all is a dry run only. Name the organisations to change with --tenant=6,7.';
            }
            if (! $named) {
                return CompetencyTaxonomySeed::tenantsWithCompetencies();
            }
        }
        if (! $named) {
            return 'Name the organisations with --tenant=6,7, or look at all of them with --all (dry run).';
        }

        $ids = [];
        foreach (explode(',', (string) $given) as $part) {
            $part = trim($part);
            if (! ctype_digit($part) || (int) $part <= 0) {
                return '--tenant must be whole numbers above 0 (organisation ids), comma separated.';
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $plan */
    private function report(array $plan): void
    {
        $this->line('');
        $this->line('Organisation ' . $plan['tenant'] . ' - ' . $this->plural($plan['competencies'], 'competency', 'competencies') . ' (not deleted)');

        if ($plan['groups'] === [] && $plan['queue']['total'] === 0) {
            $this->line('  Nothing to propose here.');

            return;
        }

        if ($plan['groups'] !== []) {
            $this->line('  Groups the old categories would become (each starts with one category called "' . CompetencyTaxonomySeed::DEFAULT_CATEGORY . '"):');
            $width = max(array_map(fn ($g) => mb_strlen($g['name']), $plan['groups']));
            foreach ($plan['groups'] as $group) {
                $notes = [];
                if ($group['merge'] === 'capitals') {
                    $notes[] = '[merged: capitals]';
                } elseif ($group['merge'] === 'spelling') {
                    $notes[] = '[merged: different spelling]';
                }
                if ($group['merge'] !== null) {
                    $notes[] = implode(' + ', array_map(fn ($s) => '"' . $s['text'] . '" x' . $s['count'], $group['spellings']));
                }
                if (! empty($group['standard']) && $group['competencies'] === 0) {
                    $notes[] = '[standard group, offered empty so a person can file the queue into it]';
                }
                if ($group['group_exists']) {
                    $notes[] = '[group exists' . ($group['category_exists'] ? ', so does "' . CompetencyTaxonomySeed::DEFAULT_CATEGORY . '"' : '') . ']';
                }
                if ($group['already_filed'] > 0) {
                    $notes[] = '[' . $group['already_filed'] . ' already filed]';
                }
                $this->line(sprintf('    %s  %s%s', $group['name'] . str_repeat(' ', max($width - mb_strlen($group['name']), 0)), $this->plural($group['competencies'], 'competency', 'competencies'), $notes === [] ? '' : '  ' . implode('  ', $notes)));
            }
        }

        $queue = $plan['queue'];
        $this->line('  Needs a category (they stay in the queue; nothing is guessed): ' . $queue['total']);
        foreach ($queue['markers'] as $marker => $n) {
            $this->line('      "' . $marker . '" says how they were imported, not what they are: ' . $n);
        }
        if ($queue['blank'] > 0) {
            $this->line('      no category recorded: ' . $queue['blank']);
        }

        // 7 Dec 2026: the reviewed rule(s) of the legacy skill migration, as their own block (owner decision 3)
        $rule = $plan['reviewed_rule'] ?? null;
        if (is_array($rule)) {
            $this->line($rule['protected']
                ? '  Reviewed rule "' . $rule['category'] . '" -> "' . $rule['group'] . '" is NOT applied here: this organisation\'s competencies are real and are never re-filed without a before-image and the owner\'s word. '
                    . $this->plural($rule['withheld'], 'competency', 'competencies') . ' would match; they stay in the queue.'
                : '  Reviewed rule (owner decision 3 of the legacy skill migration, 7 Dec 2026): a skill in the category "' . $rule['category'] . '" is filed under the group "' . $rule['group'] . '": '
                    . $this->plural($rule['competencies'], 'competency', 'competencies') . '.');
        }

        $t = $plan['totals'];
        $this->line(sprintf(
            '  Result: a run would create %s and %s and file %s; %d already filed.',
            $this->plural($t['groups_to_create'], 'group'), $this->plural($t['categories_to_create'], 'category', 'categories'), $this->plural($t['to_file'], 'competency', 'competencies'), $t['already_filed']
        ));
    }

    // ------------------------------------------------------------------ rollback

    private function rollback(string $connection, string $path, bool $apply): int
    {
        $summary = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($summary) || ($summary['format'] ?? null) !== CompetencyTaxonomySeed::FORMAT || ($summary['kind'] ?? null) !== 'summary' || ! is_array($summary['tenants'] ?? null)) {
            $this->error("{$path} is not a summary written by this command. Nothing was done.");

            return self::INVALID;
        }
        if (($summary['connection'] ?? $connection) !== $connection) {
            $this->error("This summary was written on connection '{$summary['connection']}'. Name it with --connection={$summary['connection']}. Nothing was done.");

            return self::INVALID;
        }
        if (! CompetencyTaxonomy::available()) {
            $this->error('The taxonomy tables are not on this connection. Nothing was done.');

            return self::INVALID;
        }

        $this->line('capability:taxonomy-seed ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - the run of ' . ($summary['written_at'] ?? '?'));
        $failed = false;
        foreach ($summary['tenants'] as $tenant => $created) {
            try {
                $r = CompetencyTaxonomySeed::rollback((int) $tenant, (array) $created, $apply);
            } catch (\Throwable $e) {
                $this->line("FAILED on organisation {$tenant}: " . $e->getMessage() . ' (its transaction was taken back; nothing of it was changed)');
                $failed = true;
                break;
            }
            $this->line(sprintf(
                '  organisation %d: %s %s, %s %s%s',
                $tenant,
                $apply ? 'removed' : 'would remove',
                $this->plural($r['removed_links'], 'filing') . ' and ' . $this->plural($r['removed_nodes'], 'group or category', 'groups and categories'),
                $apply ? 'kept' : 'would keep',
                $this->plural(count($r['kept_links']), 'filing') . ' and ' . $this->plural(count($r['kept_nodes']), 'group or category', 'groups and categories'),
                $r['kept_nodes'] === [] && $r['kept_links'] === [] ? '' : ' (a person has worked on them since)'
            ));
            foreach ($r['kept_nodes'] as $kept) {
                $this->line('      kept "' . $kept['name'] . '": ' . $kept['why']);
            }
        }
        if ($failed) {
            return self::FAILURE;
        }
        $this->line($apply ? 'DONE: the start of the taxonomy was taken back as far as nobody has built on it.' : 'Nothing was written. Add --apply to take it back.');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ small helpers

    private function plural(int $n, string $one, ?string $many = null): string
    {
        return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/taxonomy-seed'), '/\\');
    }

    private function save(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($data), true);
    }
}
