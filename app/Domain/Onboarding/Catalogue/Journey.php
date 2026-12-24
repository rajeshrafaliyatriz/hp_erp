<?php

namespace App\Domain\Onboarding\Catalogue;

use InvalidArgumentException;

/**
 * One module's path: the steps a person works through, in the order they would do them (CONTRACT.md section 1). `module` is one of the seven module slugs or
 * `platform`; every step key starts with `<module>.`.
 */
final readonly class Journey
{
    /** @var list<Step> */
    public array $steps;

    /** @param list<Step> $steps */
    public function __construct(
        public string $module,
        public string $title,
        public string $blurb,
        array $steps,
    ) {
        if (! in_array($module, CatalogueRegistry::MODULES, true)) {
            throw new InvalidArgumentException("'{$module}' is not a journey module (" . implode(', ', CatalogueRegistry::MODULES) . ').');
        }

        $seen = [];
        foreach ($steps as $step) {
            if (! $step instanceof Step) {
                throw new InvalidArgumentException("Journey {$module}: every step must be a " . Step::class . '.');
            }
            if ($step->module() !== $module) {
                throw new InvalidArgumentException("Journey {$module}: step '{$step->key}' belongs to another module.");
            }
            if (isset($seen[$step->key])) {
                throw new InvalidArgumentException("Journey {$module}: step '{$step->key}' is declared twice.");
            }
            $seen[$step->key] = true;
        }

        $this->steps = array_values($steps);
    }
}
