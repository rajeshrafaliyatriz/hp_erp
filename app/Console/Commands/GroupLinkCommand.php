<?php

namespace App\Console\Commands;

use App\Services\Group\GroupAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LINK AN EXISTING INSTITUTE UNDER A PARENT, OR TAKE IT OUT AGAIN.
 *
 *   php artisan group:link list
 *   php artisan group:link link   --child=12 --parent=11
 *   php artisan group:link unlink --child=12
 *
 * Add --database=live to act on the live database.
 *
 * Depth is two (GroupAccess::attach enforces it): the parent must be top-level and the child must not itself have branches. Unlinking also deletes every
 * delegate token that could enter the branch. New institutes can be created straight under a parent instead (POST /api/platform/organizations with
 * `parent_sub_institute_id`); this command is for the ones that already exist.
 */
class GroupLinkCommand extends Command
{
    protected $signature = 'group:link
                            {action : list, link or unlink}
                            {--child= : The institute (sub_institute_id) that becomes / stops being a branch}
                            {--parent= : The parent institute (sub_institute_id)}
                            {--database= : Connection to act on (default: the app default)}';

    protected $description = 'Link an institute under a parent institute, or unlink it';

    public function handle(): int
    {
        if ($connection = $this->option('database')) {
            DB::setDefaultConnection($connection);
        }

        $this->line('database: ' . DB::getDefaultConnection());

        return match ($this->argument('action')) {
            'list' => $this->listTree(),
            'link' => $this->link(),
            'unlink' => $this->unlink(),
            default => $this->fail('Unknown action. Use list, link or unlink.'),
        };
    }

    private function listTree(): int
    {
        $parents = DB::table('school_setup')->whereNull('deleted_at')->whereIn('id', DB::table('school_setup')->whereNotNull('parent_sub_institute_id')->whereNull('deleted_at')->select('parent_sub_institute_id'))->orderBy('id')->get(['id', 'SchoolName']);

        if ($parents->isEmpty()) {
            $this->warn('No institute has branches yet.');

            return self::SUCCESS;
        }

        foreach ($parents as $parent) {
            $this->line("{$parent->id}  {$parent->SchoolName}");

            foreach (GroupAccess::children((int) $parent->id) as $child) {
                $this->line("    └ {$child->id}  {$child->SchoolName}");
            }
        }

        return self::SUCCESS;
    }

    private function link(): int
    {
        try {
            GroupAccess::attach((int) $this->option('child'), (int) $this->option('parent'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Institute %d is now a branch of %d.', (int) $this->option('child'), (int) $this->option('parent')));

        return self::SUCCESS;
    }

    private function unlink(): int
    {
        $child = (int) $this->option('child');
        $row = DB::table('school_setup')->where('id', $child)->first(['id', 'parent_sub_institute_id']);

        if (! $row || empty($row->parent_sub_institute_id)) {
            $this->warn("Institute {$child} is not a branch. Nothing changed.");

            return self::SUCCESS;
        }

        $tokens = GroupAccess::detach($child);
        $this->info("Institute {$child} is no longer a branch; {$tokens} delegate token(s) deleted.");

        return self::SUCCESS;
    }
}
