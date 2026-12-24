<?php

namespace App\Domain\MasterSetup\Registry;

/**
 * The areas of Master Setup, read from `config/master_setup.php`.
 *
 * WHOLE OR ABSENT: `visible()` returns only the areas whose every reader exists. An area that is declared but unfinished is listed by `incomplete()` (the checklist and the tests read
 * that) and shown to nobody, so there is no half-built row, no inert control and no setting that is stored and never read.
 */
final class AreaRegistry
{
    /** @var array<string, Area>|null */
    private ?array $areas = null;

    /** @return array<string, Area> every declared area, finished or not, keyed by area key */
    public function all(): array
    {
        if ($this->areas !== null) {
            return $this->areas;
        }

        $this->areas = [];
        foreach ((array) config('master_setup.areas', []) as $class) {
            $area = app($class);
            if ($area instanceof Area) {
                $this->areas[$area->key()] = $area;
            }
        }

        return $this->areas;
    }

    /** @return array<string, Area> only the finished areas */
    public function visible(): array
    {
        return array_filter($this->all(), static fn (Area $area): bool => $area->missingReaders() === []);
    }

    /** @return array<string, list<string>> unfinished areas and what each still lacks */
    public function incomplete(): array
    {
        $out = [];
        foreach ($this->all() as $key => $area) {
            $missing = $area->missingReaders();
            if ($missing !== []) {
                $out[$key] = $missing;
            }
        }

        return $out;
    }

    /** A finished area by key, or null (unknown, or not finished: the API answers 404 for both). */
    public function find(string $key): ?Area
    {
        return $this->visible()[$key] ?? null;
    }

    /** @return array<string, Area> */
    public function forModule(string $module): array
    {
        return array_filter($this->visible(), static fn (Area $area): bool => $area->module() === $module);
    }
}
