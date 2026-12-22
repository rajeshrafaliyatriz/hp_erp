<?php

namespace App\Console\Commands;

use App\Services\Competency\LegacySkillMap;
use App\Services\Competency\LegacySkillMigrator;
use App\Services\Competency\LegacySkillReconciler;

/**
 * THE LEGACY SKILL MIGRATION, steps M2 to M7 (L1, 7 Dec 2026; audit part 5). A DRY RUN unless --apply. The rules are in App\Services\Competency\LegacySkillMigrator and LegacySkillResolver (M2, M3, M5, track L1-A)
 * and LegacySkillWrapperStep, LegacySkillRatings and LegacySkillLevelText (M4, M6, M7, track L1-B).
 *
 *   php artisan legacy-skills:migrate --step=all --tenant=6,7               DRY RUN (the default): per organisation and step, what every old row would become, as the audit's block with a "check" line that must say OK.
 *                                                                          Only SELECT is sent. It works while the two new tables do not exist yet (it then says so): the numbers need only the old tables.
 *   php artisan legacy-skills:migrate --step=M5 --all                       DRY RUN of every organisation that has old skill rows (never combined with --apply)
 *   php artisan legacy-skills:migrate --step=M2,M3,M5 --tenant=6 --apply    saves a before-image, then writes - ONE transaction per organisation and step, inserts in chunks of 500, a run_id on every map row, one audit
 *                                                                          row each - proves the old tables unchanged (R8), and saves a summary and the ids of the rows held back
 *   php artisan legacy-skills:migrate --rollback=<summary.json>             DRY RUN of the undo; add --apply to take back exactly that run (what a person or a later run built on stays)
 *   --step=M2..M7|all       M2 the shared catalogue (no organisation), M3 the provenance stamp of every alive skill, M4 the one-item competency of every skill that carries a legacy rating, M5 the old role-skill
 *                           rows as a non-enforcing reference, M6 the old matrix ratings through the rating writer (rows with no organisation are looked at once, under organisation 0), M7 the level text
 *   --connection=<name>     without it only the dev host is used; any other host must be named
 *   --image-dir=<dir>       where the before-image, the summary and the held ids are written (default Docs/capability-intelligence/_evidence/legacy-skills)
 *   --held-dir=<dir>        also write the held ids of a DRY run there (one CSV per organisation: legacy id and reason, nothing else)
 *
 * It never changes, adds or deletes a row of an old table, never enforces a requirement, and running it again changes nothing (the map's unique key). The lead runs --apply after the owner has read the dry run.
 */
class LegacySkillMigrateCommand extends LegacySkillBaseCommand
{
    protected $signature = 'legacy-skills:migrate
        {--step= : M2, M3, M4, M5, M6 or M7 (comma separated), or all (required)}
        {--tenant= : Organisation ids, comma separated (required for M3 and M5)}
        {--all : Dry run of every organisation that has old skill rows (cannot be combined with --apply)}
        {--apply : Write the changes (default: show what would be written)}
        {--rollback= : Path of a summary written by an earlier --apply: shows (and with --apply, takes back) exactly that run}
        {--held-dir= : Also write the held ids of a dry run to this directory}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image, the summary and the held ids (default Docs/capability-intelligence/_evidence/legacy-skills)}
        {--json : Print the dry-run numbers as JSON}';

    protected $description = 'Dry run by default: where the old role-skill rows, skills, ratings and level text and the shared catalogue would go in the new competency tables. --apply writes (before-image first); --rollback takes a run back.';

    public function handle(): int
    {
        return $this->onConnection(function (string $label): int {
            $rollback = $this->option('rollback');

            return is_string($rollback) && $rollback !== ''
                ? $this->rollback($label, $rollback, (bool) $this->option('apply'))
                : $this->migrate($label, (bool) $this->option('apply'));
        });
    }

    // ------------------------------------------------------------------ the dry run and the apply

    private function migrate(string $connection, bool $apply): int
    {
        $steps = $this->steps();
        if (is_string($steps)) {
            $this->error($steps);

            return self::INVALID;
        }
        $tenants = $this->tenants($steps, $apply);
        if (is_string($tenants)) {
            $this->error($tenants);

            return self::INVALID;
        }

        $present = LegacySkillMap::available();
        if ($apply && ! $present) {
            $this->error('The two new tables are not on this connection yet: run the migration ' . LegacySkillMap::MIGRATION . ' first. Nothing was written.');

            return self::INVALID;
        }

        $runId = LegacySkillMap::newRunId(! $apply);
        $plans = [];
        $contexts = [];   // what an earlier step of THIS run will have made, per organisation: steps M6 and M7 plan on it
        foreach ($steps as $step) {
            // M2 is the shared catalogue (organisation 0); M6 also looks once at the matrix rows that name no organisation (recorded under 0, never copied into one)
            $targets = $step === 'M2' ? [0] : ($step === 'M6' ? array_merge([0], $tenants) : $tenants);
            foreach ($targets as $tenant) {
                $plan = LegacySkillMigrator::plan($step, $tenant, $contexts[$tenant] ?? []);
                if ($step === 'M6' && $tenant === 0 && (int) $plan['legacy_rows'] === 0) {
                    continue;   // nothing to look at there: no block
                }
                if (isset($plan['context'])) {
                    $contexts[$tenant] = $plan['context'];
                }
                $plans[] = $plan;
            }
        }
        if ($apply) {
            foreach ($plans as $plan) {
                if (isset($plan['blocked'])) {
                    $this->error("Step {$plan['step']} organisation {$plan['tenant']} is blocked: {$plan['blocked']} Nothing was written.");

                    return self::INVALID;
                }
            }
        }

        if (! $apply && $this->option('json')) {
            $this->line((string) json_encode(['connection' => $connection, 'run_id' => $runId, 'plans' => array_map(fn ($p) => array_diff_key($p, ['work' => 1]), $plans)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line('legacy-skills:migrate - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - steps ' . implode(', ', $steps));
        if (! $present) {
            $this->line('The two new tables are not on this connection yet (the migration ' . LegacySkillMap::MIGRATION . ' has not run). The numbers below need only the old tables; they show what a run would write once the tables are there.');
        }

        if (! $apply) {
            foreach ($plans as $plan) {
                $this->block($plan, 'DRY', $runId);
            }
            $this->heldCsv($plans, $runId, is_string($this->option('held-dir')) && $this->option('held-dir') !== '' ? rtrim((string) $this->option('held-dir'), '/\\') : null);
            $this->line('');
            $this->line('Nothing was written. Add --apply (with --tenant=...) to write it; a before-image is saved first. The old tables are never changed.');

            return self::SUCCESS;
        }

        $work = [];
        foreach ($plans as $plan) {
            if (LegacySkillMigrator::hasWork($plan)) {
                $work[] = $plan;
            } else {
                $this->block($plan, 'RUN', $runId); // nothing to write here: shown, not written
            }
        }
        if ($work === []) {
            $this->line('');
            $this->line('Nothing to write. Everything is already recorded.');

            return self::SUCCESS;
        }

        return $this->write($connection, $steps, $tenants, $work, $runId);
    }

    /**
     * @param  list<string>  $steps
     * @param  list<int>  $tenants
     * @param  list<array<string, mixed>>  $work  the plans that have something to write
     */
    private function write(string $connection, array $steps, array $tenants, array $work, string $runId): int
    {
        $legacyBefore = LegacySkillReconciler::legacyChecksums();
        $beforePath = $this->folder() . "/legacy-skills-{$runId}-before.json";
        $before = ['format' => LegacySkillMigrator::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'run_id' => $runId, 'steps' => $steps, 'tenants' => $tenants,
            'legacy_tables' => $legacyBefore, 'existing_rows_this_run_will_change' => array_map(fn ($p) => ['step' => $p['step'], 'tenant' => $p['tenant']] + LegacySkillMigrator::beforeImage($p), $work)];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = [];
        $failed = false;
        foreach ($work as $plan) {
            $this->block($plan, 'RUN', $runId);
            try {
                $done[] = LegacySkillMigrator::apply($plan, $runId);
            } catch (\Throwable $e) {
                $this->line('FAILED on organisation ' . $plan['tenant'] . ' step ' . $plan['step'] . ': ' . $e->getMessage() . ' (its transaction was taken back; nothing of it was written, and the organisations and steps after it were not started)');
                $failed = true;
                break;
            }
            $this->line('  written: ' . $this->writes(end($done)));
        }

        $legacyAfter = LegacySkillReconciler::legacyChecksums();
        $unchanged = $legacyBefore === $legacyAfter;
        $checked = array_filter($legacyAfter);
        $this->line($unchanged
            ? '  legacy tables unchanged (R8): OK - ' . count($checked) . ' tables, ' . number_format(array_sum(array_column($checked, 'rows'))) . ' rows, row count and checksum identical before and after'
            : '  LEGACY TABLES CHANGED (R8): the row count or checksum of an old table differs from before this run. Stop and tell the lead.');

        if ($done !== []) {
            $this->heldCsv(array_values(array_filter($work, fn ($p) => in_array($p['step'] . '|' . $p['tenant'], array_map(fn ($d) => $d['step'] . '|' . $d['tenant'], $done), true))), $runId, $this->folder());
            $summaryPath = $this->folder() . "/legacy-skills-{$runId}-summary.json";
            $undo = "php artisan legacy-skills:migrate --rollback={$summaryPath} --apply" . ($connection !== (string) config('database.default') ? " --connection={$connection}" : '');
            $this->save($summaryPath, ['format' => LegacySkillMigrator::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $connection, 'run_id' => $runId,
                'before_image' => $beforePath, 'legacy_unchanged' => $unchanged, 'runs' => $done, 'undo' => $undo]);
            $this->line("Summary saved to {$summaryPath}");
            if (! $failed) {
                $this->line('DONE. Running it again writes nothing more. To undo: ' . $undo);
            }
        }

        return $failed || ! $unchanged ? self::FAILURE : self::SUCCESS;
    }

    // ------------------------------------------------------------------ rollback

    private function rollback(string $connection, string $path, bool $apply): int
    {
        $summary = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($summary) || ($summary['format'] ?? null) !== LegacySkillMigrator::FORMAT || ($summary['kind'] ?? null) !== 'summary' || ! is_array($summary['runs'] ?? null)) {
            $this->error("{$path} is not a summary written by this command. Nothing was done.");

            return self::INVALID;
        }
        if (($summary['connection'] ?? $connection) !== $connection) {
            $this->error("This summary was written on connection '{$summary['connection']}'. Name it with --connection={$summary['connection']}. Nothing was done.");

            return self::INVALID;
        }
        if (! LegacySkillMap::available()) {
            $this->error('The two new tables are not on this connection. Nothing was done.');

            return self::INVALID;
        }

        $this->line('legacy-skills:migrate --rollback - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - the run of ' . ($summary['written_at'] ?? '?'));
        $failed = false;
        foreach (array_reverse($summary['runs']) as $entry) {
            try {
                $r = LegacySkillMigrator::rollback((array) $entry, $apply);
            } catch (\Throwable $e) {
                $this->line('FAILED on organisation ' . ($entry['tenant'] ?? '?') . ' step ' . ($entry['step'] ?? '?') . ': ' . $e->getMessage() . ' (its transaction was taken back; nothing of it was changed)');
                $failed = true;
                break;
            }
            $this->line(sprintf(
                '  step %s organisation %d: %s %d map rows and %d references, %s %d held rows back and %d levels; kept %d map rows, %d references and %d levels that a person or a later run has built on',
                $r['step'], $r['tenant'], $apply ? 'removed' : 'would remove', $r['removed_map'], $r['removed_refs'], $apply ? 'put' : 'would put', $r['restored_map'], $r['restored_levels'],
                $r['kept_map'], $r['kept_refs'], $r['kept_levels']
            ) . (isset($r['noun']) ? sprintf('; %s %d %s (kept %d)', $apply ? 'removed' : 'would remove', $r['removed_rows'], $r['noun'], $r['kept_rows']) : ''));
        }
        if ($failed) {
            return self::FAILURE;
        }
        $this->line($apply ? 'DONE: that run was taken back as far as nobody has built on it. The old tables were never changed.' : 'Nothing was written. Add --apply to take it back.');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ arguments

    /** @return list<string>|string the steps in order, or a refusal */
    private function steps(): array|string
    {
        $given = $this->option('step');
        if (! is_string($given) || trim($given) === '') {
            return 'Name the step(s) with --step=M2,M3,M5 or --step=all.';
        }
        $named = array_map(fn ($s) => strtoupper(trim($s)), explode(',', $given));
        if (in_array('ALL', $named, true)) {
            return LegacySkillMigrator::STEPS;
        }
        foreach ($named as $step) {
            if (! in_array($step, LegacySkillMigrator::STEPS, true)) {
                return "Unknown step {$step}. This command builds " . implode(', ', LegacySkillMigrator::STEPS) . ' (M8 is a code change in CompetencyNames, not a step).';
            }
        }

        return array_values(array_intersect(LegacySkillMigrator::STEPS, $named));
    }

    /**
     * @param  list<string>  $steps
     * @return list<int>|string the organisations to look at, or a refusal
     */
    private function tenants(array $steps, bool $apply): array|string
    {
        $given = $this->option('tenant');
        $named = is_string($given) && trim($given) !== '';

        if ((bool) $this->option('all')) {
            if ($apply) {
                return '--all is a dry run only. Name the organisations to change with --tenant=6,7.';
            }
            if (! $named) {
                return LegacySkillMigrator::tenantsWithLegacyRows();
            }
        }
        if (! $named) {
            return $steps === ['M2'] ? [] : 'Name the organisations with --tenant=6,7, or look at all of them with --all (dry run).';
        }

        return $this->tenantIds($given);
    }

    // ------------------------------------------------------------------ the printout

    /** @param array<string, mixed> $plan */
    private function block(array $plan, string $mode, string $runId): void
    {
        $c = $plan['counts'];
        $this->line('');
        $this->line("{$mode} step={$plan['step']} tenant={$plan['tenant']} run={$runId}");
        if (isset($plan['na'])) {
            $this->line('  not applicable here: ' . $plan['na'] . ' (not on this connection: nothing to look at)');

            return;
        }
        if (isset($plan['blocked'])) {
            $this->line('  BLOCKED: ' . $plan['blocked']);
        }

        if ($plan['step'] === 'M4') {
            $h = fn (string $reason) => (int) ($c['held'][$reason] ?? 0);
            $this->line($this->dots('rated skills', (int) $plan['legacy_rows']));
            $this->line('  -> ' . $this->dots('wrappers to create', $c['create'], 24) . '      ' . $this->dots('reused', $c['reuse'], 24));
            $this->line('  -> ' . $this->dots('held ' . LegacySkillMap::HELD_WRAPPER_ARCHIVED, $h(LegacySkillMap::HELD_WRAPPER_ARCHIVED), 24) . '    ' . $this->dots('held ' . LegacySkillMap::HELD_WRAPPER_SHAPE, $h(LegacySkillMap::HELD_WRAPPER_SHAPE), 24));
            $terms = [$c['create'], $c['reuse'], $h(LegacySkillMap::HELD_WRAPPER_ARCHIVED), $h(LegacySkillMap::HELD_WRAPPER_SHAPE)];
            $this->line('  check: ' . number_format($plan['legacy_rows']) . ' = ' . implode(' + ', array_map('strval', $terms)) . '   ' . (array_sum($terms) === $plan['legacy_rows'] ? 'OK' : 'DIFFERENT'));
        } elseif ($plan['step'] === 'M6' || $plan['step'] === 'M7') {
            $isRatings = $plan['step'] === 'M6';
            $heldTotal = array_sum($c['held']);
            $reasons = implode(', ', array_map(fn ($reason, $n) => "{$reason} {$n}", array_keys($c['held']), array_values($c['held'])));
            $this->line($this->dots($isRatings ? 'legacy rows' : 'skill-level groups', (int) $plan['legacy_rows']));
            $this->line('  -> ' . $this->dots($isRatings ? 'ratings to write' : 'level rows to write', $isRatings ? $c['ratings'] : $c['levels'], 24)
                . ($c['before'] > 0 ? '      ' . $this->dots('written before', $c['before'], 24) : '') . (($c['already'] ?? 0) > 0 ? '      ' . $this->dots('already there', $c['already'], 24) : ''));
            $this->line('  -> ' . $this->dots('held', $heldTotal, 24) . ($reasons !== '' ? '      (' . $reasons . ')' : ''));
            $terms = [$isRatings ? $c['ratings'] : $c['levels']];
            foreach (['before', 'already'] as $extra) {
                if (($c[$extra] ?? 0) > 0) {
                    $terms[] = $c[$extra];
                }
            }
            $terms[] = $heldTotal;
            $this->line('  check: ' . number_format($plan['legacy_rows']) . ' = ' . implode(' + ', array_map('strval', $terms)) . '   ' . (array_sum($terms) === $plan['legacy_rows'] ? 'OK' : 'DIFFERENT'));
            if ($isRatings && $c['six'] > 0) {
                $this->line('  of the ratings: level 6 kept as 5 (the original stays in the note and the map): ' . $c['six']);
            }
        } elseif ($plan['step'] === 'M2') {
            $m = $c['master_skills'];
            $r = $c['s_jobrole'];
            $this->line($this->dots('catalogue rows', (int) $plan['legacy_rows']));
            $this->line('  -> ' . $this->dots('master_skills', $m['rows'], 24) . '      S ' . $m['S'] . '  O ' . $m['O'] . '  E ' . $m['E'] . ($m['other'] > 0 ? '  other ' . $m['other'] : ''));
            $this->line('  -> ' . $this->dots('s_jobrole', $r['rows'], 24) . '      S ' . $r['S'] . '  O ' . $r['O'] . '  E ' . $r['E'] . ($r['other'] > 0 ? '  other ' . $r['other'] : ''));
            $this->line('  check: ' . number_format($plan['legacy_rows']) . ' = ' . number_format($m['rows']) . ' + ' . number_format($r['rows']) . '   ' . ($plan['legacy_rows'] === $m['rows'] + $r['rows'] ? 'OK' : 'DIFFERENT'));
        } elseif ($plan['step'] === 'M3') {
            $this->line($this->dots('alive skills', (int) $plan['legacy_rows']));
            $this->line('  -> ' . $this->dots('stamped from the catalogue', $c['stamped'], 31) . '  S ' . $c['S'] . '  O ' . $c['O'] . '  E ' . $c['E'] . ($c['other'] > 0 ? '  other ' . $c['other'] : ''));
            $this->line('  -> no framework: no_code ' . $c[LegacySkillMap::NO_CODE] . '  code_not_in_catalogue ' . $c[LegacySkillMap::CODE_NOT_IN_CATALOGUE]);
            $sum = $c['stamped'] + $c[LegacySkillMap::NO_CODE] + $c[LegacySkillMap::CODE_NOT_IN_CATALOGUE];
            $this->line('  check: ' . number_format($plan['legacy_rows']) . ' = ' . $c['stamped'] . ' + ' . $c[LegacySkillMap::NO_CODE] . ' + ' . $c[LegacySkillMap::CODE_NOT_IN_CATALOGUE] . '   ' . ($sum === $plan['legacy_rows'] ? 'OK' : 'DIFFERENT'));
        } else {
            $held = $c['held'];
            $h = fn (string $reason) => (int) ($held[$reason] ?? 0);
            $this->line($this->dots('legacy rows', (int) $plan['legacy_rows']));
            $this->line('  -> ' . $this->dots('reference rows', $c['refs'], 24) . '      ' . $this->dots('collapsed duplicates', $c['collapsed'], 24));
            $this->line('  -> ' . $this->dots('held ' . LegacySkillMap::HELD_SKILL_NOT_IN_LIBRARY, $h(LegacySkillMap::HELD_SKILL_NOT_IN_LIBRARY), 24) . '    ' . $this->dots('held ' . LegacySkillMap::HELD_ROLE_UNRESOLVED, $h(LegacySkillMap::HELD_ROLE_UNRESOLVED), 24)
                . '    ' . $this->dots('held ' . LegacySkillMap::HELD_LEVEL_TEXT, $h(LegacySkillMap::HELD_LEVEL_TEXT), 24));
            $this->line('  -> ' . $this->dots('held ' . LegacySkillMap::HELD_SKILL_AMBIGUOUS, $h(LegacySkillMap::HELD_SKILL_AMBIGUOUS), 24) . '      ' . $this->dots('held ' . LegacySkillMap::HELD_ROLE_DELETED, $h(LegacySkillMap::HELD_ROLE_DELETED), 24)
                . ($h(LegacySkillMap::HELD_LEGACY_DELETED) > 0 ? '      ' . $this->dots('held ' . LegacySkillMap::HELD_LEGACY_DELETED, $h(LegacySkillMap::HELD_LEGACY_DELETED), 24) : ''));
            $terms = [$c['refs'], $c['collapsed'], $h(LegacySkillMap::HELD_SKILL_NOT_IN_LIBRARY), $h(LegacySkillMap::HELD_ROLE_UNRESOLVED), $h(LegacySkillMap::HELD_LEVEL_TEXT), $h(LegacySkillMap::HELD_SKILL_AMBIGUOUS), $h(LegacySkillMap::HELD_ROLE_DELETED)];
            if ($h(LegacySkillMap::HELD_LEGACY_DELETED) > 0) {
                $terms[] = $h(LegacySkillMap::HELD_LEGACY_DELETED);
            }
            $this->line('  check: ' . number_format($plan['legacy_rows']) . ' = ' . implode(' + ', array_map('strval', $terms)) . '   ' . (array_sum($terms) === $plan['legacy_rows'] ? 'OK' : 'DIFFERENT'));
            $this->line('  of the migrated rows: level 6 kept as 5: ' . $c['six'] . '; skill found by code ' . $c['via']['skill_code'] . ', by code family ' . $c['via']['skill_family'] . ', by title ' . $c['via']['skill_title']
                . '; role by id ' . $c['via']['role_id'] . ', by name ' . $c['via']['role_name']);
        }
        $this->line('  this run writes: ' . $this->writes($plan['writes']));
    }

    /** @param array<string, mixed> $w */
    private function writes(array $w): string
    {
        $extras = [];
        foreach (['wrappers_new' => 'wrappers new', 'details_new' => 'detail rows new', 'details_filled' => 'detail rows filled', 'ratings_new' => 'ratings new', 'levels_new' => 'level rows new'] as $key => $label) {
            if (($w[$key] ?? 0) > 0) {
                $extras[] = $label . ' ' . $w[$key];
            }
        }

        return sprintf(
            'map rows new %d, updated %d; references new %d, raised %d; %sunchanged %d',
            $w['map_new'] ?? 0, $w['map_updated'] ?? 0, $w['refs_new'] ?? 0, $w['refs_raised'] ?? 0, $extras === [] ? '' : implode(', ', $extras) . '; ', $w['unchanged'] ?? 0
        );
    }

    /**
     * The ids of the held rows of each M5, M6 and M7 plan (M7: table|id of the group's first row), one CSV per organisation and step: the legacy id and the reason, nothing else (never a name of a person or a role).
     *
     * @param  list<array<string, mixed>>  $plans
     */
    private function heldCsv(array $plans, string $runId, ?string $dir): void
    {
        if ($dir === null) {
            return;
        }
        foreach ($plans as $plan) {
            if (! in_array($plan['step'], ['M5', 'M6', 'M7'], true) || $plan['held'] === []) {
                continue;
            }
            $lines = ['legacy_id,reason'];
            foreach ($plan['held'] as $id => $reason) {
                $lines[] = $id . ',' . $reason;
            }
            $path = $dir . "/legacy-skills-{$runId}-" . strtolower($plan['step']) . "-tenant{$plan['tenant']}-held.csv";
            $this->line($this->save($path, implode("\n", $lines) . "\n") ? "  held ids saved to {$path}" : "  the held ids could not be saved to {$path}");
        }
    }
}
