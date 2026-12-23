<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use Throwable;

/**
 * The G2G modules an automation could be built for, read live from the application's own routes: a module is the first
 * URL segment after `api/` of a route that points at a controller (competency, lms, crm, hrms, ...). Nothing is typed in.
 * For each one it says how many routes it has and which agents it already has, so "no agents yet" is visible before anyone
 * chooses. Read-only.
 *
 * `analyzer()` is the shared ModuleAnalyzer wired to G2G: the routes it studies and the agents it reports come from here.
 */
final class G2gModuleCatalogue
{
    /** URL segments that are the platform itself, not a business module someone would automate. */
    private const NOT_MODULES = [
        'ai', 'v1', 'platform', 'account', 'settings', 'audit', 'agentic', 'agent', 'dashboard', 'templates', 'gamma-api',
        'signals', 'custom-module', 'report-builder', 'reports',
    ];

    private const MIN_ROUTES = 3;

    /**
     * The business modules worth offering first (the list has 85 URL segments, many of them small helpers such as auth or
     * geo). Only those that really exist as routes appear; everything else is still listed after them.
     */
    private const FEATURED = [
        'competency', 'hrms', 'leave', 'attendance', 'expenses', 'performance', 'onboarding', 'offboarding', 'mobility',
        'talent', 'job-postings', 'job-applications', 'interview-schedules', 'task-management', 'documents',
        'departments-management', 'employees-management', 'lms', 'crm', 'gtm', 'skills', 'jobrole',
    ];

    public function __construct(private readonly CentralAgentRegistry $registry)
    {
    }

    /**
     * @return array<int, array{module:string, label:string, featured:bool, routes:int, agents:array<int, array{agent_key:string, name:string}>, has_agents:bool}>
     */
    public function modules(int $subInstituteId): array
    {
        $counts = $this->routeCounts();
        $agentsBy = $this->agentsByModule($subInstituteId);

        $out = [];
        foreach ($counts as $module => $n) {
            if ($n < self::MIN_ROUTES || in_array($module, self::NOT_MODULES, true)) {
                continue;
            }
            $agents = $agentsBy[$module] ?? [];
            $out[] = [
                'module' => $module,
                'label' => ucwords(str_replace(['_', '-'], ' ', $module)),
                'featured' => in_array($module, self::FEATURED, true),
                'routes' => $n,
                'agents' => $agents,
                'has_agents' => $agents !== [],
            ];
        }
        // Featured first, then modules with no agents yet (that is where an automation helps), then by name.
        usort($out, static fn ($a, $b) => [! $a['featured'], $a['has_agents'], $a['label']] <=> [! $b['featured'], $b['has_agents'], $b['label']]);

        return $out;
    }

    /** True when the module is one of the catalogue's (so a made-up name cannot be analysed). */
    public function exists(string $module, int $subInstituteId): bool
    {
        foreach ($this->modules($subInstituteId) as $m) {
            if ($m['module'] === $module) {
                return true;
            }
        }

        return false;
    }

    public function analyzer(int $subInstituteId): ModuleAnalyzer
    {
        $by = $this->agentsByModule($subInstituteId, true);

        return new ModuleAnalyzer(null, null, null, static fn (string $module): array => $by[$module] ?? []);
    }

    /** @return array<string, int> */
    private function routeCounts(): array
    {
        $seen = [];
        try {
            foreach (app('router')->getRoutes() as $r) {
                if ($r->getActionName() === 'Closure') {
                    continue;
                }
                $parts = explode('/', $r->uri());
                $seg = ($parts[0] === 'api') ? ($parts[1] ?? '') : $parts[0];
                if (preg_match('/^[a-z][a-z0-9_\-]{2,40}$/', $seg) === 1) {
                    $seen[$seg] = ($seen[$seg] ?? 0) + 1;
                }
            }
        } catch (Throwable) {
        }
        ksort($seen);

        return $seen;
    }

    /**
     * Agents grouped by the module they belong to. An agent's own `module` and `domain` are different vocabularies from
     * the URL segments (the content agent says "lms", the CRM agents say "crm_organizations"), so both are matched
     * against the segment, and a `crm_xxx` module counts for `crm`.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function agentsByModule(int $subInstituteId, bool $detailed = false): array
    {
        $by = [];
        foreach ($this->registry->all($subInstituteId) as $d) {
            if ($d->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }
            $row = $detailed
                ? ['agent_key' => $d->key, 'name' => $d->name, 'purpose' => $d->purpose, 'capabilities' => $d->capabilities, 'keywords' => $d->keywords, 'produces' => $d->produces, 'source' => $d->source]
                : ['agent_key' => $d->key, 'name' => $d->name];
            foreach (array_unique([strtolower($d->module), strtolower($d->domain), strtolower(explode('_', $d->module)[0])]) as $m) {
                $by[$m][$d->key] = $row;
            }
        }

        return array_map('array_values', $by);
    }
}
