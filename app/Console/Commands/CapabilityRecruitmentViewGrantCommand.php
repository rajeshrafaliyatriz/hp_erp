<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsSidebar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * `php artisan capability:grant-recruitment-view --profiles=48,54` (15 Dec 2026): the Recruitment screen for the profiles the owner named.
 *
 * WHY. "Candidate Assessments" (exam templates and invitations for job candidates) moved from the Competency Assessments screen to a tab of Recruitment (menu row, address
 * /module/talent-management/recruitment). The server lets administrator, hr_manager, hr_executive and recruiter use those routes (`profile:admin,hr,recruiter`), but a profile reaches the tab
 * only if its sidebar shows Recruitment. On 14 Dec the HR Executive profile of organisation 6 (id 48) and of organisation 7 (id 54) held Competency Assessments but not Recruitment, on both databases,
 * so they would have lost a tab the server allows them. The owner said (15 Dec): give them the Recruitment view. This command does that, and only that.
 *
 * WHAT IT WRITES. For each NAMED profile, one view-only rights row for Recruitment (can_view = 1, add / edit / delete = 0), stamped with the profile's own organisation, or - where the profile
 * already has a Recruitment row that is simply switched off - that row switched on. Nothing else: no menu row, no other profile, no add / edit / delete right.
 *
 * WHAT IT REFUSES (each is listed, nothing is written for that profile): a profile that does not exist; one whose role the server would answer 403 on every one of these requests (nothing to gain);
 * one that cannot see an ancestor of Recruitment (Talent Management) - the screen would still not show, and giving it the ancestor is a bigger decision; one with an individual DENY on Recruitment
 * (an individual deny always wins, so a grant would do nothing); one for whom the grant would also reveal another screen (--accept-reveals, as in capability:group-sidebar).
 *
 *   php artisan capability:grant-recruitment-view                                  lists the profiles that hold Competency Assessments but not Recruitment (writes nothing)
 *   php artisan capability:grant-recruitment-view --profiles=48,54                 dry run for those profiles (writes nothing)
 *   php artisan capability:grant-recruitment-view --profiles=48,54 --apply         saves a before-image (storage/app/capability-sidebar/), then writes in ONE transaction
 *   php artisan capability:grant-recruitment-view --rollback=<before-image>        removes exactly the rows it added and switches back exactly the rows it switched on
 *
 * Off the dev host the connection must be named (--connection=live), as in the other capability commands.
 */
class CapabilityRecruitmentViewGrantCommand extends Command
{
    public const FORMAT = 'recruitment-view-grant-before-image/1';

    public const RECRUITMENT_LINK = '/module/talent-management/recruitment';

    public const ASSESSMENTS_LINK = '/module/lms/assessments';

    /** The roles the server serves on the candidate-assessment routes (routes/api.php: `profile:admin,hr,recruiter`). */
    public const SERVED_ROLES = ['administrator', 'hr_manager', 'hr_executive', 'recruiter'];

    protected $signature = 'capability:grant-recruitment-view
        {--profiles= : Comma-separated profile ids to give the Recruitment view (without it the command only lists who is missing it)}
        {--apply : Write the rights (default: show what would change)}
        {--rollback= : A before-image file written by an --apply run: remove the rights it added and switch back the ones it switched on}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--accept-reveals : Give the right even where it also shows another screen the profile holds a view right on but could not see before}';

    protected $description = 'Dry run by default: give the named profiles the view-only right on Recruitment (where Candidate Assessments now lives). --apply saves a before-image first; --rollback puts it back.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        $rollback = $this->option('rollback');
        $rollback = is_string($rollback) && $rollback !== '' ? $rollback : null;
        if ($apply && $rollback !== null) {
            $this->error('--apply and --rollback are two different runs: do one, check, then the other.');

            return self::INVALID;
        }
        $profiles = $this->profilesOption();
        if ($profiles === null) {
            $this->error('--profiles must be a comma-separated list of profile ids, for example --profiles=48,54.');

            return self::INVALID;
        }
        if ($apply && $profiles === []) {
            $this->error('--apply needs --profiles: this command gives a right only to the profiles you name.');

            return self::INVALID;
        }
        $db = DB::connection($explicit);
        $schema = Schema::connection($explicit);
        foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster'] as $table) {
            if (! $schema->hasTable($table)) {
                $this->error("This connection has no {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $this->line('capability:grant-recruitment-view - ' . ($rollback !== null ? 'ROLLBACK of ' . $rollback : ($apply ? 'APPLY' : 'DRY RUN (nothing is written)')) . ' on connection ' . ($explicit ?? config('database.default')));

        return $rollback !== null ? $this->undo($db, $rollback) : $this->grant($db, $profiles, $apply);
    }

    /** @return list<int>|null  null when the option is not a list of ids */
    private function profilesOption(): ?array
    {
        $raw = $this->option('profiles');
        if ($raw === null || $raw === '') {
            return [];
        }
        $ids = [];
        foreach (explode(',', (string) $raw) as $part) {
            $part = trim($part);
            if ($part === '' || ! ctype_digit($part) || (int) $part < 1) {
                return null;
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    // ------------------------------------------------------------------ the plan

    /**
     * @param  list<int>  $profileIds
     * @return array{
     *   recruitment: ?int, assessments: ?int, missing: list<string>, lines: list<string>,
     *   inserts: list<array{profile:int, tenant:int, stamp:string}>, updates: list<array{id:int, profile:int}>,
     *   refused: list<array{profile:int, why:string}>, already: list<int>
     * }
     */
    private function plan($db, array $profileIds): array
    {
        $out = ['recruitment' => null, 'assessments' => null, 'missing' => [], 'lines' => [], 'inserts' => [], 'updates' => [], 'refused' => [], 'already' => []];
        $rows = LmsSidebar::rows($db);
        foreach ($rows as $row) {
            if (($row['access_link'] ?? null) === self::RECRUITMENT_LINK) {
                $out['recruitment'] = (int) $row['id'];
            }
            if (($row['access_link'] ?? null) === self::ASSESSMENTS_LINK) {
                $out['assessments'] = (int) $row['id'];
            }
        }
        if ($out['recruitment'] === null) {
            $this->error('There is no menu row for ' . self::RECRUITMENT_LINK . ' on this connection. Nothing was done.');

            return $out;
        }
        $recruitment = $out['recruitment'];
        $ancestors = LmsSidebar::ancestors($rows, $recruitment);

        $rightsOf = [];
        foreach ($db->table('tblgroupwise_rights_g2g')->orderBy('id')->get() as $r) {
            $rightsOf[(int) $r->profile_id][] = (array) $r;
        }
        $profiles = [];
        foreach ($db->table('tbluserprofilemaster')->get() as $p) {
            $profiles[(int) $p->id] = (array) $p;
        }

        // who is missing it: a profile that holds Competency Assessments but not Recruitment (listed so the owner can name them)
        if ($out['assessments'] !== null) {
            foreach ($profiles as $pid => $p) {
                $tenant = (int) ($p['sub_institute_id'] ?? 0);
                $held = LmsSidebar::held($rightsOf[$pid] ?? [], $tenant);
                if (! empty($held[$out['assessments']]) && empty($held[$recruitment])) {
                    $out['missing'][] = sprintf('profile %d "%s" (%s, organisation %s)%s', $pid, (string) ($p['name'] ?? ''), (string) ($p['role_key'] ?? 'no role key'), (string) ($p['sub_institute_id'] ?? '?'), $this->usersNote($db, $pid));
                }
            }
        }

        foreach ($profileIds as $pid) {
            $p = $profiles[$pid] ?? null;
            if ($p === null) {
                $out['refused'][] = ['profile' => $pid, 'why' => 'there is no such profile'];

                continue;
            }
            $label = sprintf('profile %d "%s" (organisation %s)', $pid, (string) ($p['name'] ?? ''), (string) ($p['sub_institute_id'] ?? '?'));
            $tenant = (int) ($p['sub_institute_id'] ?? 0);
            $role = (string) ($p['role_key'] ?? '');
            if (! in_array($role, self::SERVED_ROLES, true)) {
                $out['refused'][] = ['profile' => $pid, 'why' => $label . ': the server answers 403 on every candidate-assessment request for role "' . ($role === '' ? 'none' : $role) . '", so the tab would be empty (allowed: ' . implode(', ', self::SERVED_ROLES) . ')'];

                continue;
            }
            $mine = $rightsOf[$pid] ?? [];
            $byMenu = [];
            foreach ($mine as $r) {
                $byMenu[(int) $r['menu_id']][] = $r;
            }
            $blockedBy = null;
            foreach ($ancestors as $a) {
                $w = LmsSidebar::winner($byMenu[$a] ?? [], $tenant);
                if ($w === null || (int) ($w['can_view'] ?? 0) !== 1) {
                    $blockedBy = $a;

                    break;
                }
            }
            if ($blockedBy !== null) {
                $out['refused'][] = ['profile' => $pid, 'why' => $label . ': it cannot see ' . LmsSidebar::names($rows, [$blockedBy]) . ', which holds Recruitment, so the screen would still not show; granting that as well is a bigger decision'];

                continue;
            }
            $grant = LmsSidebar::viewGrant($byMenu[$recruitment] ?? [], $tenant);
            if ($grant['state'] === 'already') {
                $out['already'][] = $pid;
                $out['lines'][] = $label . ' already holds the view on Recruitment';

                continue;
            }
            if ($grant['state'] === 'override') {
                $out['refused'][] = ['profile' => $pid, 'why' => $label . ': it carries an individual deny on Recruitment, which always wins; a grant would change nothing'];

                continue;
            }
            // would the grant also show something else? (the visible screens under the top ancestor, before and after)
            $top = $ancestors === [] ? $recruitment : (int) end($ancestors);
            $before = LmsSidebar::held($mine, $tenant);
            $after = $before + [$recruitment => true];
            $now = LmsSidebar::visible($rows, $before, $tenant, $top)['nodes'];
            $then = LmsSidebar::visible($rows, $after, $tenant, $top)['nodes'];
            if (empty($then[$recruitment])) {
                // Recruitment is a folder when screens hang under it: it shows only when the profile can see one of them. Today it has none, but the check keeps a later change from making the grant silent.
                $out['refused'][] = ['profile' => $pid, 'why' => $label . ': Recruitment has screens under it that this profile cannot see, so the grant alone would still not show it'];

                continue;
            }
            // The ancestors of Recruitment (Talent Management) come into view because Recruitment does: that is the point of the grant, not a second screen being shown.
            $reveals = array_values(array_diff(array_keys($then), array_keys($now), [$recruitment], $ancestors));
            if ($reveals !== [] && ! $this->option('accept-reveals')) {
                $out['refused'][] = ['profile' => $pid, 'why' => $label . ': the grant would also show ' . LmsSidebar::names($rows, $reveals) . ' (run with --accept-reveals to accept that)'];

                continue;
            }
            if ($grant['state'] === 'update') {
                foreach ($grant['ids'] as $id) {
                    $out['updates'][] = ['id' => $id, 'profile' => $pid];
                }
                $out['lines'][] = $label . ': switch on its existing Recruitment right (row ' . implode(', ', $grant['ids']) . ')' . $this->usersNote($db, $pid);
            } else {
                $out['inserts'][] = ['profile' => $pid, 'tenant' => $tenant, 'stamp' => (string) ($p['sub_institute_id'] ?? '')];
                $out['lines'][] = $label . ': add a view-only right on Recruitment' . $this->usersNote($db, $pid);
            }
        }

        return $out;
    }

    /** " - 1 active user holds it" when the user table can say so; an empty string otherwise. */
    private function usersNote($db, int $profileId): string
    {
        try {
            $n = $db->table('tbluser')->where('user_profile_id', $profileId)->whereNull('deleted_at')->where('status', 1)->count();

            return " - {$n} active user(s) on this profile";
        } catch (\Throwable) {
            return '';
        }
    }

    // ------------------------------------------------------------------ apply

    private function grant($db, array $profiles, bool $apply): int
    {
        $plan = $this->plan($db, $profiles);
        if ($plan['recruitment'] === null) {
            return $apply ? self::FAILURE : self::SUCCESS;
        }

        if ($profiles === []) {
            $this->line('Profiles that hold Competency Assessments but not Recruitment:');
            foreach ($plan['missing'] as $m) {
                $this->line('  ' . $m);
            }
            if ($plan['missing'] === []) {
                $this->line('  none');
            }
            $this->line('Name the ones to change with --profiles=ID,ID. Nothing was written.');

            return self::SUCCESS;
        }

        foreach ($plan['lines'] as $l) {
            $this->line('  ' . $l);
        }
        foreach ($plan['refused'] as $r) {
            $this->line('  REFUSED ' . $r['why']);
        }
        $this->line(sprintf('%d right(s) would be added, %d switched on, %d profile(s) already hold it, %d profile(s) REFUSED.', count($plan['inserts']), count($plan['updates']), count($plan['already']), count($plan['refused'])));
        if ($plan['inserts'] === [] && $plan['updates'] === []) {
            $this->line('Nothing to do.');

            return $plan['refused'] === [] ? self::SUCCESS : self::FAILURE;
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to do it (a before-image is saved first).');

            return $plan['refused'] === [] ? self::SUCCESS : self::FAILURE;   // a refused profile is a problem to fix before --apply, so a dry run says so in its exit code
        }
        if ($plan['refused'] !== []) {
            $this->error('Refusing to apply while a named profile is REFUSED: fix or drop it from --profiles first, so one run does exactly what was asked.');

            return self::FAILURE;
        }

        $path = $this->folder() . '/recruitment-view-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json';
        $image = [
            'format' => self::FORMAT, 'taken_at' => now()->toIso8601String(), 'connection' => $this->option('connection') ?: config('database.default'),
            'recruitment_menu_id' => $plan['recruitment'], 'profiles' => $profiles,
            'rights_updated' => array_map(fn (array $u) => ['id' => $u['id'], 'old' => (array) $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->first()], $plan['updates']),
            'rights_added' => [],
        ];
        if (! $this->save($path, $image)) {
            $this->error("The before-image could not be saved to {$path}, so nothing was changed.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$path} (undo with --rollback={$path})");

        $added = [];
        try {
            $db->transaction(function () use ($db, $plan, &$added): void {
                foreach ($plan['updates'] as $u) {
                    $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', 0)->update(['can_view' => 1]);
                }
                foreach ($plan['inserts'] as $i) {
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile'])->where('menu_id', $plan['recruitment'])->exists()) {
                        continue;
                    }
                    $added[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId([
                        'menu_id' => $plan['recruitment'], 'profile_id' => $i['profile'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
                        'sub_institute_id' => $i['stamp'], 'created_at' => now(),
                    ]);
                }
                // The check that matters, made on the rows as they now are and inside the transaction: every named profile must now SEE Recruitment in its sidebar.
                $rows = LmsSidebar::rows($db);
                $top = ($anc = LmsSidebar::ancestors($rows, (int) $plan['recruitment'])) === [] ? (int) $plan['recruitment'] : (int) end($anc);
                foreach (array_merge(array_column($plan['inserts'], 'profile'), array_column($plan['updates'], 'profile')) as $pid) {
                    $tenant = (int) $db->table('tbluserprofilemaster')->where('id', $pid)->value('sub_institute_id');
                    $held = LmsSidebar::held($db->table('tblgroupwise_rights_g2g')->where('profile_id', $pid)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), $tenant);
                    if (empty(LmsSidebar::visible($rows, $held, $tenant, $top)['nodes'][(int) $plan['recruitment']])) {
                        throw new \RuntimeException("profile {$pid} still does not see Recruitment after the change");
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $image['rights_added'] = $added;
        if (! $this->save($path, $image)) {
            $this->line("WARNING: the changes are made but the new ids could not be written to {$path}: rights " . implode(',', $added));
        }
        $again = $this->plan($db, $profiles);
        $left = count($again['inserts']) + count($again['updates']);
        $this->line($left === 0
            ? sprintf('DONE: %d right(s) added, %d switched on; every named profile now sees Recruitment. Running it again changes nothing.', count($added), count($plan['updates']))
            : "INCOMPLETE: a second look still finds {$left} change(s) to make. See the before-image {$path}.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    // ------------------------------------------------------------------ rollback

    private function undo($db, string $path): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT) {
            $this->error("{$path} is not a before-image written by this command.");

            return self::INVALID;
        }
        $menu = (int) ($image['recruitment_menu_id'] ?? 0);
        $removed = 0;
        $restored = 0;
        $kept = [];
        try {
            $db->transaction(function () use ($db, $image, $menu, &$removed, &$restored, &$kept): void {
                foreach ((array) ($image['rights_added'] ?? []) as $id) {
                    $row = $db->table('tblgroupwise_rights_g2g')->where('id', (int) $id)->first();
                    if ($row === null) {
                        continue;
                    }
                    // only the row this command wrote: Recruitment, view only. A row someone has since given more rights is left alone.
                    if ((int) $row->menu_id === $menu && (int) $row->can_view === 1 && (int) $row->can_add === 0 && (int) $row->can_edit === 0 && (int) $row->can_delete === 0) {
                        $db->table('tblgroupwise_rights_g2g')->where('id', (int) $id)->delete();
                        $removed++;
                    } else {
                        $kept[] = (int) $id;
                    }
                }
                foreach ((array) ($image['rights_updated'] ?? []) as $u) {
                    $old = (array) ($u['old'] ?? []);
                    $changed = $db->table('tblgroupwise_rights_g2g')->where('id', (int) $u['id'])->where('can_view', 1)->update(['can_view' => (int) ($old['can_view'] ?? 0)]);
                    $restored += $changed;
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line(sprintf('DONE: %d right(s) removed, %d switched back off.', $removed, $restored));
        foreach ($kept as $id) {
            $this->line("  NOTE: right {$id} was changed after this command wrote it (it now holds more than the view), so it was left alone.");
        }

        return self::SUCCESS;
    }

    private function folder(): string
    {
        $dir = storage_path('app/capability-sidebar');
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    private function save(string $path, array $image): bool
    {
        return file_put_contents($path, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
    }
}
