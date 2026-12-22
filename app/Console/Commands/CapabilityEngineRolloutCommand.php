<?php

namespace App\Console\Commands;

use App\Services\Competency\EnginePreview;
use App\Services\Competency\EngineSwitches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE NEW ENGINE FOR EVERY ORGANISATION, IN WAVES (owner decision of 7 Dec 2026, item E1: "enable the new engine for ALL organisations in a controlled rollout: previews, compare, fix issues first, rollback")
 *
 *   php artisan capability:engine-rollout                          DRY RUN for every organisation: what the three switches would change, and the wave each belongs to
 *   php artisan capability:engine-rollout --wave=1 --apply         turn the three switches on for the organisations of that wave (before-image first)
 *   php artisan capability:engine-rollout --tenant=7 --apply       or for named organisations
 *   php artisan capability:engine-rollout --rollback=<summary> --apply     put the switches back exactly as that run found them
 *   --connection=live                                              the database (without it only the dev host is used)
 *
 * THE WAVES, read from the engine's own preview (App\Services\Competency\EnginePreview classifies every person-and-requirement row with the engine's rules, so a number printed here is what the
 * switches will do):
 *   0  nothing to measure: no person with a requirement row. The switches are inert there; turning them on only sets the policy for data that arrives later.
 *   1  rows to measure, and NO row would change.
 *   2  a few rows change (up to --max-changed, default 50).
 *   3  more than that. Never applied unless --include-large is given: read its comparison first.
 *
 * What "on" means: a requirement with no target is "no target" (never "met"), a rating a person gave themselves is "unverified", a rating older than --stale-days (default 180) is "stale". It writes the
 * SAME three settings rows the Weighting and Configuration screen writes (EngineSwitches::save) and one audit row per organisation, and nothing else: no rating, requirement or person is touched. The
 * approval gate, the plan-closing switch and the group-weights switch are separate decisions and are not changed here.
 */
class CapabilityEngineRolloutCommand extends Command
{
    public const FORMAT = 'capability-engine-rollout/1';

    protected $signature = 'capability:engine-rollout
        {--wave= : 0 nothing to measure, 1 rows but none would change, 2 a few rows change, 3 the rest (needs --include-large)}
        {--tenant= : Organisation ids, comma separated (instead of --wave)}
        {--stale-days=180 : The window of the stale switch}
        {--max-changed=50 : The most rows that may change for an organisation to count as wave 2}
        {--include-large : Allow wave 3 (an organisation with a large change)}
        {--actor= : The user id recorded as the person who made the change (optional)}
        {--apply : Turn the switches on (default: a dry run that writes nothing)}
        {--rollback= : Path of a summary written by an earlier --apply: shows (and with --apply, takes back) exactly that run}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/engine-rollout)}';

    protected $description = 'Dry run by default: turn the three engine switches on for every organisation in waves, with a before-image and a rollback.';

    /** The wave an organisation belongs to, from the numbers of its preview. */
    public static function waveFor(int $rowsMeasured, int $rowsChanged, int $maxChanged): int
    {
        if ($rowsMeasured <= 0) {
            return 0;
        }
        if ($rowsChanged <= 0) {
            return 1;
        }

        return $rowsChanged <= $maxChanged ? 2 : 3;
    }

    /** @return array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int} */
    public static function target(int $staleDays): array
    {
        return EngineSwitches::normalise([EngineSwitches::NO_TARGET => true, EngineSwitches::SELF_RATING => true, EngineSwitches::STALE_DAYS => $staleDays]);
    }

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
                : $this->rollout($label, (bool) $this->option('apply'));
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    // ------------------------------------------------------------------ the dry run and the apply

    private function rollout(string $connection, bool $apply): int
    {
        $days = (int) $this->option('stale-days');
        $max = max(0, (int) $this->option('max-changed'));
        if ($days < 1 || $days > EngineSwitches::MAX_STALE_DAYS) {
            $this->error('--stale-days must be between 1 and ' . EngineSwitches::MAX_STALE_DAYS . '.');

            return self::INVALID;
        }

        $wave = $this->option('wave');
        $named = $this->option('tenant');
        $wanted = null;
        if (is_string($named) && $named !== '') {
            $wanted = array_values(array_unique(array_filter(array_map('intval', explode(',', $named)), fn ($v) => $v > 0)));
            if ($wanted === []) {
                $this->error('--tenant must name organisation ids, e.g. --tenant=6,7.');

                return self::INVALID;
            }
        } elseif ($wave !== null && $wave !== '' && ! in_array((string) $wave, ['0', '1', '2', '3'], true)) {
            $this->error('--wave must be 0, 1, 2 or 3.');

            return self::INVALID;
        }
        if ($apply && $wanted === null && ($wave === null || $wave === '')) {
            $this->error('Name what to turn on: --wave=0|1|2|3 or --tenant=<ids>. A dry run needs neither.');

            return self::INVALID;
        }

        $actor = null;
        $given = $this->option('actor');
        if (is_string($given) && $given !== '') {
            if (! ctype_digit($given) || (int) $given <= 0) {
                $this->error('--actor must be a user id.');

                return self::INVALID;
            }
            $actor = (int) $given;
        }

        $tenants = $wanted ?? DB::table('school_setup')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $target = self::target($days);
        $switches = app(EngineSwitches::class);
        $preview = app(EnginePreview::class);

        $this->line('capability:engine-rollout - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - stale window ' . $days . ' days');
        $this->line(sprintf('  %-6s %-5s %-10s %-9s %-9s %-26s %s', 'org', 'wave', 'rows', 'changed', 'people', 'meeting every requirement', 'switches now'));

        $plan = [];
        foreach ($tenants as $tenant) {
            try {
                $out = $preview->forTenant($tenant, $days);
            } catch (Throwable $e) {
                $this->line(sprintf('  %-6d could not be previewed: %s', $tenant, mb_substr($e->getMessage(), 0, 100)));

                continue;
            }

            $rows = (int) array_sum($out['scenarios']['today']['counts']);
            $changed = (int) $out['scenarios']['all']['changed']['rows'];
            $people = (int) ($out['facts']['people_active'] ?? 0);
            $meetNow = (int) ($out['scenarios']['today']['dashboard']['meeting_all'] ?? 0);
            $meetAfter = (int) ($out['scenarios']['all']['dashboard']['meeting_all'] ?? 0);
            $current = $switches->for($tenant);
            $alreadyOn = $current === $target;
            $thisWave = self::waveFor($rows, $changed, $max);

            $plan[$tenant] = ['wave' => $thisWave, 'rows' => $rows, 'changed' => $changed, 'meeting_now' => $meetNow, 'meeting_after' => $meetAfter, 'current' => $current, 'already_on' => $alreadyOn];
            $this->line(sprintf('  %-6d %-5d %-10d %-9d %-9d %-26s %s', $tenant, $thisWave, $rows, $changed, $people, $meetNow . ' -> ' . $meetAfter, $alreadyOn ? 'already on' : json_encode($current)));
        }

        $selected = [];
        foreach ($plan as $tenant => $p) {
            if ($p['already_on']) {
                continue;
            }
            if ($wanted !== null ? true : ($wave !== null && $wave !== '' && (int) $wave === $p['wave'])) {
                $selected[] = $tenant;
            }
        }
        $large = array_values(array_filter($selected, fn ($t) => $plan[$t]['wave'] === 3));
        if ($large !== [] && ! $this->option('include-large')) {
            $this->line('  Held back, wave 3 (more than ' . $max . ' rows change; read the comparison, then add --include-large): ' . implode(', ', $large));
            $selected = array_values(array_diff($selected, $large));
        }

        $this->line('  ' . ($selected === [] ? 'Nothing selected.' : 'Selected: ' . implode(', ', $selected) . '.'));

        if (! $apply) {
            $this->line('Nothing was written. Add --wave=N (or --tenant=...) --apply to turn the switches on; a before-image is saved first.');

            return self::SUCCESS;
        }
        if ($selected === []) {
            $this->line('Nothing to turn on.');

            return self::SUCCESS;
        }

        $stamp = now()->format('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        $startedAt = now()->toDateTimeString();
        $before = [];
        foreach ($selected as $tenant) {
            $before[$tenant] = [
                'switches' => $plan[$tenant]['current'],
                'rows' => DB::table(EngineSwitches::STORE)->where('sub_institute_id', $tenant)->where('scope', EngineSwitches::SCOPE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
                'wave' => $plan[$tenant]['wave'],
            ];
        }
        $beforePath = $this->folder() . "/engine-rollout-{$stamp}-before.json";
        if (! $this->save($beforePath, ['format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'tenants' => $before])) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = [];
        foreach ($selected as $tenant) {
            DB::transaction(function () use ($tenant, $target, $actor, $switches, $plan): void {
                $before = $plan[$tenant]['current'];
                $after = $switches->save($tenant, $target, $actor);
                $this->audit($tenant, $actor, 'updated_engine_settings', 'Turned the capability engine switches on (rollout wave ' . $plan[$tenant]['wave'] . ')', $this->changes($before, $after));
            });
            $done[$tenant] = $target;
            $this->line(sprintf('  organisation %d: switches on (wave %d). People meeting every requirement, as the preview said: %d -> %d.', $tenant, $plan[$tenant]['wave'], $plan[$tenant]['meeting_now'], $plan[$tenant]['meeting_after']));
        }

        $summaryPath = $this->folder() . "/engine-rollout-{$stamp}-summary.json";
        $this->save($summaryPath, ['format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'started_at' => $startedAt, 'connection' => $connection, 'actor' => $actor,
            'stale_days' => $days, 'target' => $target, 'tenants' => $before, 'before_image' => $beforePath]);
        $this->line('Summary saved to ' . $summaryPath);
        $this->line('DONE. Running it again changes nothing for these organisations. To undo: php artisan capability:engine-rollout --rollback=' . $summaryPath . ' --apply' . ($connection !== (string) config('database.default') ? ' --connection=' . $connection : ''));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ rollback

    private function rollback(string $connection, string $path, bool $apply): int
    {
        $summary = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($summary) || ($summary['format'] ?? null) !== self::FORMAT || ($summary['kind'] ?? null) !== 'summary') {
            $this->error('That file is not a summary written by capability:engine-rollout.');

            return self::INVALID;
        }
        if (($summary['connection'] ?? null) !== $connection) {
            $this->error("That summary was written on connection '" . ($summary['connection'] ?? '?') . "', not '{$connection}'. Name the same connection with --connection.");

            return self::INVALID;
        }

        $switches = app(EngineSwitches::class);
        $target = (array) $summary['target'];
        $this->line('capability:engine-rollout --rollback - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection);

        $back = 0;
        foreach ((array) $summary['tenants'] as $tenant => $was) {
            $tenant = (int) $tenant;
            $now = $switches->for($tenant);
            // only what is still exactly as the run left it: a person who changed a switch since is not overwritten
            if ($now !== EngineSwitches::normalise($target)) {
                $this->line("  organisation {$tenant}: left as it is (the switches were changed after the run).");

                continue;
            }
            $previous = EngineSwitches::normalise((array) $was['switches']);
            $back++;
            $this->line("  organisation {$tenant}: " . ($apply ? 'put back to ' : 'would be put back to ') . json_encode($previous));
            if ($apply) {
                DB::transaction(function () use ($tenant, $switches, $previous, $now): void {
                    $after = $switches->save($tenant, $previous, null);
                    $this->audit($tenant, null, 'rolled_back_engine_rollout', 'Took back the engine rollout: the switches are as they were before', $this->changes($now, $after));
                });
            }
        }

        $this->line(($apply ? 'Put back: ' : 'Would put back: ') . $back . ' organisation(s).');
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to take it back.');
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<int, array{field: string, label: string, old: string, new: string}> */
    private function changes(array $before, array $after): array
    {
        $out = [];
        foreach (EngineSwitches::LABELS as $key => $label) {
            if (($before[$key] ?? null) === ($after[$key] ?? null)) {
                continue;
            }
            $words = fn ($v) => $key === EngineSwitches::STALE_DAYS ? ((int) $v === 0 ? 'Never' : (int) $v . ' days') : ($v ? 'On' : 'Off');
            $out[] = ['field' => $key, 'label' => $label, 'old' => $words($before[$key] ?? 0), 'new' => $words($after[$key] ?? 0)];
        }

        return $out;
    }

    private function audit(int $tenant, ?int $actor, string $action, string $description, array $changes): void
    {
        if ($changes === []) {
            return;
        }

        DB::table('s_competency_activity_log')->insert([
            'sub_institute_id' => $tenant, 'user_id' => $actor, 'actor_name' => null, 'action' => $action, 'description' => $description,
            'subject_type' => 'competency_settings', 'subject_id' => null, 'subject_name' => 'Capability engine switches',
            'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');
        $dir = is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/engine-rollout');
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
