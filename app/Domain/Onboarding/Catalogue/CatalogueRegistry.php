<?php

namespace App\Domain\Onboarding\Catalogue;

use LogicException;

/**
 * Every journey, every step, found by key: the one catalogue the engine reads.
 *
 * `default()` loads one file per module from `Catalogue/Journeys/<Module>.php` (each has `public static function journey(): Journey`). A module whose file is not
 * written yet is skipped, so the engine works, and is tested, before every journey exists. `using()` installs a fixture catalogue for a test; `reset()` puts the
 * real one back and is called from a test's tearDown.
 *
 * What it refuses at the moment it is built (so a mistake fails the first test that loads the catalogue, never a person's screen): a step key used twice, a step
 * that comes `after` a key nobody defines, and prerequisites that run in a circle (every step in the circle would wait for ever).
 */
final class CatalogueRegistry
{
    /** The seven module slugs of the decentralised strip, then the central-only `platform` journey. This is also the order journeys are shown in. */
    public const MODULES = ['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm', 'platform'];

    private static ?self $default = null;

    private static ?self $override = null;

    /** @var list<Journey> */
    private array $journeys;

    /** @var array<string, Step> */
    private array $steps = [];

    /** @param list<Journey> $journeys */
    private function __construct(array $journeys)
    {
        $byModule = [];

        foreach ($journeys as $journey) {
            if (isset($byModule[$journey->module])) {
                throw new LogicException("Catalogue: the journey '{$journey->module}' is defined twice.");
            }
            $byModule[$journey->module] = $journey;
        }

        $ordered = [];
        foreach (self::MODULES as $module) {
            if (isset($byModule[$module])) {
                $ordered[] = $byModule[$module];
            }
        }
        $this->journeys = $ordered;

        foreach ($this->journeys as $journey) {
            foreach ($journey->steps as $step) {
                if (isset($this->steps[$step->key])) {
                    throw new LogicException("Catalogue: the step '{$step->key}' is defined twice.");
                }
                $this->steps[$step->key] = $step;
            }
        }

        $this->checkPrerequisites();
    }

    /** The real catalogue: the journey files that exist. */
    public static function default(): self
    {
        if (self::$default !== null) {
            return self::$default;
        }

        $journeys = [];

        foreach (self::MODULES as $module) {
            $class = __NAMESPACE__ . '\\Journeys\\' . ucfirst($module);

            if (class_exists($class) && method_exists($class, 'journey')) {
                $journeys[] = $class::journey();
            }
        }

        return self::$default = new self($journeys);
    }

    /**
     * A fixture catalogue for a test, installed for the whole process until `reset()`.
     *
     * @param  list<Journey>  $journeys
     */
    public static function using(array $journeys): self
    {
        return self::$override = new self(array_values($journeys));
    }

    /** What the engine reads: the fixture a test installed, else the real catalogue. */
    public static function current(): self
    {
        return self::$override ?? self::default();
    }

    /** Back to the real catalogue (and forget the one built from the files, so a test that wrote a file sees it). */
    public static function reset(): void
    {
        self::$override = null;
        self::$default = null;
    }

    /** @return list<Journey> in the order journeys are shown */
    public function journeys(): array
    {
        return $this->journeys;
    }

    public function journey(string $module): ?Journey
    {
        foreach ($this->journeys as $journey) {
            if ($journey->module === $module) {
                return $journey;
            }
        }

        return null;
    }

    public function step(string $key): ?Step
    {
        return $this->steps[$key] ?? null;
    }

    /** @return array<string, Step> every step, by key */
    public function steps(): array
    {
        return $this->steps;
    }

    /** @return list<string> every distinct gate link, for the one query that resolves them all */
    public function gateLinks(): array
    {
        return array_values(array_unique(array_map(fn (Step $step) => $step->gate->link, $this->steps)));
    }

    private function checkPrerequisites(): void
    {
        foreach ($this->steps as $step) {
            foreach ($step->after as $prerequisite) {
                if (! isset($this->steps[$prerequisite])) {
                    throw new LogicException("Catalogue: step '{$step->key}' comes after '{$prerequisite}', which no journey defines.");
                }
            }
        }

        $state = [];   // key => 1 (on the path) | 2 (cleared)
        $walk = function (string $key, array $path) use (&$walk, &$state): void {
            if (($state[$key] ?? 0) === 2) {
                return;
            }
            if (($state[$key] ?? 0) === 1) {
                throw new LogicException('Catalogue: prerequisites run in a circle: ' . implode(' -> ', [...$path, $key]) . '.');
            }

            $state[$key] = 1;
            foreach ($this->steps[$key]->after as $prerequisite) {
                $walk($prerequisite, [...$path, $key]);
            }
            $state[$key] = 2;
        };

        foreach (array_keys($this->steps) as $key) {
            $walk($key, []);
        }
    }
}
