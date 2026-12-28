<?php

namespace App\Console\Commands;

use App\Services\IndustryPack\PackBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the industry packs (the master) from the global catalogue. A DRY RUN BY DEFAULT: it reads, prints and writes a report, and writes nothing to the database.
 *
 *   php artisan industry-pack:build --connection=live                                   every industry, read-only, writes Docs/industry-packs/BUILD-REPORT.md
 *   php artisan industry-pack:build --connection=live --industry="Information Technology|Healthcare"
 *   php artisan industry-pack:build --apply                                             dev host: writes each industry as a DRAFT pack
 *   php artisan industry-pack:build --apply --publish --connection=live --confirm-live  freezes the packs (owner's go only)
 *
 * Without --connection only the dev host is used (the same guard as the legacy-skills and product-master commands), so nobody builds against production because a machine's default connection points
 * there: naming the connection is the deliberate act, and --apply on any other host also needs --confirm-live. A pack that is already published is never changed: an identical rebuild writes nothing, a
 * different one becomes the next version.
 */
class IndustryPackBuildCommand extends Command
{
    protected $signature = 'industry-pack:build
        {--industry= : one industry, or several separated by | (a name may hold a comma); default: all of s_industries}
        {--apply : write the packs as drafts (default: a dry run that writes nothing)}
        {--publish : with --apply, freeze the packs written (status published)}
        {--connection= : the database connection to use; without it only the dev host is allowed}
        {--confirm-live : needed with --apply on any host other than the dev host}
        {--report= : where to write the markdown report (default Docs/industry-packs/BUILD-REPORT.md)}
        {--json : print the summary as JSON}';

    protected $description = 'Build the industry packs (departments, roles, tasks, skills) from the catalogue. Dry run by default.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;

        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));

        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $name = $explicit ?? (string) config('database.default');
        $apply = (bool) $this->option('apply');
        $config = (array) config('database.connections.' . $name);
        $host = (string) ($config['host'] ?? $config['database'] ?? $name);
        $onDevHost = in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true)
            ? $host === ProductMasterCheckCommand::DEV_HOST
            : true;

        if ($apply && ! $onDevHost && ! $this->option('confirm-live')) {
            $this->error("--apply on host '{$host}' needs --confirm-live (the dev host does not).");

            return self::INVALID;
        }

        if ($this->option('publish') && ! $apply) {
            $this->error('--publish only means something with --apply.');

            return self::INVALID;
        }

        if ($apply && ! Schema::connection($name)->hasTable('industry_packs')) {
            $this->error("The pack tables do not exist on '{$name}'. Run database/migrations/2027_02_05_090000_create_industry_pack_master_tables.php first.");

            return self::FAILURE;
        }

        $builder = new PackBuilder($name);
        $all = $builder->industries();
        $wanted = $all;

        if (is_string($this->option('industry')) && $this->option('industry') !== '') {
            $wanted = array_values(array_filter(array_map('trim', explode('|', (string) $this->option('industry'))), static fn ($v) => $v !== ''));
            $unknown = array_values(array_diff($wanted, $all));

            if ($unknown !== []) {
                $this->error('Not an industry of s_industries: ' . implode(' | ', $unknown));

                return self::INVALID;
            }
        }

        $this->line(($apply ? 'APPLY' : 'DRY RUN') . " on '{$name}' (host {$host}): " . count($wanted) . ' industr' . (count($wanted) === 1 ? 'y' : 'ies'));

        $drafts = [];
        $written = [];

        foreach ($wanted as $industry) {
            $draft = $builder->build($industry);
            $drafts[$industry] = $draft;

            $line = sprintf(
                '%-40s departments %3d  roles %4d  tasks %5d  skills %4d  role-skill links %5d  competencies %3d  items %3d  role needs %5d  categories %3d  frameworks %2d  levels %2d',
                $industry,
                count($draft['departments']),
                count($draft['roles']),
                count($draft['tasks']),
                count($draft['skills']),
                count($draft['role_skills']),
                count($draft['competencies']),
                count($draft['items']),
                count($draft['role_competencies']),
                count($draft['taxonomy']),
                count($draft['frameworks']),
                count(array_filter($draft['levels'], static fn (array $l) => $l['scale'] === 'org'))
            );

            if ($apply) {
                $packId = $builder->persist($draft, null, $draft['source_note'] ?? 'industry-pack:build', (bool) $this->option('publish'));
                $written[$industry] = $packId;
                $line .= $packId === null ? '  unchanged (same content as the latest version)' : "  written as pack #{$packId}";
            }

            $this->line($line);
        }

        $path = $this->option('report');
        $path = is_string($path) && $path !== '' ? $path : base_path('Docs/industry-packs/BUILD-REPORT.md');
        $report = $this->markdown($drafts, $name, $host, $apply, (bool) $this->option('publish'), $written);

        $dir = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Could not create {$dir}.");

            return self::FAILURE;
        }

        if (@file_put_contents($path, $report, LOCK_EX) === false) {
            $this->error("Could not write the report to {$path}.");

            return self::FAILURE;
        }

        $this->line("Report: {$path}");

        if ($this->option('json')) {
            $this->line((string) json_encode(array_map(static fn (array $d) => ['counts' => $d['report']['counts'], 'content_hash' => $d['content_hash']], $drafts), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string,mixed>>  $drafts
     * @param  array<string, int|null>  $written
     */
    private function markdown(array $drafts, string $connection, string $host, bool $apply, bool $publish, array $written): string
    {
        $out = [];
        $out[] = '# Industry pack build report';
        $out[] = '';
        $out[] = '- Run: ' . now()->toDateTimeString() . ' (app timezone)';
        $out[] = "- Connection: `{$connection}`, host `{$host}`";
        $out[] = '- Mode: ' . ($apply ? ('**APPLY**: packs written as ' . ($publish ? 'published (frozen)' : 'drafts')) : '**DRY RUN**: nothing was written to the database');
        $out[] = '- Source: the global catalogue only (`s_industries`, `s_jobrole`, `s_jobrole_task`, `s_jobrole_skills`, `master_skills`). No organisation\'s data was read.';
        $out[] = '- Competencies, KASBA items and role requirements come from reviewed curation files (`database/industry-packs/curation/`), not from the catalogue; an industry with no file has none.';
        $out[] = '';
        $out[] = '## Summary (what each pack would hold)';
        $out[] = '';
        $out[] = '| Industry | Departments | Roles (kept / catalogue) | Tasks (kept / catalogue) | Skills | Role-skill links (kept / catalogue) | Competencies | KASBA items | Role needs | Taxonomy nodes | Frameworks | Level rows | Rows left out |';
        $out[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|';

        foreach ($drafts as $industry => $draft) {
            $c = $draft['report']['counts'];
            $left = array_sum(array_column($draft['report']['exclusions'], 'count'));
            $out[] = sprintf(
                '| %s | %d | %d / %d | %d / %d | %d | %d / %d | %d | %d | %d | %d | %d | %d | %d |',
                $industry,
                $c['departments']['included'],
                $c['roles']['included'],
                $c['roles']['source'],
                $c['tasks']['included'],
                $c['tasks']['source'],
                $c['skills']['included'],
                $c['role_skills']['included'],
                $c['role_skills']['source'],
                $c['competencies']['included'],
                $c['items']['included'],
                $c['role_competencies']['included'],
                $c['taxonomy']['included'],
                $c['frameworks']['included'],
                $c['levels']['included'],
                $left
            );
        }

        $out[] = '';
        $out[] = 'Read "kept / catalogue" as: rows the pack keeps, out of the rows the catalogue holds for that industry before cleaning.';
        $out[] = '';
        $out[] = '## What was left out, and why';

        foreach ($drafts as $industry => $draft) {
            $out[] = '';
            $out[] = "### {$industry}";

            if ($draft['report']['exclusions'] === []) {
                $out[] = '';
                $out[] = 'Nothing was left out.';
            } else {
                $out[] = '';
                $out[] = '| Component | Reason | Rows | Examples |';
                $out[] = '|---|---|---:|---|';

                foreach ($draft['report']['exclusions'] as $e) {
                    $examples = implode('; ', array_map(static fn (string $x) => str_replace('|', '/', $x), $e['examples']));
                    $out[] = "| {$e['component']} | {$e['reason']} | {$e['count']} | {$examples} |";
                }
            }

            foreach ($draft['report']['notes'] as $note) {
                $out[] = '';
                $out[] = "Note: {$note}";
            }
        }

        $out[] = '';

        return implode("\n", $out);
    }
}
