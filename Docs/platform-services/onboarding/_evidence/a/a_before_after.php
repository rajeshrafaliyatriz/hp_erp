<?php
/**
 * TRACK A characterisation: the OLD dashboard checklist against the NEW adapter, for the same people. READ-ONLY on the dev database (no write, no migration).
 *
 * usage:  php Docs/platform-services/onboarding/_evidence/a/a_before_after.php [--out=<prefix>] [--quick]
 *
 * OLD = `git show HEAD:app/Services/Onboarding/NextStepsService.php`, loaded under the class name TrackA\Old\OldNextStepsService (so the real old behaviour runs, whatever the
 * working copy of the file says today). NEW = App\Services\Onboarding\NextStepsService as it is in the working copy.
 *
 * For every viewer it prints the old keys and the new keys; for every key that is in one list and not the other it asks the engine (or the old code) WHY, so each difference
 * carries a cause tag. A summary groups the differences by old key and cause. Nothing is hidden: a difference with no explanation is printed as UNEXPLAINED.
 *
 * Viewers: every active person of tenants 1, 3, 6, 14 (first and last person of each profile), tenant 7 and 15 (the tenants that hold the rare roles), the sentinel organisation
 * 'ONB TEST ORG%' people if present, the profile-less roles (role unresolved), and targeted people (an open enrolment, a completed enrolment, a lesson opened, a usable rating).
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use App\Services\Group\GroupDelegates;
use App\Services\Onboarding\NextStepsService;
use App\Support\MenuRight;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$opts = getopt('', ['out::', 'quick', 'control']);
$outPrefix = $opts['out'] ?? (__DIR__ . '/before-after');
$quick = isset($opts['quick']);

// ── the OLD class, from git, under another name ──────────────────────────────────────────────────────────────────────────────────────────────
$root = realpath(__DIR__ . '/../../../../..');
$oldSource = shell_exec('git -C ' . escapeshellarg($root) . ' show HEAD:app/Services/Onboarding/NextStepsService.php');
if (!is_string($oldSource) || strlen($oldSource) < 1000) {
    fwrite(STDERR, "cannot read the old NextStepsService from git\n");
    exit(2);
}
$oldSource = preg_replace('/^<\?php\s*/', '', $oldSource);
$oldSource = str_replace('namespace App\Services\Onboarding;', 'namespace TrackA\Old;', $oldSource);
$oldSource = str_replace('class NextStepsService', 'class OldNextStepsService', $oldSource);
eval($oldSource);

$old = new \TrackA\Old\OldNextStepsService();
// --control puts a second copy of the OLD class in the NEW slot: a run that must show zero differences, which proves the harness itself
$new = isset($opts['control']) ? new \TrackA\Old\OldNextStepsService() : app(NextStepsService::class);

/** old key => engine step key (CATALOGUE.md, "Old dashboard checklist: where each step went"). */
const MAP = [
    'enable_modules' => null,
    'org_profile' => 'organization.profile',
    'standard_roles' => 'organization.roles',
    'centers' => 'organization.centers',
    'departments' => 'organization.departments',
    'people' => 'organization.people',
    'reporting_line' => 'organization.reporting_line',
    'capability_framework' => 'competency.good_looks_like',
    'measure_capability' => 'competency.measure',
    'readiness' => 'competency.readiness',
    'open_roles' => 'talent.open_role',
    'my_capability' => 'competency.my_ratings',
    'my_learning' => 'lms.finish_course',
];

// ── who to ask ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$viewers = [];   // user id => label
$add = function (int $userId, string $why) use (&$viewers): void {
    $viewers[$userId] = isset($viewers[$userId]) ? $viewers[$userId] . ',' . $why : $why;
};

$people = fn () => DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->when(GroupDelegates::markerColumnExists(), fn ($q) => $q->whereNull('group_home_user_id'));

$tenants = $quick ? [1, 3] : [1, 3, 6, 14, 7, 15];
$sentinel = DB::table('school_setup')->where('SchoolName', 'like', 'ONB TEST ORG%')->pluck('id')->map(fn ($id) => (int) $id)->all();

foreach (array_merge($tenants, $sentinel) as $tenant) {
    $profiles = $people()->where('sub_institute_id', $tenant)->distinct()->pluck('user_profile_id');
    foreach ($profiles as $profileId) {
        $ids = $people()->where('sub_institute_id', $tenant)->where('user_profile_id', $profileId)->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            continue;
        }
        $add((int) $ids[0], "t{$tenant}-first");
        if (count($ids) > 1) {
            $add((int) $ids[count($ids) - 1], "t{$tenant}-last");
        }
    }
}

// every other organisation on dev: the first person of each profile (wide coverage of the definition differences: people, departments, profile, roles)
if (!$quick) {
    $core = array_merge($tenants, $sentinel);
    $others = $people()->whereNotIn('sub_institute_id', $core)->where('sub_institute_id', '<', 99000)->groupBy('sub_institute_id', 'user_profile_id')->selectRaw('min(id) as first_id, sub_institute_id')->get();
    foreach ($others as $row) {
        $add((int) $row->first_id, "t{$row->sub_institute_id}-other-first");
    }
}

// people whose role cannot be resolved (tenant 22 on dev): both sides must give nobody anything
foreach ($people()->get(['id', 'user_profile_id']) as $row) {
    if (RoleKey::forProfileId((int) $row->user_profile_id) === null) {
        $add((int) $row->id, 'no-role');
        break;
    }
}

// targeted people: the facts the per-person old keys (my_learning, my_capability) depend on
$targeted = [
    'open-enrolment' => DB::table('lms_course_enroll')->whereNull('deleted_at')->whereIn('status', ['enrolled', 'in-progress'])->groupBy('user_id')->orderBy('user_id')->limit($quick ? 2 : 6)->pluck('user_id'),
    'completed-enrolment' => DB::table('lms_course_enroll')->whereNull('deleted_at')->where('status', 'completed')->groupBy('user_id')->orderBy('user_id')->limit($quick ? 2 : 6)->pluck('user_id'),
    'lesson-opened' => DB::table('lms_content_progress')->groupBy('user_id')->orderBy('user_id')->limit($quick ? 2 : 6)->pluck('user_id'),
    'has-rating' => DB::table('competency_kasba_rating')->groupBy('user_id')->orderBy('user_id')->limit($quick ? 2 : 6)->pluck('user_id'),
    'dismissed-something' => DB::table('user_onboarding_status')->whereNull('deleted_at')->groupBy('user_id')->orderBy('user_id')->limit(4)->pluck('user_id'),
];
foreach ($targeted as $why => $ids) {
    foreach ($ids as $userId) {
        $exists = $people()->where('id', $userId)->exists();
        if ($exists) {
            $add((int) $userId, $why);
        }
    }
}
ksort($viewers);

// ── helpers that look inside the OLD class and ask the ENGINE why ────────────────────────────────────────────────────────────────────────────
$reflect = function (object $object, string $method, array $args = []) {
    $m = new ReflectionMethod($object, $method);
    $m->setAccessible(true);

    return $m->invokeArgs($object, $args);
};
$oldCatalogue = collect($reflect($old, 'catalogue'))->keyBy('key')->all();
$engine = new OnboardingService();
$registry = CatalogueRegistry::current();

/** Why is $oldKey in the OLD list but not the NEW one? */
$whyOnlyOld = function (string $oldKey, Viewer $viewer, int $profileId, int $tenant, int $userId) use ($registry, $engine, $oldCatalogue, $reflect, $old): string {
    $newKey = MAP[$oldKey];
    $role = (string) $viewer->roleKey;
    [, $oldDetail] = ($oldCatalogue[$oldKey]['measure'])($tenant, $userId, count($reflect($old, 'viewableMenus', [$profileId, $tenant])));

    if ($newKey === null) {
        return "enable_modules: local rule differs (old said: {$oldDetail})";
    }
    $step = $registry->step($newKey);
    if (!$step->isForRole($role)) {
        return "ENGINE-AUDIENCE: {$newKey} is for [" . implode(',', $step->audience) . "], not {$role} (old said outstanding: {$oldDetail})";
    }
    try {
        $journey = $engine->journey($viewer, $step->module());
    } catch (OnboardingNotFound) {
        $journey = null;
    }
    $found = null;
    foreach ($journey['steps'] ?? [] as $row) {
        if ($row['key'] === $newKey) {
            $found = $row;
        }
    }
    if ($found === null) {
        $id = (int) (MenuRight::idForAccessLink($step->gate->link) ?? 0);
        $held = $id > 0 ? count(MenuRight::allowed($profileId, $tenant, [$id], $step->gate->right)) > 0 : false;
        $view = $id > 0 ? count(MenuRight::allowed($profileId, $tenant, [$id], 'view')) > 0 : false;

        return "ENGINE-GATE: {$newKey} not visible: needs '{$step->gate->right}' on {$step->gate->link} (right held=" . ($held ? 'yes' : 'NO') . ', view held=' . ($view ? 'yes' : 'no') . ', so ' . ($held ? 'the sidebar chain or the tenant hides it' : 'the right is missing') . ')';
    }
    if ($found['status'] === 'waiting') {
        return "ENGINE-WAITING: {$newKey} waits on " . ($found['waitingOn']['key'] ?? '?') . " (old said outstanding: {$oldDetail})";
    }
    if ($found['status'] === 'done') {
        return "ENGINE-DONE: {$newKey} is done: " . ($found['detail'] ?? 'no detail') . " (old said outstanding: {$oldDetail})";
    }
    if ($found['status'] === 'skipped') {
        return "ENGINE-SKIPPED: {$newKey} was skipped by hand";
    }

    return "UNEXPLAINED: engine says {$newKey} is {$found['status']}";
};

/** Why is $oldKey in the NEW list but not the OLD one? */
$whyOnlyNew = function (string $oldKey, Viewer $viewer, int $profileId, int $tenant, int $userId) use ($oldCatalogue, $reflect, $old): string {
    $row = $oldCatalogue[$oldKey] ?? null;
    if ($row === null) {
        return 'UNEXPLAINED: key is not an old key';
    }
    $role = (string) $viewer->roleKey;
    if (!in_array($role, $row['roles'], true)) {
        return "OLD-AUDIENCE: old roles [" . implode(',', $row['roles']) . "] exclude {$role}";
    }
    $viewable = $reflect($old, 'viewableMenus', [$profileId, $tenant]);
    $menu = $row['menu'] ?? null;
    if ($menu !== null) {
        $links = $reflect($old, 'accessLinks');
        if (!isset($links[$menu])) {
            return "OLD-MENU: old menu id {$menu} has no switched-on row on this host";
        }
        if (!isset($viewable[$menu])) {
            return "OLD-RIGHT: no can_view on old menu id {$menu}";
        }
    }
    [$outstanding, $detail] = ($row['measure'])($tenant, $userId, count($viewable));

    return $outstanding ? 'UNEXPLAINED: old would also show it' : "OLD-MEASURE: old said not outstanding ({$detail})";
};

// ── run ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$lines = [];
$diffRows = [];   // [oldKey, side, cause tag, viewer label]
$timeOld = $timeNew = 0.0;
$perRole = [];
$total = 0;

$emit = function (string $s) use (&$lines): void {
    $lines[] = $s;
    echo $s, "\n";
};

$emit('host: ' . config('database.connections.' . config('database.default') . '.host') . ' db: ' . config('database.connections.' . config('database.default') . '.database') . '  (read-only)');
$emit('old class: git HEAD ' . trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD')) . ':app/Services/Onboarding/NextStepsService.php   new class: working copy ' . NextStepsService::class);
$emit('viewers: ' . count($viewers) . ($quick ? ' (quick)' : '') . '   sentinel orgs found: ' . json_encode($sentinel));
$emit(str_repeat('-', 160));

foreach ($viewers as $userId => $label) {
    $userRow = DB::table('tbluser')->where('id', $userId)->first(['id', 'sub_institute_id', 'user_profile_id']);
    $tenant = (int) $userRow->sub_institute_id;
    $profileId = (int) $userRow->user_profile_id;
    $roleKey = RoleKey::forUserId($userId);
    $viewer = new Viewer($tenant, $userId, $profileId > 0 ? $profileId : null, $profileId > 0 ? $roleKey : null);

    $t = microtime(true);
    $oldResult = $old->forUser($tenant, $userId);
    $timeOld += microtime(true) - $t;

    $t = microtime(true);
    try {
        $newResult = $new->forUser($tenant, $userId);
        $err = null;
    } catch (Throwable $e) {
        $newResult = ['role' => null, 'steps' => [], 'dismissed' => -1];
        $err = get_class($e) . ': ' . $e->getMessage();
    }
    $timeNew += microtime(true) - $t;

    $oldKeys = array_column($oldResult['steps'], 'key');
    $newKeys = array_column($newResult['steps'], 'key');
    $onlyOld = array_values(array_diff($oldKeys, $newKeys));
    $onlyNew = array_values(array_diff($newKeys, $oldKeys));
    $total++;
    $perRole[(string) $roleKey]['viewers'] = ($perRole[(string) $roleKey]['viewers'] ?? 0) + 1;
    $same = $onlyOld === [] && $onlyNew === [] && $oldResult['role'] === $newResult['role'] && $oldResult['dismissed'] === $newResult['dismissed'];
    $perRole[(string) $roleKey]['same'] = ($perRole[(string) $roleKey]['same'] ?? 0) + ($same ? 1 : 0);

    $emit(sprintf('t%-3d u%-5d p%-4d %-18s [%s]', $tenant, $userId, $profileId, $roleKey ?? 'NO-ROLE', $label));
    $emit('    old: ' . ($oldKeys === [] ? '(none)' : implode(', ', $oldKeys)) . '   dismissed=' . $oldResult['dismissed']);
    $emit('    new: ' . ($newKeys === [] ? '(none)' : implode(', ', $newKeys)) . '   dismissed=' . $newResult['dismissed'] . ($err ? "   ERROR {$err}" : ''));
    if ($oldResult['role'] !== $newResult['role']) {
        $emit("    DIFF role: old={$oldResult['role']} new={$newResult['role']}");
        $diffRows[] = ['role', 'role', 'ROLE-DIFF', "u{$userId}"];
    }
    if ($oldResult['dismissed'] !== $newResult['dismissed']) {
        $emit("    DIFF dismissed count: old={$oldResult['dismissed']} new={$newResult['dismissed']}");
        $diffRows[] = ['dismissed', 'count', 'DISMISSED-DIFF', "u{$userId}"];
    }
    foreach ($onlyOld as $key) {
        $why = $whyOnlyOld($key, $viewer, $profileId, $tenant, $userId);
        $emit("    ONLY OLD  {$key}: {$why}");
        $diffRows[] = [$key, 'only-old', strtok($why, ':'), "t{$tenant}/u{$userId}/{$roleKey}"];
    }
    foreach ($onlyNew as $key) {
        $why = $whyOnlyNew($key, $viewer, $profileId, $tenant, $userId);
        $emit("    ONLY NEW  {$key}: {$why}");
        $diffRows[] = [$key, 'only-new', strtok($why, ':'), "t{$tenant}/u{$userId}/{$roleKey}"];
    }
    // the shape of every new step: the same five keys + menu_id, nothing more
    foreach ($newResult['steps'] as $step) {
        $shape = array_keys($step);
        if ($shape !== ['key', 'title', 'detail', 'action', 'link', 'menu_id']) {
            $emit('    SHAPE DIFF in ' . $step['key'] . ': ' . implode(',', $shape));
            $diffRows[] = [$step['key'], 'shape', 'SHAPE-DIFF', "u{$userId}"];
        }
        if (($step['menu_id'] === null) !== ($step['key'] === 'enable_modules')) {
            $emit('    menu_id null-ness differs from the old rule for ' . $step['key']);
            $diffRows[] = [$step['key'], 'shape', 'MENU-ID-NULLNESS', "u{$userId}"];
        }
    }
    // same-order check on the keys both sides share
    $shared = array_values(array_intersect($oldKeys, $newKeys));
    if ($shared !== array_values(array_intersect($newKeys, $oldKeys))) {
        $emit('    ORDER differs on the shared keys');
        $diffRows[] = ['order', 'order', 'ORDER-DIFF', "u{$userId}"];
    }
}

$emit(str_repeat('-', 160));
$emit('SUMMARY  viewers=' . $total . '   old total ' . round($timeOld, 2) . 's   new total ' . round($timeNew, 2) . 's   (per call: old ' . round($timeOld / max(1, $total) * 1000) . ' ms, new ' . round($timeNew / max(1, $total) * 1000) . ' ms)');
$emit('per role (viewers / identical lists):');
ksort($perRole);
foreach ($perRole as $role => $n) {
    $emit(sprintf('  %-20s %3d / %3d identical', $role === '' ? 'NO-ROLE' : $role, $n['viewers'], $n['same']));
}

$group = [];
foreach ($diffRows as [$key, $side, $cause, $who]) {
    $group[$key][$side][$cause][] = $who;
}
$emit('differences by old key, side and cause (count of viewers):');
ksort($group);
foreach ($group as $key => $sides) {
    foreach ($sides as $side => $causes) {
        foreach ($causes as $cause => $whos) {
            $emit(sprintf('  %-22s %-9s %-18s %3d   e.g. %s', $key, $side, $cause, count($whos), implode(' ', array_slice(array_unique($whos), 0, 3))));
        }
    }
}
$unexplained = array_filter($diffRows, fn ($r) => in_array($r[2], ['UNEXPLAINED'], true) || str_contains($r[2], 'DIFF') || $r[2] === 'MENU-ID-NULLNESS');
$emit('UNEXPLAINED or structural differences: ' . count($unexplained));

// ── the words and the destination of each key, old against new (a difference here is a deliberate change of copy, listed so nobody finds it by accident) ──────────────────────
$emit('words, old against new (title / button / destination):');
$oldLinks = $reflect($old, 'accessLinks');
foreach (MAP as $oldKey => $newKey) {
    $o = $oldCatalogue[$oldKey];
    $oldLink = $o['menu'] === null ? $o['link'] : ($oldLinks[$o['menu']] ?? '(no row)');
    if ($newKey === null) {
        $emit(sprintf('  %-22s unchanged: "%s" / "%s" / %s', $oldKey, $o['title'], $o['action'], $oldLink));
        continue;
    }
    $n = $registry->step($newKey);
    $flag = ($o['title'] === $n->title ? 'same title' : 'TITLE CHANGED') . ', ' . ($o['action'] === $n->actionLabel ? 'same button' : 'BUTTON CHANGED') . ', ' . ($oldLink === $n->actionLink ? 'same destination' : 'DESTINATION CHANGED');
    $emit(sprintf('  %-22s %s', $oldKey, $flag));
    $emit(sprintf('      old: "%s" / "%s" / %s', $o['title'], $o['action'], $oldLink));
    $emit(sprintf('      new: "%s" / "%s" / %s   [%s, gate %s]', $n->title, $n->actionLabel, $n->actionLink, $newKey, $n->gate->right));
}

file_put_contents($outPrefix . '.txt', implode("\n", $lines) . "\n");
file_put_contents($outPrefix . '.json', json_encode(['diffs' => $diffRows, 'viewers' => $total], JSON_PRETTY_PRINT));
