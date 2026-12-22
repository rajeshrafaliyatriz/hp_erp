<?php

namespace App\Console\Commands;

use App\Support\MenuRightsEnforcement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY report of the menu-rights shadow log (D1, config/menu_rights_enforcement.php).
 *
 *   php artisan rights:shadow-report                      the last 14 days, every rule
 *   php artisan rights:shadow-report --days=7 --rule=leave
 *   php artisan rights:shadow-report --connection=live    the same, read from the other database
 *   php artisan rights:shadow-report --json               machine-readable
 *
 * For each rule: how many write requests were EVALUATED (so "nobody would be refused" can be told apart from "nothing was looked at"), how many would have been refused in shadow (and by how
 * many roles of how many organisations), how many were refused in enforce, and the verdict. Then, per rule, who: organisation, role, route, right needed, hits, last seen.
 *
 * Changes nothing. Names no person: a role is shown by its id and name. A rule is ready to enforce when it was evaluated on enough days and would have refused nobody, or when each
 * role it would refuse is a role whose missing right the owner has decided is intended.
 */
class MenuRightsShadowReport extends Command
{
    protected $signature = 'rights:shadow-report
        {--days=14 : How many days back to read}
        {--rule= : Only this rule}
        {--tenant= : Only this organisation (sub_institute_id)}
        {--limit=40 : Most rows of detail per rule}
        {--connection= : Database connection to read (default: the app default)}
        {--json : Print JSON instead of tables}';

    protected $description = 'Read-only report of what menu-rights enforcement would refuse (the shadow log), per rule and per role';

    public function handle(): int
    {
        $db = DB::connection($this->option('connection') ?: null);

        if (! $db->getSchemaBuilder()->hasTable('menu_right_shadow_log')) {
            $this->error('The shadow log table (menu_right_shadow_log) does not exist on this connection: run the migration first.');

            return self::FAILURE;
        }

        $days = max(1, (int) $this->option('days'));
        $from = now()->subDays($days - 1)->toDateString();
        $only = trim((string) $this->option('rule'));
        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (int) $this->option('tenant') : null;
        $limit = max(1, (int) $this->option('limit'));

        $log = fn () => $db->table('menu_right_shadow_log')
            ->where('day', '>=', $from)
            ->when($only !== '', fn ($q) => $q->where('rule', $only))
            ->when($tenant !== null, fn ($q) => $q->where('sub_institute_id', $tenant));

        $seen = $log()->where('mode', MenuRightsEnforcement::SEEN)
            ->selectRaw('rule, SUM(hits) as total, COUNT(DISTINCT day) as days, COUNT(DISTINCT sub_institute_id) as orgs, MIN(day) as first_day')
            ->groupBy('rule')->get()->keyBy('rule');

        $refused = $log()->whereIn('mode', [MenuRightsEnforcement::SHADOW, MenuRightsEnforcement::ENFORCED])
            ->selectRaw('rule, mode, SUM(hits) as total, COUNT(DISTINCT profile_id) as roles, COUNT(DISTINCT sub_institute_id) as orgs')
            ->groupBy('rule', 'mode')->get();

        $names = array_unique(array_merge(array_keys(MenuRightsEnforcement::rules()), $seen->keys()->all(), $refused->pluck('rule')->all()));
        sort($names);

        if ($only !== '') {
            $names = array_values(array_filter($names, fn ($name) => $name === $only));
        }

        $summary = [];

        foreach ($names as $name) {
            $rule = MenuRightsEnforcement::rules()[$name] ?? [];
            $shadow = $refused->first(fn ($row) => $row->rule === $name && $row->mode === MenuRightsEnforcement::SHADOW);
            $enforced = $refused->first(fn ($row) => $row->rule === $name && $row->mode === MenuRightsEnforcement::ENFORCED);
            $evaluated = (int) ($seen[$name]->total ?? 0);
            $wouldRefuse = (int) ($shadow->total ?? 0);

            $summary[] = [
                'rule' => $name,
                'mode_here' => $rule === [] ? 'not configured' : MenuRightsEnforcement::modeOf($name, $rule),
                'evaluated_writes' => $evaluated,
                'days_with_data' => (int) ($seen[$name]->days ?? 0),
                'organisations_seen' => (int) ($seen[$name]->orgs ?? 0),
                'would_refuse' => $wouldRefuse,
                'would_refuse_roles' => (int) ($shadow->roles ?? 0),
                'would_refuse_organisations' => (int) ($shadow->orgs ?? 0),
                'refused_in_enforce' => (int) ($enforced->total ?? 0),
                'verdict' => $this->verdict($evaluated, (int) ($seen[$name]->days ?? 0), $wouldRefuse, (int) ($enforced->total ?? 0), $days),
            ];
        }

        $detail = [];

        foreach ($summary as $row) {
            if ($row['would_refuse'] === 0 && $row['refused_in_enforce'] === 0) {
                continue;
            }

            $rows = $log()->where('rule', $row['rule'])->whereIn('mode', [MenuRightsEnforcement::SHADOW, MenuRightsEnforcement::ENFORCED])
                ->selectRaw('sub_institute_id, profile_id, method, route, action, mode, SUM(hits) as hits, MAX(last_seen_at) as last_seen')
                ->groupBy('sub_institute_id', 'profile_id', 'method', 'route', 'action', 'mode')
                ->orderByDesc('hits')->limit($limit)->get();

            $roleNames = $db->table('tbluserprofilemaster')->whereIn('id', $rows->pluck('profile_id')->unique()->all())->pluck('name', 'id');

            $detail[$row['rule']] = $rows->map(fn ($r) => [
                'organisation' => (int) $r->sub_institute_id,
                'role' => (int) $r->profile_id . ' ' . ($roleNames[$r->profile_id] ?? '?'),
                'request' => $r->method . ' /' . $r->route,
                'needs' => str_replace('|', ' or ', (string) $r->action),
                'mode' => $r->mode,
                'hits' => (int) $r->hits,
                'last_seen' => (string) $r->last_seen,
            ])->all();
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'from' => $from, 'days' => $days, 'global_mode' => MenuRightsEnforcement::globalMode(), 'summary' => $summary, 'detail' => $detail,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info(sprintf('Menu-rights shadow log, %s to %s (%d days). Global mode in this environment: %s.', $from, now()->toDateString(), $days, MenuRightsEnforcement::globalMode()));

        if ($summary === []) {
            $this->line('Nothing in the log for this window. Either no rule is configured, or no write on a ruled path was made yet.');

            return self::SUCCESS;
        }

        $this->table(
            ['Rule', 'Mode here', 'Writes evaluated', 'Days', 'Would refuse', 'Roles', 'Refused (enforce)', 'Verdict'],
            array_map(fn ($r) => [$r['rule'], $r['mode_here'], $r['evaluated_writes'], $r['days_with_data'], $r['would_refuse'], $r['would_refuse_roles'], $r['refused_in_enforce'], $r['verdict']], $summary),
        );

        foreach ($detail as $rule => $rows) {
            $this->newLine();
            $this->line("<options=bold>{$rule}</>: who would be refused (most first, up to {$limit} rows)");
            $this->table(['Org', 'Role', 'Request', 'Needs', 'Mode', 'Hits', 'Last seen'], array_map(fn ($r) => array_values($r), $rows));
        }

        return self::SUCCESS;
    }

    private function verdict(int $evaluated, int $daysWithData, int $wouldRefuse, int $refusedInEnforce, int $window): string
    {
        if ($refusedInEnforce > 0) {
            return 'enforced: ' . $refusedInEnforce . ' refused, check each is intended';
        }

        if ($evaluated === 0) {
            return 'no data (nothing evaluated)';
        }

        if ($wouldRefuse > 0) {
            return 'review: would refuse ' . $wouldRefuse;
        }

        return $daysWithData >= min($window, 10) ? 'clean: ready to enforce' : 'clean so far (' . $daysWithData . ' days of data)';
    }
}
