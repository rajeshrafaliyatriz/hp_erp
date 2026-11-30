<?php

namespace App\Console\Commands;

use App\Services\Group\GroupDelegates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * GRANT, REVOKE AND LIST THE PEOPLE WHO MAY ENTER THE BRANCHES OF A PARENT INSTITUTE.
 *
 *   php artisan group:admin list
 *   php artisan group:admin grant  --email=owner@example.com --parent=7001 --by=28
 *   php artisan group:admin revoke --email=owner@example.com --by=28
 *
 * Add --database=live to act on the live database.
 *
 * Modelled on `platform:owner`, for the same reasons: a permission that is one row a human deliberately created, never inferred from the Administrator profile
 * (every tenant has several administrators; "may impersonate every branch" must not be a side effect of that role) and never settable from a request body.
 *
 * A grant is only worth anything to a user who LIVES in the parent it names: GroupAccess::resolve() checks that on every call. This command refuses to create
 * one that could never work, so a typo cannot leave a dormant grant that starts to work the day somebody is moved.
 */
class GroupAdminCommand extends Command
{
    protected $signature = 'group:admin
                            {action : list, grant or revoke}
                            {--email= : The account to grant or revoke}
                            {--parent= : The parent institute (sub_institute_id) the grant covers}
                            {--by= : The user id of the person making the change}
                            {--note= : Why, for the record}
                            {--database= : Connection to act on (default: the app default)}';

    protected $description = 'Manage who may enter the branches of a parent institute';

    public function handle(): int
    {
        if ($connection = $this->option('database')) {
            DB::setDefaultConnection($connection);
        }

        $this->line('database: ' . DB::getDefaultConnection());

        return match ($this->argument('action')) {
            'list' => $this->listGrants(),
            'grant' => $this->grant(),
            'revoke' => $this->revoke(),
            default => $this->fail('Unknown action. Use list, grant or revoke.'),
        };
    }

    private function listGrants(): int
    {
        $rows = DB::table('group_admins as g')
            ->leftJoin('tbluser as u', 'u.id', '=', 'g.user_id')
            ->leftJoin('school_setup as s', 's.id', '=', 'g.parent_sub_institute_id')
            ->orderBy('g.id')
            ->get(['g.user_id', 'u.email', 'u.sub_institute_id as lives_in', 'g.parent_sub_institute_id', 's.SchoolName', 'g.granted_at', 'g.revoked_at', 'g.note']);

        if ($rows->isEmpty()) {
            $this->warn('Nobody can enter a branch. Grant somebody first.');

            return self::SUCCESS;
        }

        $this->table(
            ['user', 'email', 'lives in', 'parent', 'parent name', 'granted', 'revoked', 'note'],
            $rows->map(fn ($r) => [
                $r->user_id,
                $r->email ?? '(user no longer exists)',
                $r->lives_in ?? '-',
                $r->parent_sub_institute_id,
                $r->SchoolName ?? '(parent no longer exists)',
                $r->granted_at ?? '-',
                $r->revoked_at ?? 'active',
                $r->note ?? '-',
            ])->all()
        );

        return self::SUCCESS;
    }

    private function grant(): int
    {
        $user = $this->resolveUser();
        $parentId = (int) $this->option('parent');

        if (! $user) {
            return self::FAILURE;
        }

        $parent = $parentId > 0 ? DB::table('school_setup')->where('id', $parentId)->whereNull('deleted_at')->first() : null;

        if (! $parent) {
            $this->error('--parent must be the id of a live institute.');

            return self::FAILURE;
        }
        if (! empty($parent->parent_sub_institute_id)) {
            $this->error("Institute {$parentId} is itself a branch of {$parent->parent_sub_institute_id}; only a top-level institute can be a group parent.");

            return self::FAILURE;
        }
        if ((int) $user->sub_institute_id !== $parentId) {
            $this->error(sprintf('%s (#%d) lives in institute %s, not in %d. A grant only works for somebody who lives in the parent it names; create the account there first.', $user->email, $user->id, $user->sub_institute_id, $parentId));

            return self::FAILURE;
        }

        $existing = DB::table('group_admins')->where('user_id', $user->id)->where('parent_sub_institute_id', $parentId)->first();

        if ($existing && $existing->revoked_at === null) {
            $this->info(sprintf('%s (#%d) already enters the branches of %d. Nothing to do.', $user->email, $user->id, $parentId));

            return self::SUCCESS;
        }

        $payload = [
            'granted_by' => $this->grantedBy(),
            'granted_at' => now(),
            'revoked_by' => null,
            'revoked_at' => null,
            'note' => $this->option('note'),
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('group_admins')->where('id', $existing->id)->update($payload);
            $this->info(sprintf('Re-granted: %s (#%d) can enter the branches of %d again.', $user->email, $user->id, $parentId));

            return self::SUCCESS;
        }

        DB::table('group_admins')->insert($payload + ['user_id' => (int) $user->id, 'parent_sub_institute_id' => $parentId, 'created_at' => now()]);
        $this->info(sprintf('Granted: %s (#%d) can now enter the branches of %d.', $user->email, $user->id, $parentId));

        return self::SUCCESS;
    }

    private function revoke(): int
    {
        $user = $this->resolveUser();

        if (! $user) {
            return self::FAILURE;
        }

        $query = DB::table('group_admins')->where('user_id', $user->id)->whereNull('revoked_at');

        if ($this->option('parent')) {
            $query->where('parent_sub_institute_id', (int) $this->option('parent'));
        }

        $updated = $query->update(['revoked_by' => $this->grantedBy(), 'revoked_at' => now(), 'updated_at' => now()]);

        // The row stays ("who could enter, and until when" is a question asked after the fact); every live entry into a branch ends now.
        $tokens = GroupDelegates::revokeFor((int) $user->id, null, true);

        if ($updated === 0) {
            $this->warn(sprintf('%s (#%d) held no active grant. %d delegate token(s) removed anyway.', $user->email, $user->id, $tokens));

            return self::SUCCESS;
        }

        $this->info(sprintf('Revoked: %s (#%d) can no longer enter a branch; %d live delegate token(s) deleted.', $user->email, $user->id, $tokens));

        return self::SUCCESS;
    }

    private function resolveUser(): ?object
    {
        $email = trim((string) $this->option('email'));

        if ($email === '') {
            $this->error('--email is required.');

            return null;
        }

        $user = DB::table('tbluser')->where('email', $email)->whereNull('deleted_at')->first(['id', 'email', 'sub_institute_id', 'status']);

        if (! $user) {
            $this->error("No active account has the email {$email}.");

            return null;
        }

        return $user;
    }

    private function grantedBy(): ?int
    {
        $by = (int) $this->option('by');

        return $by > 0 ? $by : null;
    }
}
