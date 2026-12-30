<?php

namespace App\Domain\AI\Improvement;

/**
 * A real agent whose instructions can be measured and improved. `basePrompt()` must be the very text the agent sends,
 * and the agent must add the approved rules with ActiveRules, or a measured version would not be what people get.
 */
interface ImprovementTarget
{
    public function key(): string;

    public function product(): string;

    public function label(): string;

    public function basePrompt(): string;

    public function wantsJson(): bool;
}
