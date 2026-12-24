<?php

namespace App\Http\Controllers\Api\MasterSetup;

use App\Domain\MasterSetup\Access\MasterSetupActor;
use App\Domain\MasterSetup\Access\MasterSetupActors;
use App\Domain\MasterSetup\Access\MasterSetupRights;
use App\Domain\MasterSetup\Impact;
use App\Domain\MasterSetup\MasterSetupAudit;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\ScopeLabels;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Platform\PlatformController;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Platform Services > Master Setup API (`routes/master_setup.php`).
 *
 * The CENTRAL page and every MODULE slice call these same endpoints and read the same rows (`?module=` only filters the list), so there is one store, one set of rules and one set of
 * rights. Who is asking comes from the token's owner and nothing the caller typed (`MasterSetupActors`); every query carries that organisation; the route gate is only the door and
 * `MasterSetupRights` asks again for the area. A scope id from another organisation is answered "not found", never "forbidden", so ids cannot be probed.
 */
class MasterSetupController extends PlatformController
{
    public function __construct(
        private readonly AreaRegistry $registry,
        private readonly PolicyStore $store,
        private readonly Resolver $resolver,
        private readonly MasterSetupActors $actors,
        private readonly MasterSetupRights $rights,
        private readonly ScopeLabels $labels,
        private readonly Impact $impact,
        private readonly MasterSetupAudit $audit,
    ) {
    }

    // ── the central list ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** GET /areas?module=hrms : the finished areas this person may open, each with its current setting in words. */
    public function areas(Request $request): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $today = TenantClock::today($actor->orgId);
            $module = trim((string) $request->query('module', ''));

            $rows = [];
            foreach ($this->registry->visible() as $area) {
                if (($module !== '' && $area->module() !== $module) || ! $this->rights->allows($actor, $area, 'view')) {
                    continue;
                }
                $rows[] = $this->summary($actor, $area, $today);
            }

            $hubs = array_values(array_filter(
                (array) config('master_setup.hubs', []),
                static fn (array $hub): bool => $module === '' || $hub['module'] === $module,
            ));

            return $this->success('Master setup.', ['today' => $today, 'areas' => $rows, 'hubs' => $rows === [] ? [] : $hubs]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    // ── one area ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** GET /areas/{key} : everything the screen needs to draw the area: its form, its lists, every level that holds a policy, and whether the module obeys it yet. */
    public function show(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');
            $today = TenantClock::today($actor->orgId);

            $levels = [];
            $orgSeen = false;
            foreach ($this->store->scopesOf($actor->orgId, $area->key(), $today) as $row) {
                $orgSeen = $orgSeen || $row['scope_type'] === Scope::ORGANISATION;
                $levels[] = $this->level($actor->orgId, $area, $row['scope_type'], $row['scope_id'], $row['in_force'], $row['latest'], $today);
            }

            return $this->success($area->title() . '.', $area->describe() + [
                'today' => $today,
                'pickers' => $area->pickers($actor->orgId),
                'presets' => $area->presets(),
                'live' => $area->liveState($actor->orgId, $today),
                'levels' => $levels,
                'has_organisation_policy' => $orgSeen,
                'can_edit' => $this->rights->allows($actor, $area, 'edit'),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** GET /areas/{key}/history?scope_type=&scope_id= : every version of one level, newest first, in words. */
    public function history(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');
            [$type, $id] = $this->scopeFrom($actor, $area, $request->query('scope_type', Scope::ORGANISATION), $request->query('scope_id', ''));

            $versions = $this->store->history($actor->orgId, $area->key(), $type, $id);
            $authors = $this->labels->names($actor->orgId, array_filter(array_map(fn (Version $v) => $v->createdBy, $versions)));

            return $this->success('History.', array_map(fn (Version $v) => $this->versionRow($actor->orgId, $area, $v, $authors), $versions));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** POST /areas/{key}/preview {payload, user_id?, as_of?} : the policy in sentences and what it does to one person, computed by the module's own function. Writes nothing. */
    public function preview(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');

            $payload = $area->normalise($actor->orgId, (array) $request->input('payload', []));
            $today = TenantClock::today($actor->orgId);
            $userId = (int) $request->input('user_id', 0);
            if ($userId > 0 && ! $this->labels->exists($actor->orgId, Scope::EMPLOYEE, (string) $userId)) {
                throw PolicyException::notFound('That person was not found.');
            }
            $asOf = $this->date((string) $request->input('as_of', $today), $today);

            return $this->success('Preview.', [
                'payload' => $payload,
                'sentences' => $area->sentences($actor->orgId, $payload),
                'person' => $area->preview($actor->orgId, $payload, ['user_id' => $userId > 0 ? $userId : null, 'as_of' => $asOf]),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** GET /areas/{key}/impact?scope_type=&scope_id= : how many people saving here would reach, and a few names. */
    public function impact(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');
            [$type, $id] = $this->scopeFrom($actor, $area, $request->query('scope_type', Scope::ORGANISATION), $request->query('scope_id', ''));

            return $this->success('Who this reaches.', $this->impact->of($actor->orgId, $area->key(), $type, $id, TenantClock::today($actor->orgId)) + [
                'applies_to' => $this->labels->label($actor->orgId, $type, $id),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** GET /areas/{key}/resolve?user_id=&as_of= : which policy applies to this person on this date, and why. */
    public function resolve(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');

            $userId = (int) $request->query('user_id', 0);
            if ($userId <= 0 || ! $this->labels->exists($actor->orgId, Scope::EMPLOYEE, (string) $userId)) {
                throw PolicyException::notFound('That person was not found.');
            }
            $today = TenantClock::today($actor->orgId);
            $resolution = $this->resolver->resolve($actor->orgId, $area->key(), $userId, $this->date((string) $request->query('as_of', $today), $today));

            return $this->success('Which policy applies.', $resolution->toArray() + [
                'applies_to' => $resolution->version ? $this->labels->label($actor->orgId, $resolution->version->scopeType, $resolution->version->scopeId) : null,
                'sentences' => $resolution->version?->payload ? $area->sentences($actor->orgId, $resolution->version->payload) : [],
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** POST /areas/{key}/versions {scope_type, scope_id, state, payload, effective_from, note} : save a new version (never changes an old one). */
    public function save(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'edit');

            [$type, $id] = $this->scopeFrom($actor, $area, $request->input('scope_type', Scope::ORGANISATION), $request->input('scope_id', ''));
            $state = (string) $request->input('state', Version::SET);
            $today = TenantClock::today($actor->orgId);
            $from = (string) $request->input('effective_from', '') === '' ? $today : (string) $request->input('effective_from');

            $payload = null;
            if ($state === Version::SET) {
                $payload = $area->normalise($actor->orgId, (array) $request->input('payload', []));
                $area->beforeSave($actor->orgId, $type, $id, $payload, $today);
            }

            $version = DB::transaction(function () use ($actor, $area, $type, $id, $state, $payload, $from, $today, $request) {
                $before = $this->store->inForce($actor->orgId, $area->key(), $type, $id, $from);

                $version = $this->store->append($actor->orgId, $area->key(), $type, $id, $state, $payload, $from, $today, (string) $request->input('note', ''), $actor->userId);

                $this->audit->version(
                    $actor->orgId, $actor->userId, $area, $version, $this->labels->label($actor->orgId, $type, $id),
                    $before?->payload ? $area->sentences($actor->orgId, $before->payload) : [],
                    $payload !== null ? $area->sentences($actor->orgId, $payload) : [],
                );

                return $version;
            });

            return $this->success('Saved.', [
                'version' => $version->toArray(),
                'sentences' => $version->payload ? $area->sentences($actor->orgId, $version->payload) : [],
                'applies_to' => $this->labels->label($actor->orgId, $type, $id),
            ], 201);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    // ── turning an area on and off (areas that have an on / off: leave) ──────────────────────────────────────────────────────────────

    /** GET /areas/{key}/live-preview : what turning it on would do, BEFORE anyone confirms: who is covered, each person's opening balance, and any difference from today's numbers. */
    public function livePreview(Request $request, string $key): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'view');

            $preview = $area->turnOnPreview($actor->orgId, TenantClock::today($actor->orgId));
            if ($preview === null) {
                throw PolicyException::notFound('This has no on / off.');
            }

            return $this->success('Turning it on.', $preview);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /areas/{key}/turn-on {from?, opening?} : the module starts to follow this policy from `from` (today or later). Refused, with the reasons, while the preview says it is not ready.
     * `opening` is how people start, the id of one of the preview's `modes`; anything else, or nothing, is the preview's `default_mode` (never an error). The answer says the one used in `opening_mode`.
     */
    public function turnOn(Request $request, string $key): JsonResponse
    {
        return $this->switchTo($request, $key, true);
    }

    /** POST /areas/{key}/turn-off {from?} : the module goes back to how it worked before. Nothing already decided is changed. */
    public function turnOff(Request $request, string $key): JsonResponse
    {
        return $this->switchTo($request, $key, false);
    }

    private function switchTo(Request $request, string $key, bool $on): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $area = $this->area($key);
            $this->allow($actor, $area, 'edit');

            $today = TenantClock::today($actor->orgId);
            $from = (string) $request->input('from', '') === '' ? $today : $this->date((string) $request->input('from'), '');
            if ($from === '' || $from < $today) {
                throw new PolicyException('retroactive', 'Choose today or a later date.', ['from' => 'Choose today or a later date.']);
            }

            $preview = $area->turnOnPreview($actor->orgId, $today);
            if ($preview === null) {
                throw PolicyException::notFound('This has no on / off.');
            }
            if ($on && ! ($preview['ready'] ?? false)) {
                throw new PolicyException('not_ready', 'This cannot be turned on yet.', ['blockers' => implode(' ', (array) ($preview['blockers'] ?? []))]);
            }

            // How people start: one of the preview's own modes, else its default; an area with no modes has no choice (null).
            $mode = $on ? $this->openingMode($request->input('opening'), $preview) : null;

            DB::transaction(function () use ($actor, $area, $on, $from, $today, $preview, $mode) {
                $on ? $area->turnOn($actor->orgId, $from, $actor->userId, $today, $mode === null ? [] : ['mode' => $mode]) : $area->turnOff($actor->orgId, $from, $actor->userId, $today);
                $this->audit->engine($actor->orgId, $actor->userId, $area, $on, $from, (int) ($preview['people'] ?? 0));
            });

            $data = ['live' => $area->liveState($actor->orgId, $today)];
            if ($on) {
                $data['opening_mode'] = $mode;
            }

            return $this->success($on ? 'Turned on.' : 'Turned off.', $data);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * The way people start that a turn-on uses: what was asked when it is one of the preview's `modes`, else the preview's `default_mode`, else (an area with no choice) null. A wrong value,
     * of any type, is never an error: it is the default.
     *
     * @param  array<string, mixed>  $preview
     */
    private function openingMode(mixed $asked, array $preview): ?string
    {
        $ids = array_map(static fn ($mode): string => (string) ($mode['id'] ?? ''), array_values((array) ($preview['modes'] ?? [])));
        if ($ids === []) {
            return null;
        }
        if (is_string($asked) && in_array($asked, $ids, true)) {
            return $asked;
        }
        $default = (string) ($preview['default_mode'] ?? '');

        return in_array($default, $ids, true) ? $default : null;
    }

    // ── people search for the "who" pickers ────────────────────────────────────────────────────────────────────────────────────────

    /** GET /people?q= : up to 20 people of THIS organisation by name, with their department. Names, never ids, are what a person picks. */
    public function people(Request $request): JsonResponse
    {
        try {
            $actor = $this->actor($request);
            $areas = $this->registry->visible();
            if (! $this->rights->allowsAnyView($actor, $areas)) {
                throw new PolicyException('forbidden', 'You do not have access to this.', [], 403);
            }

            $q = trim((string) $request->query('q', ''));
            $query = DB::table('tbluser as u')->leftJoin('hrms_departments as d', function ($j) {
                $j->on('d.id', '=', 'u.department_id')->on('d.sub_institute_id', '=', 'u.sub_institute_id');
            })->where('u.sub_institute_id', $actor->orgId)->where('u.status', 1)->whereNull('u.deleted_at');

            // Every typed word must be found in the first or the last name ("meera pat" finds Meera Patel). Portable: no CONCAT_WS, which sqlite does not have.
            foreach (array_slice(preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 4) as $word) {
                $like = '%' . addcslashes($word, '%_\\') . '%';
                $query->where(function ($w) use ($like) {
                    $w->where('u.first_name', 'like', $like)->orWhere('u.last_name', 'like', $like);
                });
            }

            return $this->success('People.', $query->orderBy('u.first_name')->limit(20)->get(['u.id', 'u.first_name', 'u.last_name', 'd.department'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name), 'department' => $u->department])->all());
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function actor(Request $request): MasterSetupActor
    {
        $actor = $this->actors->fromRequest($request);
        if ($actor === null) {
            throw new PolicyException('unauthenticated', 'Sign in again to continue.', [], 401);
        }

        return $actor;
    }

    /** A finished area, or "not found" (an unfinished one is the same answer: nobody can open it). */
    private function area(string $key): Area
    {
        $area = $this->registry->find($key);
        if ($area === null) {
            throw PolicyException::notFound('That setting is not available.');
        }

        return $area;
    }

    private function allow(MasterSetupActor $actor, Area $area, string $verb): void
    {
        if (! $this->rights->allows($actor, $area, $verb)) {
            throw new PolicyException('forbidden', $verb === 'view' ? 'You do not have access to this.' : 'You do not have permission to change this.', [], 403);
        }
    }

    /**
     * A level of this area that exists in this organisation, or a refusal. A department, a person or a category from another organisation is "not found", never "forbidden".
     *
     * @return array{0: string, 1: string}
     */
    private function scopeFrom(MasterSetupActor $actor, Area $area, mixed $type, mixed $id): array
    {
        $type = (string) $type;
        if (! Scope::isValid($type) || ! in_array($type, $area->scopes(), true)) {
            throw PolicyException::invalid('This cannot be given to that.');
        }
        $normalised = Scope::normaliseId($type, $id);
        if ($normalised === null) {
            throw PolicyException::invalid('This cannot be given to that.');
        }
        if (! $this->labels->exists($actor->orgId, $type, $normalised)) {
            throw PolicyException::notFound('That was not found.');
        }

        return [$type, $normalised];
    }

    private function date(string $value, string $fallback): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : $fallback;
    }

    /** @return array<string, mixed> one row of the central list */
    private function summary(MasterSetupActor $actor, Area $area, string $today): array
    {
        $org = $actor->orgId;
        $inForce = $this->store->inForce($org, $area->key(), Scope::ORGANISATION, '', $today);
        $latest = $this->store->latest($org, $area->key(), Scope::ORGANISATION, '');
        $current = $inForce !== null && $inForce->isSet() ? $inForce : null;
        $sentences = $current?->payload ? $area->sentences($org, $current->payload) : [];

        $overrides = 0;
        foreach ($this->store->scopesOf($org, $area->key(), $today) as $row) {
            if ($row['scope_type'] !== Scope::ORGANISATION && $row['in_force'] !== null && $row['in_force']->isSet()) {
                $overrides++;
            }
        }

        $authors = $latest?->createdBy ? $this->labels->names($org, [$latest->createdBy]) : [];
        $scheduled = $latest !== null && $latest->effectiveFrom > $today ? $latest->effectiveFrom : null;

        return [
            'key' => $area->key(),
            'module' => $area->module(),
            'title' => $area->title(),
            'purpose' => $area->purpose(),
            'status' => $current === null ? ($scheduled !== null ? 'scheduled' : 'not_set_up') : 'customised',
            'scheduled_from' => $scheduled,
            'live' => $area->liveState($org, $today),
            'headline' => $sentences[0]['short'] ?? null,
            'sentences' => $sentences,
            'more' => max(0, count($sentences) - 1),
            'overrides' => $overrides,
            'changed' => $latest ? ['by' => $latest->createdBy ? ($authors[$latest->createdBy] ?? null) : null, 'at' => $latest->createdAt, 'from' => $latest->effectiveFrom] : null,
            'can_edit' => $this->rights->allows($actor, $area, 'edit'),
        ];
    }

    /** @return array<string, mixed> */
    private function level(int $org, Area $area, string $type, string $id, ?Version $inForce, Version $latest, string $today): array
    {
        $current = $inForce !== null && $inForce->isSet() ? $inForce : null;

        return [
            'scope_type' => $type,
            'scope_id' => $id,
            'applies_to' => $this->labels->label($org, $type, $id),
            'status' => $current !== null ? 'in_force' : ($inForce !== null ? 'ended' : 'scheduled'),
            'in_force' => $current ? $current->toArray() + ['sentences' => $current->payload ? $area->sentences($org, $current->payload) : []] : null,
            'scheduled' => $latest->effectiveFrom > $today ? $latest->toArray() + ['sentences' => $latest->payload ? $area->sentences($org, $latest->payload) : []] : null,
        ];
    }

    /**
     * @param  array<int, string>  $authors
     * @return array<string, mixed>
     */
    private function versionRow(int $org, Area $area, Version $v, array $authors): array
    {
        return $v->toArray() + [
            'by' => $v->createdBy ? ($authors[$v->createdBy] ?? null) : null,
            'sentences' => $v->payload ? $area->sentences($org, $v->payload) : [],
        ];
    }

    protected function handle(Throwable $exception): JsonResponse
    {
        if ($exception instanceof PolicyException) {
            return $this->failure($exception->getMessage(), $exception->status, $exception->fields === [] ? null : $exception->fields);
        }

        // A QueryException IS a RuntimeException, and the platform's handler shows a RuntimeException's message to the caller: that would hand a person the SQL and the table names.
        if ($exception instanceof QueryException) {
            report($exception);

            return $this->failure('The request could not be completed.', 500);
        }

        return parent::handle($exception);
    }
}
