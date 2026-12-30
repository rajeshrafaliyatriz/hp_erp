<?php

namespace App\Console\Commands;

use App\Domain\AI\Improvement\ImprovementEngine;
use App\Domain\AI\Improvement\ImprovementStore;
use App\Services\Ai\Improvement\G2gModelCaller;
use Illuminate\Console\Command;
use Throwable;

/** Test every agent that has cases, ask for a better version where it fails, and test that. A person approves. */
class AiImproveCommand extends Command
{
    protected $signature = 'ai:improve {--seconds=600 : time for one agent}';

    protected $description = 'Run the agent improvement loop up to approval';

    public function handle(): int
    {
        $store = new ImprovementStore((string) config('ai.improvement.directory'));
        $targets = [];
        foreach ((array) config('ai.improvement.targets') as $class) {
            $target = app($class);
            $targets[$target->key()] = $target;
        }
        foreach ((array) config('ai.improvement.products') as $product) {
            foreach ($store->institutes($product) as $institute) {
                $engine = new ImprovementEngine($store, new G2gModelCaller(), $targets, $product, $institute, 0);
                foreach ($engine->agents() as $agent) {
                    try {
                        $stage = $engine->cycle($agent['key'], (int) $this->option('seconds'))['stage'];
                        $this->line("{$product} {$institute} {$agent['key']}: {$stage}");
                    } catch (Throwable $e) {
                        $this->warn("{$product} {$institute} {$agent['key']}: {$e->getMessage()}");
                    }
                }
            }
        }

        return self::SUCCESS;
    }
}
