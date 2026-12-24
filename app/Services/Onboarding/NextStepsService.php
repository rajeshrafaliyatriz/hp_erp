<?php

namespace App\Services\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use App\Support\MenuRight;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * WHAT THIS PERSON SHOULD DO FIRST: the dashboard's "What to do next" panel, now a THIN ADAPTER OVER THE ONBOARDING ENGINE.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * ONE ONBOARDING SYSTEM
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * This class used to carry its own copy of the checklist: thirteen steps, each with a hard-coded menu id, hard-coded role names and its own "is it done" query. The
 * onboarding engine (App\Domain\Onboarding, Platform Services > Onboarding) is the one place that decides which steps a person may see and which are done, so the
 * dashboard now ASKS IT:
 *
 *   - which steps exist, their words, their destination and their audience come from the catalogue (`CATALOGUE.md`, "Old dashboard checklist: where each step went");
 *   - whether the person may open the screen, and whether the work is done, is the engine's answer (rights gate, the sidebar's own reachability rule, the proof);
 *   - this class only (1) maps the thirteen OLD keys to catalogue steps, (2) keeps what is stored under those keys (a person's dismissal, in `user_onboarding_status`),
 *     and (3) answers in the SHAPE the panel already reads: `{role, steps: [{key, title, detail, action, link, menu_id}], dismissed}`.
 *
 * A step is returned only while the engine says it is `todo` for this person. A step that is `waiting` for an earlier one, `done`, `skipped` on the setup page, or not
 * visible to them is not returned: nothing is invented here, and nothing about a step the person may not see is ever named.
 *
 * THE ONE RULE THE CATALOGUE CANNOT HOLD: `enable_modules`. It fires only when the signed-in administrator can open NO screen at all (an empty sidebar). Every catalogue step
 * is tied to a screen the person can open, so for exactly that person the engine has nothing to say. It is kept here, measured the way it always was, and is the only step
 * of this class that does not come from the engine.
 *
 * NOT USED, AND WHY (measured earlier, still true): `Onboarding_tour_details` holds 537 authored tour steps, but all 35 of its access links belong to the old Blade
 * application and none matches a row of `tblmenumaster_g2g`; a tour driven off it would highlight nothing. The rows are left alone.
 *
 * KEPT UNCHANGED BECAUSE THEY ARE THE PERSON'S OWN: dismissal. A person who hides a step has dealt with it, whatever the data later says, so it is stored per person
 * under the old key (so earlier dismissals still count) and applies before the engine is asked.
 */
class NextStepsService
{
    /**
     * `/settings/module-configuration` is an application route, not a catalogue entry, which is exactly why `enable_modules` can use it: that step exists because the
     * caller's menu rights are empty, so a destination read from the menu system would be unreachable for the only person who ever sees it.
     */
    private const MODULE_CONFIG_LINK = '/settings/module-configuration';

    /**
     * The thirteen steps of the old checklist, in the order the panel has always shown them, each with the catalogue step it became (`CATALOGUE.md`). `step` is null for
     * the one that is not a catalogue step. The tests `CatalogueIntegrityTest` and `NextStepsAdapterTest` both read this table, so a key cannot be added or dropped
     * without the catalogue document and the tests being updated with it.
     *
     * `my_learning` is the one whose MEANING changed: the old step showed while a course was still open; `lms.finish_course` is done when the person's first course is
     * FINISHED and waits until they have opened a first lesson. The panel now shows the engine's own title ("Finish your first course") and sentence, so what it says is
     * what the engine measures (decision recorded in Docs/platform-services/onboarding/_evidence/a/PROGRESS-A.md).
     */
    private const STEPS = [
        ['key' => 'enable_modules', 'step' => null],
        ['key' => 'org_profile', 'step' => 'organization.profile'],
        ['key' => 'standard_roles', 'step' => 'organization.roles'],
        ['key' => 'centers', 'step' => 'organization.centers'],
        ['key' => 'departments', 'step' => 'organization.departments'],
        ['key' => 'people', 'step' => 'organization.people'],
        ['key' => 'reporting_line', 'step' => 'organization.reporting_line'],
        ['key' => 'capability_framework', 'step' => 'competency.good_looks_like'],
        ['key' => 'measure_capability', 'step' => 'competency.measure'],
        ['key' => 'readiness', 'step' => 'competency.readiness'],
        ['key' => 'open_roles', 'step' => 'talent.open_role'],
        ['key' => 'my_capability', 'step' => 'competency.my_ratings'],
        ['key' => 'my_learning', 'step' => 'lms.finish_course'],
    ];

    /** The engine. Built here the way the platform controller builds it (it keeps nothing between calls); a test installs a fixture catalogue instead of replacing it. */
    protected function engine(): OnboardingService
    {
        return new OnboardingService();
    }

    /**
     * The outstanding steps for one caller.
     *
     * @return array{role:?string, steps:array<int,array>, dismissed:int}
     */
    public function forUser(int $tenant, int $userId): array
    {
        $profileId = (int) (DB::table('tbluser')->where('id', $userId)->value('user_profile_id') ?? 0);
        $roleKey = RoleKey::forProfileId($profileId);

        // A role nobody can resolve gets no guidance. Guessing would be the substring-matching mistake in a friendlier place.
        if ($roleKey === null) {
            return ['role' => null, 'steps' => [], 'dismissed' => 0];
        }

        $dismissed = DB::table('user_onboarding_status')
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->pluck('feature')
            ->flip();

        $viewer = new Viewer($tenant, $userId, $profileId, $roleKey);
        $todo = $viewer->hasRole() ? $this->todoFromEngine($viewer, $roleKey, $dismissed) : [];

        $steps = [];

        foreach (self::STEPS as $old) {
            if ($dismissed->has($old['key'])) {
                continue;
            }

            if ($old['step'] === null) {
                // The one local rule: see the class comment. It reads the rights table the way it always did.
                if ($roleKey === 'administrator' && $this->openableScreens($profileId, $tenant) === 0) {
                    $steps[] = [
                        'key' => 'enable_modules',
                        'title' => 'Switch on the modules your organisation uses',
                        'detail' => 'Your account can reach no screens yet, so your sidebar is empty. Start here.',
                        'action' => 'Open module configuration',
                        'link' => self::MODULE_CONFIG_LINK,
                        'menu_id' => null,
                    ];
                }

                continue;
            }

            $engineStep = $todo[$old['step']] ?? null;

            if ($engineStep === null) {
                continue;
            }

            // The panel sends a menu-routed step through the sidebar's resolver, so it needs to know the step IS menu-routed. The id is read from the link, never typed.
            $menuId = MenuRight::idForAccessLink((string) $engineStep['action']['link']);

            if ($menuId === null) {
                continue;
            }

            $steps[] = [
                'key' => $old['key'],
                'title' => $engineStep['title'],
                'detail' => self::sentence($engineStep),
                'action' => $engineStep['action']['label'],
                'link' => $engineStep['action']['link'],
                'menu_id' => (int) $menuId,
            ];
        }

        return [
            'role' => $roleKey,
            'steps' => $steps,
            'dismissed' => $dismissed->count(),
        ];
    }

    /**
     * Mark a step done-with, for this user only.
     *
     * `completed_at` is set because from the person's side that is what it is: they have dealt with it, whether by doing the work or by deciding it does not apply to them.
     * The engine is still asked afterwards: a dismissed step that later becomes outstanding again stays hidden, which is the point of dismissing it.
     */
    public function dismiss(int $tenant, int $userId, string $key): bool
    {
        $known = collect(self::STEPS)->pluck('key')->flip();

        // Only keys this service defines. An arbitrary string would let a caller fill the table with rows nothing reads.
        if (!$known->has($key)) {
            return false;
        }

        $existing = DB::table('user_onboarding_status')
            ->where('user_id', $userId)->where('feature', $key)->first(['id']);

        if ($existing) {
            DB::table('user_onboarding_status')->where('id', $existing->id)->update([
                'completed_at' => now(),
                'deleted_at' => null,
                'deleted_by' => null,
                'updated_by' => $userId,
                'updated_at' => now(),
            ]);

            return true;
        }

        DB::table('user_onboarding_status')->insert([
            'user_id' => $userId,
            'feature' => $key,
            'completed_at' => now(),
            'sub_institute_id' => $tenant,
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /** Bring a dismissed step back. */
    public function restore(int $userId, string $key): bool
    {
        return DB::table('user_onboarding_status')
            ->where('user_id', $userId)->where('feature', $key)
            ->update(['deleted_at' => now(), 'deleted_by' => $userId, 'updated_at' => now()]) > 0;
    }

    /**
     * The engine's steps that are still `todo` for this person and that stand for an old key that has not been dismissed: engine step key => the step as the engine presents it.
     *
     * ONE question to the engine for all of them (`OnboardingService::statusesFor`), whichever journeys they sit in: one visibility context for the whole dashboard load instead of
     * one per journey, and proofs read only for the steps asked for (plus what they wait on). Only a step whose audience includes this role is asked for; the engine's gate still
     * decides what the person sees, and a step it does not show is simply not in the answer.
     *
     * @param  \Illuminate\Support\Collection<string, int>  $dismissed
     * @return array<string, array<string, mixed>>
     */
    private function todoFromEngine(Viewer $viewer, string $roleKey, $dismissed): array
    {
        $catalogue = CatalogueRegistry::current();
        $keys = [];

        foreach (self::STEPS as $old) {
            if ($old['step'] === null || $dismissed->has($old['key'])) {
                continue;
            }

            $step = $catalogue->step($old['step']);

            if ($step !== null && $step->isForRole($roleKey)) {
                $keys[$step->key] = true;
            }
        }

        if ($keys === []) {
            return [];
        }

        $todo = [];

        foreach ($this->engine()->statusesFor($viewer, array_keys($keys)) as $key => $step) {
            if ($step['status'] === 'todo') {
                $todo[$key] = $step;
            }
        }

        return $todo;
    }

    /**
     * The sentence under a step's title: what the engine found (when it found something, such as "3 of 9 standard roles" or "Still blank: address"), then why the step
     * matters. Both are the engine's words.
     *
     * @param  array<string, mixed>  $step
     */
    private static function sentence(array $step): string
    {
        $found = trim((string) ($step['detail'] ?? ''));
        $why = trim((string) ($step['why'] ?? ''));

        return $found === '' ? $why : rtrim($found, '.') . '. ' . $why;
    }

    /**
     * How many screens this profile may open, for the one rule that is not a catalogue step.
     *
     * The tenant-stamped row wins where both exist. 89% of rights rows on live carry a NULL sub_institute_id (F-151), so a profile routinely has two rows for the same menu
     * and picking the first one returned is a coin toss, which is how the sidebar came to show different screens on different requests. A row that exists with
     * can_view = 0 is a refusal and is not counted.
     */
    private function openableScreens(int $profileId, int $tenant): int
    {
        if ($profileId <= 0) {
            return 0;
        }

        $collapsed = DB::table('tblgroupwise_rights_g2g')
            ->where('profile_id', $profileId)
            ->get(['menu_id', 'can_view', 'sub_institute_id'])
            ->reduce(function ($carry, $right) use ($tenant) {
                $menuId = (int) $right->menu_id;
                $isExact = (string) $right->sub_institute_id === (string) $tenant;

                if (!array_key_exists($menuId, $carry) || $isExact) {
                    $carry[$menuId] = (int) $right->can_view === 1;
                }

                return $carry;
            }, []);

        return count(array_filter($collapsed));
    }
}
