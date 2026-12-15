"""Mutation proof for the Roles and Permissions back-end tests: put each vulnerability or lost safeguard back, one at a time, expect the tests to go red,
and always restore every file byte for byte.

    python Docs/platform-services/roles-permissions/_evidence/mutate_rp_backend.py [M1 M5 ...]
"""
import hashlib
import os
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
TESTS = ['tests/Feature/RolePermissionsApiTest.php', 'tests/Feature/UserRoleEscalationTest.php', 'tests/Feature/EmployeeRoleAssignmentTest.php', 'tests/Feature/ScreenAccessApiTest.php']
MENURIGHT = 'app/Support/MenuRight.php'

IMPORT = 'app/Http/Controllers/Api/UserImportController.php'
DIRECTORY = 'app/Http/Controllers/HRMS/EmployeeDirectoryController.php'
CTRL = 'app/Http/Controllers/user/tblmenumasterG2gController.php'
SERVICE = 'app/Services/Rbac/RoleRightsService.php'
POLICY = 'app/Support/RolePolicy.php'
USER = 'app/Http/Controllers/user/tbluserController.php'
API = 'routes/api.php'
SETTINGS_ROLES = 'app/Http/Controllers/Api/Organization/RoleSettingsController.php'
AUDIT = 'app/Http/Controllers/Api/Organization/OrganizationSettingsController.php'
LEGACY = 'routes/user.php'

MUTATIONS = [
    ('M1 user-signup PUT is open to any signed-in person again', API,
     "Route::put('/user-signup/{id}', [UserSignupController::class, 'update'])->middleware(['api.token', 'platform.owner']);",
     "Route::put('/user-signup/{id}', [UserSignupController::class, 'update'])->middleware('api.token');"),
    ('M2 user-signup DELETE is open to any signed-in person again', API,
     "Route::delete('/user-signup/{id}', [UserSignupController::class, 'destroy'])->middleware(['api.token', 'platform.owner']);",
     "Route::delete('/user-signup/{id}', [UserSignupController::class, 'destroy'])->middleware('api.token');"),
    ('M3 the legacy role and rights editors are open to any token holder again', LEGACY,
     "$legacyRightsEditors = 'hrit.role:admin';", "$legacyRightsEditors = 'session';"),
    ('M4 the legacy user controller trusts the request again (no gate)', USER,
     "    private function writeGate(Request $request)\n    {\n", "    private function writeGate(Request $request)\n    {\n        return null;\n"),
    ('M5a the matrix of any role is readable by any signed-in person again', CTRL,
     "        if ($refusal = $this->refusalToOpenRoleScreen($identity)) {\n            return $refusal;\n        }\n\n        $validator = Validator::make($request->all(), ['profile_id' => 'required|integer']);",
     "        $validator = Validator::make($request->all(), ['profile_id' => 'required|integer']);"),
    ('M5b the list of roles is readable by any signed-in person again', CTRL,
     "        if ($refusal = $this->refusalToOpenRoleScreen($identity)) {\n            return $refusal;\n        }\n\n        $sub_institute_id = $identity['sub_institute_id'];\n\n        $profiles = DB::table('tbluserprofilemaster')",
     "        $sub_institute_id = $identity['sub_institute_id'];\n\n        $profiles = DB::table('tbluserprofilemaster')"),
    ('M6 a save wipes the rights held on hidden menus again', SERVICE,
     "                ->where('profile_id', $profileId)\n                ->whereIn('menu_id', $editableIds->all())\n                ->delete();",
     "                ->where('profile_id', $profileId)\n                ->delete();"),
    ('M7 a stale revision is no longer refused', SERVICE,
     "if ($expectedRevision !== null) {", "if (false) {"),
    ('M8 the Administrator role may be stripped of the screen again', SERVICE,
     "if (RoleKey::fromProfile($profile) !== 'administrator') {", "if (true) {"),
    ('M9 a save no longer checks the role belongs to the caller\'s organisation', CTRL,
     "        $profile = RolePolicy::liveProfile((int) $request->get('profile_id'), $sub_institute_id);\n\n        if (! $profile) {\n            return response()->json(['status_code' => 0, 'message' => 'Profile not found'], 404);\n        }\n\n        $editable",
     "        $profile = (object) ['id' => (int) $request->get('profile_id'), 'name' => '', 'role_key' => null];\n\n        $editable"),
    ('M10 HR may hand out a role at or above their own again', POLICY,
     "if (self::rankOfProfile($profile) >= self::rankOfRoleKey(RoleKey::forUser($caller))) {\n            return 'You can only assign a role below your own.';",
     "if (false) {\n            return 'You can only assign a role below your own.';"),
    ('M11 a person may change their own role again', USER,
     "} elseif ((int) $gate['caller']->id === (int) $target->id) {\n                    return $this->writeRefusal('You cannot change your own role. Ask another administrator.');",
     "} elseif (false) {\n                    return $this->writeRefusal('You cannot change your own role. Ask another administrator.');"),
    ('M12 a save is no longer recorded', SERVICE,
     "$this->record($tenant, $profile, $actor, $changes, 'matrix_saved');", "// not recorded"),
    ('M13 a reserved role name is accepted again', CTRL,
     "if (RolePolicy::isReservedName($name)) {", "if (false) {"),
    ('M14 a built-in role can be deleted again', CTRL,
     "if (RolePolicy::isProtected($profile)) {\n            return response()->json(['status_code' => 0, 'code' => 'protected_role', 'message' => 'This is a built-in role and cannot be deleted.'], 409);",
     "if (false) {\n            return response()->json(['status_code' => 0, 'code' => 'protected_role', 'message' => 'This is a built-in role and cannot be deleted.'], 409);"),
    ('M15 the sidebar shows whatever profile the request names again', CTRL,
     "if ($asked > 0 && $asked !== $own && RolePolicy::isAdministratorUser($identity['user'])\n            && RolePolicy::liveProfile($asked, $identity['sub_institute_id'])) {",
     "if ($asked > 0) {"),
    ('M16 bulk import is open to any signed-in person again', IMPORT,
     "if (! \\App\\Support\\RoleKey::satisfies(\\App\\Support\\RoleKey::forUser($accessToken->tokenable), ['admin', 'hr'])) {", "if (false) {"),
    ('M18 HR can create an administrator through the employee directory again', DIRECTORY,
     "if ($request->filled('user_profile_id')\n            && ($reason = \\App\\Support\\RolePolicy::refusalToAssign($identity['user'], (int) $request->input('user_profile_id')))) {", "if (false) {"),
    ('M19 an administrator cannot make a second administrator through the directory again', DIRECTORY,
     "if ($grantRank >= $callerRank && ! \\App\\Support\\RolePolicy::isAdministratorUser($identity['user'])) {", "if ($grantRank >= $callerRank) {"),
    ('M17 an action without View is stored as it came', SERVICE,
     "if (!$row['can_view'] && ($row['can_add'] || $row['can_edit'] || $row['can_delete'])) {", "if (false) {"),
    ('M22 a row the matrix cannot place is "editable" again (a save deletes it, the list counts it)', SERVICE,
     "return $this->placedInTheTree($candidates);", "return $candidates;"),
    ('M23 the revision covers rows the screen cannot show again (a stale save for something nobody can see)', SERVICE,
     "->when($menuIds !== null, fn ($query) => $query->whereIn('menu_id', $menuIds->all()))", "->when(false, fn ($query) => $query)"),
    ('M24 Settings > Roles and access counts rows the matrix does not list again (176 / 170 / 157 for one role)', SETTINGS_ROLES,
     "            ->whereIn('menu_id', $listed)\n            ->where('can_view', 1)", "            ->where('can_view', 1)"),
    ('M25 the audit screen gets the raw JSON of a rights change again', AUDIT,
     "'detail' => $row->type === 'rights.changed' ? \\App\\Support\\RightsChangeText::describe($row->detail) : $row->detail,", "'detail' => $row->detail,"),
    ('M27 D10: an administrator can be refused a screen by a missing row again', CTRL,
     "if (RolePolicy::isAdministratorUser($user)) {\n            return response()->json(['status_code' => 1, 'message' => 'Success', 'data' => ['administrator' => true, 'denied_links' => []]]);",
     "if (false) {\n            return response()->json(['status_code' => 1, 'message' => 'Success', 'data' => ['administrator' => true, 'denied_links' => []]]);"),
    ('M28 D10: the landing page and other non-module addresses are judged again', CTRL,
     "            ->where('access_link', 'like', '/module/%')\n            ->get(['id', 'access_link']);", "            ->get(['id', 'access_link']);"),
    ('M29 D10: an individual deny is ignored when the screens are judged', MENURIGHT,
     "if (self::permits($row, 'view')) {", "if ((int) ($row->can_view ?? 0) === 1) {"),
    ('M30 D10: a legacy row wins over the organisation\'s own row when the screens are judged', MENURIGHT,
     "->groupBy('menu_id') as $menuId => $rows) {\n            $row = $rows->first(fn ($candidate) => (string) $candidate->sub_institute_id === (string) $tenant) ?? $rows->first();",
     "->groupBy('menu_id') as $menuId => $rows) {\n            $row = $rows->last();"),
    ('M31 D10: hidden rows are judged as screens again', CTRL,
     "$screens = tblmenumaster_g2gModel::where('status', 1)\n            ->visibleToTenant($tenant)", "$screens = tblmenumaster_g2gModel::query()\n            ->visibleToTenant($tenant)"),
    ('M32 D10: another organisation\'s screens are judged for this one', CTRL,
     "->visibleToTenant($tenant)\n            ->where('access_link', 'like', '/module/%')", "->where('access_link', 'like', '/module/%')"),
    ('M26 a deleted role is offered in the employee form again', DIRECTORY,
     "->whereNull('deleted_at')\n            ->orderBy('name')\n            ->get(['id', 'name']);", "->orderBy('name')\n            ->get(['id', 'name']);"),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(ROOT, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def run_tests():
    # `vendor/bin/phpunit` is a shell script, which Windows cannot start from Python: run the PHP file it points to.
    result = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', *TESTS], cwd=ROOT, capture_output=True, text=True, timeout=600)
    out = result.stdout + result.stderr
    out = re.sub(r'\x1b\[[0-9;]*m', '', out)
    summary = re.search(r'Tests: (\d+), Assertions: (\d+)(?:, Failures: (\d+))?(?:, Errors: (\d+))?', out)
    ok = re.search(r'OK \((\d+) tests', out)
    names = re.findall(r'^\d+\) Tests\\Feature\\\w+::(\w+)', out, re.M)
    return (not ok), names


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
caught = 0
try:
    for name, path, old, new in selected:
        text = originals[path].decode('utf-8')
        crlf = '\r\n' in text
        norm = text.replace('\r\n', '\n')
        if norm.count(old) != 1:
            print(f'{name}: SKIPPED (pattern found {norm.count(old)} times)')
            continue
        mutated = norm.replace(old, new)
        mutated_bytes = (mutated.replace('\n', '\r\n') if crlf else mutated).encode('utf-8')
        open(os.path.join(ROOT, path), 'wb').write(mutated_bytes)
        red, names = run_tests()
        # another session shares this working tree: if the file is no longer exactly what this script wrote, somebody else has edited it - do not overwrite their work
        if open(os.path.join(ROOT, path), 'rb').read() != mutated_bytes:
            print(f'WARNING: {path} was changed by someone else during the run; NOT restoring it. Merge by hand.')
            sys.exit(2)
        open(os.path.join(ROOT, path), 'wb').write(originals[path])
        caught += 1 if red else 0
        print(f'{name}: {"CAUGHT" if red else "NOT CAUGHT (the tests are too weak)"}' + ('' if not red else ' by ' + ', '.join(names[:4]) + (' ...' if len(names) > 4 else '')))
finally:
    if sys.exc_info()[0] is SystemExit:
        pass   # the guard above refused to overwrite someone else's edit: leave the files as they are
    else:
        for f, b in originals.items():
            open(os.path.join(ROOT, f), 'wb').write(b)
    ok = all(hashlib.sha256(open(os.path.join(ROOT, f), 'rb').read()).hexdigest() == digests[f] for f in files)
    print(f'{caught} of {len(selected)} caught; every file restored byte for byte: {ok}')
    sys.exit(0 if ok else 1)
