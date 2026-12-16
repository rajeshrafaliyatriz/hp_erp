<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Library\GroupRepository;
use App\Domain\Process\Library\ProcessQuery;
use App\Domain\Process\Library\TemplateLibrary;
use App\Domain\Process\Library\Wording;
use App\Domain\Process\Scope\ScopeCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `GET /catalog`: everything the create sheet and the hub's "Where" column need, in ONE call (Docs/platform-services/process-builder/CONTRACT.md section 5).
 *
 * The places are read from the menu as it is now (ScopeCatalog), each with what THIS person may do there (`can`) instead of being hidden when they may not: a screen that
 * hides what it will not let you do leaves you wondering where it went. The counts beside each place are the ones the person can see.
 */
class CatalogController extends ProcessBuilderController
{
    public function __construct(
        private readonly ProcessScopeAuthority $authority,
        private readonly ProcessQuery $query,
        private readonly GroupRepository $groups,
        private readonly TemplateLibrary $templates,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $tenant = $actor->tenantId;
            $catalog = ScopeCatalog::for($tenant);
            $counts = $this->query->counts($actor);

            $modules = array_map(function (array $module) use ($actor, $counts) {
                $module['can'] = $this->authority->verbs($actor, 'module', $module['key']);
                $module['process_count'] = $counts['modules'][$module['key']] ?? 0;
                $module['submodules'] = array_map(fn (array $sub) => $sub + ['process_count' => $counts['submodules'][$sub['key']] ?? 0], $module['submodules']);

                return $module;
            }, $catalog['modules']);

            $departments = array_map(
                fn (array $d) => ['id' => $d['id'], 'name' => $d['name'], 'process_count' => $counts['departments'][$d['id']] ?? 0],
                $catalog['departments']
            );

            return [
                'organization' => ['label' => 'Whole organisation', 'process_count' => $counts['organization'], 'can' => $this->authority->verbs($actor, 'organization')],
                'modules' => $modules,
                'departments' => $departments,
                'department_can' => $this->authority->verbs($actor, 'department'),
                'groups' => $this->groups->all($tenant),
                'templates' => $this->templates->all($tenant),
                'step_types' => $this->stepTypes(),
                'assignee_types' => $this->assigneeTypes(),
                'subject_types' => $this->subjectTypes(),
                'people_hint' => [
                    'active_people' => DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->count(),
                    'roles' => $this->query->roleOptions($tenant),
                ],
            ];
        }, 'Catalog.');
    }

    /** @return list<array<string, mixed>> */
    private function stepTypes(): array
    {
        $out = [];
        foreach (Wording::STEP_TYPES as $key => $type) {
            $out[] = [
                'key' => $key, 'label' => $type['label'], 'human' => $type['human'],
                // Start and End are fixed marks of every process; a sub-process stays readable on an old process but cannot be added.
                'offered' => in_array($key, Wording::OFFERED, true),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function assigneeTypes(): array
    {
        $out = [];
        foreach (Wording::ASSIGNEE_TYPES as $key => $type) {
            $out[] = ['key' => $key, 'label' => $type['label'], 'needs' => $type['needs'], 'department_only' => $type['department_only']];
        }

        return $out;
    }

    /** @return list<array{key: string, label: string}> */
    private function subjectTypes(): array
    {
        $out = [];
        foreach ((array) config('process_builder_templates.subject_types', []) as $key => $label) {
            $out[] = ['key' => (string) $key, 'label' => (string) $label];
        }

        return $out;
    }
}
