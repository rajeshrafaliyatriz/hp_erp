<?php

namespace App\Console\Commands;

use App\Domain\Social\SocialPublisher;
use App\Services\Platform\SchedulerGuards;
use Illuminate\Console\Command;

class PublishDueSocialPosts extends Command
{
    protected $signature = 'social:publish-due';

    protected $description = 'Publishes approved social posts whose time has come, and recovers interrupted ones.';

    public function handle(SocialPublisher $publisher): int
    {
        // The table check asks information_schema directly (as the agent's clock does): on the live host Schema::hasTable() answered "no" for a table that exists, so this job printed
        // "not migrated" every minute and published nothing. A check that cannot be made fails the job (it is then visible in the run ledger) instead of silently doing nothing.
        $there = SchedulerGuards::tableExists('g2g_social_posts');
        if ($there === null) {
            $this->error('The database could not be asked, so nothing was done.');

            return self::FAILURE;
        }
        if ($there === false) {
            $this->line('Social publishing tables are not migrated yet; nothing to do.');

            return self::SUCCESS;
        }
        $result = $publisher->publishDue();
        $this->line("Published {$result['published']}, recovered {$result['recovered']}.");

        return self::SUCCESS;
    }
}
