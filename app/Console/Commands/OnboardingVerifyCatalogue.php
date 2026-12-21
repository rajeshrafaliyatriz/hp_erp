<?php

namespace App\Console\Commands;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Step;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks the onboarding catalogue against ONE database, read-only.
 *
 * WHY THIS EXISTS: a migration is not a schema. Dev, db3 and live are not copies of each other (tables and columns arrive by hand, one file at a time), and a step whose proof names a
 * column the host does not have would break on that host while every test stays green. This command asks the host itself, through information_schema, and fails (exit code 1)
 * when anything a step needs is not there:
 *
 *   - the step's gate link resolves to a menu row that is switched on (`status = 1`) and not deleted;
 *   - every table and every column the step's proof reads (`Proof::describe()`) exists.
 *
 * One honest exception, reported as a note and not as a failure: the `platform` journey is gated by hidden rights rows (`status = 0`: they anchor rights and never appear in the
 * sidebar; `platformright:` and the platform tiles read them by link alone). See the comment in Catalogue/Journeys/Platform.php.
 *
 * It only ever SELECTs (menu rows, information_schema). `--connection=` picks the host; without it the default connection (dev) is checked. Run it against another host only on the
 * owner's word.
 */
class OnboardingVerifyCatalogue extends Command
{
    protected $signature = 'onboarding:verify-catalogue {--connection= : the database connection to check (default: the default connection)}';

    protected $description = 'Check every onboarding step (gate link and proof tables/columns) against one database, read-only';

    public function handle(): int
    {
        $name = trim((string) $this->option('connection'));

        try {
            $connection = DB::connection($name !== '' ? $name : null);
            $connection->getPdo();
        } catch (Throwable $e) {
            $this->error('Cannot open the connection: ' . $e->getMessage());

            return self::FAILURE;
        }

        try {
            $catalogue = CatalogueRegistry::default();
        } catch (Throwable $e) {
            $this->error('The catalogue does not build: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->line('Connection: ' . ($name !== '' ? $name : 'default') . ' (' . $connection->getDatabaseName() . ' on ' . (string) ($connection->getConfig('host') ?? '?') . ')');

        $menu = $this->menuRows($connection, $catalogue->gateLinks());
        $schema = [];
        $problems = 0;
        $notes = 0;
        $steps = 0;

        foreach ($catalogue->journeys() as $journey) {
            $this->line('');
            $this->line(strtoupper($journey->module) . ' (' . count($journey->steps) . ' steps)');

            foreach ($journey->steps as $step) {
                $steps++;
                [$line, $failed, $noted] = $this->checkStep($connection, $step, $menu, $schema);
                $problems += $failed;
                $notes += $noted;
                $failed > 0 ? $this->error($line) : ($noted > 0 ? $this->warn($line) : $this->line($line));
            }
        }

        $this->line('');
        $this->line("Steps checked: {$steps}. Problems: {$problems}. Notes: {$notes}.");

        if ($problems > 0) {
            $this->error('The catalogue does not fit this database.');

            return self::FAILURE;
        }

        $this->info($notes > 0 ? 'Every step fits this database (see the notes above).' : 'Every step fits this database.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $links
     * @return array<string, list<object>> access_link => the rows (not deleted) that carry it
     */
    private function menuRows(Connection $connection, array $links): array
    {
        try {
            $rows = $connection->table('tblmenumaster_g2g')
                ->whereIn('access_link', $links)
                ->whereNull('deleted_at')
                ->get(['id', 'access_link', 'status', 'sub_institute_id'])
                ->groupBy('access_link');
        } catch (Throwable $e) {
            // No menu table at all: every gate is reported missing below, and the run fails.
            $this->error('The menu table cannot be read on this connection: ' . $e->getMessage());

            return [];
        }

        return $rows->map(fn ($group) => $group->all())->all();
    }

    /**
     * @param  array<string, list<object>>  $menu
     * @param  array<string, list<string>|null>  $schema  table => its columns (null = no such table), filled as we go
     * @return array{0: string, 1: int, 2: int} the line to print, problems, notes
     */
    private function checkStep(Connection $connection, Step $step, array $menu, array &$schema): array
    {
        $failed = 0;
        $noted = 0;
        $parts = [];

        // 1. The gate.
        $rows = $menu[$step->gate->link] ?? [];
        $live = array_values(array_filter($rows, fn ($row) => (int) $row->status === 1));

        if ($live !== []) {
            $parts[] = 'gate ok (menu ' . $live[0]->id . (count($live) > 1 ? ', ' . count($live) . ' rows share this link' : '') . ')';
            $noted += count($live) > 1 ? 1 : 0;
        } elseif ($rows !== [] && $step->module() === 'platform') {
            $parts[] = 'gate is a hidden rights row (menu ' . $rows[0]->id . ', status 0): the engine must accept it for the platform journey';
            $noted++;
        } elseif ($rows !== []) {
            $parts[] = 'GATE SWITCHED OFF (menu ' . $rows[0]->id . ', status ' . $rows[0]->status . ') ' . $step->gate->link;
            $failed++;
        } else {
            $parts[] = 'GATE MISSING ' . $step->gate->link;
            $failed++;
        }

        // 2. The proof's tables and columns.
        $missing = [];

        foreach ($step->proof->describe() as $table => $columns) {
            if (! array_key_exists($table, $schema)) {
                $schema[$table] = $this->columnsOf($connection, $table);
            }

            if ($schema[$table] === null) {
                $missing[] = "table {$table}";

                continue;
            }

            foreach ($columns as $column) {
                if (! in_array(strtolower($column), $schema[$table], true)) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }

        if ($missing === []) {
            $reads = array_map(fn (string $table, array $columns) => $table . '(' . count($columns) . ')', array_keys($step->proof->describe()), array_values($step->proof->describe()));
            $parts[] = 'proof ok' . ($reads === [] ? ' (nothing to read)' : ' [' . implode(', ', $reads) . ']');
        } else {
            $parts[] = 'PROOF NEEDS WHAT IS NOT THERE: ' . implode(', ', $missing);
            $failed++;
        }

        return [sprintf('  %s %-32s %s', $failed > 0 ? '[FAIL]' : ($noted > 0 ? '[note]' : '[ ok ]'), $step->key, implode('; ', $parts)), $failed, $noted];
    }

    /** @return list<string>|null the lower-cased column names of a table, or null when the table is not there */
    private function columnsOf(Connection $connection, string $table): ?array
    {
        try {
            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $rows = $connection->select('SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                $columns = array_map(fn ($row) => strtolower((string) ($row->c ?? $row->COLUMN_NAME ?? '')), $rows);
            } else {
                $schema = $connection->getSchemaBuilder();
                $columns = $schema->hasTable($table) ? array_map('strtolower', $schema->getColumnListing($table)) : [];
            }
        } catch (Throwable) {
            return null;
        }

        return $columns === [] ? null : array_values($columns);
    }
}
