<?php

namespace App\Console\Commands;

use App\Domain\Social\SocialPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PublishDueSocialPosts extends Command
{
    protected $signature = 'social:publish-due';

    protected $description = 'Publishes approved social posts whose time has come, and recovers interrupted ones.';

    public function handle(SocialPublisher $publisher): int
    {
        if (! Schema::hasTable('g2g_social_posts')) {
            $this->line('Social publishing tables are not migrated yet; nothing to do.');

            return self::SUCCESS;
        }
        $result = $publisher->publishDue();
        $this->line("Published {$result['published']}, recovered {$result['recovered']}.");

        return self::SUCCESS;
    }
}
