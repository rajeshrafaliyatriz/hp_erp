<?php

namespace App\Console\Commands;

use App\Services\Competency\EnginePreview;
use App\Services\Competency\EngineRules;
use App\Services\Competency\EngineSwitches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ ONLY: what the three capability-engine switches (FO1a no target, FO1b self-ratings, FO1c stale ratings) WOULD change if an organisation turned them on - before -> after.
 *
 *   php artisan capability:engine-preview --tenant=6,7                       dev host (or the sqlite test database); prints, per organisation, the counts below
 *   php artisan capability:engine-preview --tenant=7 --connection=live        any other host must be named; only SELECT is ever sent
 *   php artisan capability:engine-preview --tenant=7 --stale-days=90          the window the "stale" scenarios use (default 180, 1-3650)
 *   php artisan capability:engine-preview --tenant=6,7 --json                 the same numbers as JSON
 *
 * Per organisation it prints what is there (people, requirement rows, how many have no target level, how many competencies rest on self-ratings only, how many ratings are older than
 * the window) and then, for each switch on its own and for all three together, the requirement rows in each state (met / gap / unmeasured / no target / unverified / stale), how many
 * rows, people and competencies differ from today's answer, and the Dashboard's own people figures (in scope / with a role / assessable / measured / with a gap / meeting every
 * requirement). The classification is the engine's own (EngineRules), so the preview cannot promise something the switch will not do.
 *
 * It never writes: not a switch, not a log, not a setting. Turning a switch on is a separate act, by an administrator, in the organisation's settings (EngineSettingsController).
 * An organisation must be named (there is no "all"), and without --connection only the dev host runs - the same refusal the other capability commands make.
 */
class CapabilityEnginePreviewCommand extends Command
{
    protected $signature = 'capability:engine-preview
        {--tenant= : Organisation ids, comma separated (required)}
        {--stale-days=180 : The window the stale scenarios use, in days (1-3650)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--json : Print the numbers as JSON instead of text}';

    protected $description = 'Read only: how many requirement rows, people and competencies the three capability-engine switches would change if turned on (before -> after).';

    public function handle(EnginePreview $preview): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $tenants = $this->tenants();
        if (is_string($tenants)) {
            $this->error($tenants);

            return self::INVALID;
        }

        $days = $this->option('stale-days');
        if (!is_string($days) || !ctype_digit($days) || (int) $days < 1 || (int) $days > EngineSwitches::MAX_STALE_DAYS) {
            $this->error('--stale-days must be a whole number from 1 to ' . EngineSwitches::MAX_STALE_DAYS . '.');

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            $results = [];
            foreach ($tenants as $tenant) {
                $results[] = $preview->forTenant($tenant, (int) $days);
            }
        } finally {
            DB::setDefaultConnection($previous);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['connection' => $explicit ?? $previous, 'tenants' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line('capability:engine-preview - READ ONLY (only SELECT statements are sent) - connection ' . ($explicit ?? $previous));
        foreach ($results as $result) {
            $this->report($result);
        }
        $this->line('');
        $this->line('Nothing was changed. This command only reads; turning a switch on is a separate step in the organisation\'s settings.');

        return self::SUCCESS;
    }

    /** @return list<int>|string the organisations asked for, or a refusal */
    private function tenants(): array|string
    {
        $given = $this->option('tenant');
        if (!is_string($given) || trim($given) === '') {
            return 'Name the organisations with --tenant=6,7 (there is no "all": each one is read in full).';
        }

        $ids = [];
        foreach (explode(',', $given) as $part) {
            $part = trim($part);
            if (!ctype_digit($part) || (int) $part <= 0) {
                return '--tenant must be whole numbers above 0 (organisation ids), comma separated.';
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $r one EnginePreview::forTenant() answer */
    private function report(array $r): void
    {
        $f = $r['facts'];
        $days = (int) $r['stale_days'];
        $now = $r['current'];

        $this->line('');
        $this->line("Organisation {$r['tenant']} - today {$r['today']}, stale window {$days} days");
        $this->line(sprintf(
            '  Switches in force now: no target is not met = %s; self-ratings are unverified = %s; stale after = %s',
            $now[EngineSwitches::NO_TARGET] ? 'ON' : 'off',
            $now[EngineSwitches::SELF_RATING] ? 'ON' : 'off',
            (int) $now[EngineSwitches::STALE_DAYS] === 0 ? 'never (off)' : $now[EngineSwitches::STALE_DAYS] . ' days'
        ));

        $n = fn ($v) => number_format((int) $v);
        $this->line('  What is there:');
        $this->line(sprintf('    %s active people, %s with a job role; %s requirement rows for them.', $n($f['people_active']), $n($f['people_with_role']), $n($f['requirement_rows'])));
        $this->line(sprintf(
            '    %s of %s requirement rows have no target level (the organisation defines %s of %s role requirements without a level).',
            $n($f['requirement_rows_without_target']), $n($f['requirement_rows']), $n($f['requirement_definitions_without_target']), $n($f['requirement_definitions'])
        ));
        $this->line(sprintf('    %s of %s rated competencies rest on ratings the people gave themselves.', $n($f['self_only_pairs']), $n($f['measured_pairs'])));
        $older = (int) $f['ratings_older_than_stale_days'];
        $this->line(sprintf(
            '    %s %s older than %d days (%s ratings in all; oldest %s, newest %s).',
            $n($older), $older === 1 ? 'rating is' : 'ratings are', $days, $n($f['ratings_total']),
            $f['oldest_rating'] === null ? 'none' : substr((string) $f['oldest_rating'], 0, 10),
            $f['newest_rating'] === null ? 'none' : substr((string) $f['newest_rating'], 0, 10)
        ));

        $this->line('');
        $this->line('  What would change - requirement rows by state, and how many rows / people / competencies differ from today:');
        $this->line(sprintf('    %-47s %6s %6s %6s %6s %6s %6s   %s', 'switch', 'met', 'gap', 'unmeas', 'no_tgt', 'unver', 'stale', 'rows / people / competencies changed'));
        foreach ($r['scenarios'] as $s) {
            $c = $s['counts'];
            $this->line(sprintf(
                '    %-47s %6d %6d %6d %6d %6d %6d   %s',
                $s['label'], $c[EngineRules::MET], $c[EngineRules::GAP], $c[EngineRules::UNMEASURED], $c[EngineRules::NO_TARGET], $c[EngineRules::UNVERIFIED], $c[EngineRules::STALE],
                $s['changed']['rows'] === 0 ? '-' : sprintf('%d / %d / %d', $s['changed']['rows'], $s['changed']['people'], $s['changed']['competencies'])
            ));
        }

        $this->line('');
        $this->line('  What the Dashboard would say - people:');
        $this->line(sprintf('    %-47s %8s %8s %10s %9s %8s %14s', 'switch', 'in scope', 'with role', 'assessable', 'measured', 'with gap', 'meeting every one'));
        foreach ($r['scenarios'] as $s) {
            $d = $s['dashboard'];
            $this->line(sprintf('    %-47s %8d %8d %10d %9d %8d %14d', $s['label'], $d['in_scope'], $d['with_role'], $d['assessable'], $d['measured'], $d['with_gap'], $d['meeting_all']));
        }
    }
}
