<?php
/**
 * EVIDENCE: an organisation created from the form gets its industry's starter content, and it shows up where people work.
 *
 * Drives the real HTTP endpoints as a real platform owner, then reads the organisation back through the screens' OWN read endpoints as its new administrator:
 *
 *   POST /api/platform/organizations                        create, with an industry and the ticked components
 *   POST /api/platform/organizations/{id}/industry-pack/apply   one component per request, in the order the create answer gave
 *   GET  /api/departments-management                        Organization Management > Department Management
 *   GET  /api/competency/library/jobroles | jobrole-tasks | skills | kasa/knowledge   Capability Intelligence > Roles, Tasks & Skills
 *   GET  /api/competency-library/competency-list            Capability Intelligence > Competencies
 *   GET  /api/competency/role-map                           what each role requires
 *   GET  /api/competency/competency-taxonomy                the groups and categories of the Competency Library
 *   GET  /api/competency/frameworks                         Frameworks & Requirements
 *   GET  /api/competency/studio/proficiency-scale           the organisation's five-level scale
 *   GET  /ajax_sidebar_menu_g2g                             does the administrator's sidebar show the library screens?
 *
 * EVERYTHING runs inside ONE transaction that is ALWAYS rolled back: no organisation, row or ledger entry is kept (all the tables it writes are InnoDB).
 *
 *   php artisan tinker --execute="putenv('PACK_CONN=live'); putenv('PACK_INDUSTRY=Information Technology'); require getcwd().'/Docs/industry-packs/_evidence/prove-industry-pack.php';"
 *
 * PACK_CONN: the connection to run on (default `mysql` = dev). PACK_INDUSTRY: the industry to create the organisation in.
 */
$conn = getenv('PACK_CONN') ?: 'mysql';
$industry = getenv('PACK_INDUSTRY') ?: 'Information Technology';

DB::setDefaultConnection($conn);
$db = DB::connection($conn);
$kernel = app(\Illuminate\Contracts\Http\Kernel::class);

printf("connection %s (host %s)  industry '%s'\n", $conn, config("database.connections.{$conn}.host"), $industry);

$owner = $db->table('platform_owners as p')->join('tbluser as u', 'u.id', '=', 'p.user_id')->whereNull('p.revoked_at')->first(['u.id', 'u.email']);
$ownerToken = \App\Models\auth\tbluserModel::find($owner->id)->createToken('pack-evidence')->plainTextToken;

$call = function (string $method, string $uri, array $body, string $token) use ($kernel) {
    $request = \Illuminate\Http\Request::create($uri, $method, $body + ['type' => 'API', 'token' => $token]);
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->headers->set('Accept', 'application/json');
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), json_decode($response->getContent(), true) ?? ['raw' => substr($response->getContent(), 0, 200)]];
};
$rowsOf = function (array $json) {
    foreach (['data', 'rows', 'items', 'jobroles', 'competencies'] as $k) {
        if (isset($json[$k]) && is_array($json[$k])) {
            $v = $json[$k];

            foreach (['data', 'rows', 'items', 'jobroles', 'competencies', 'departments', 'list'] as $inner) {
                if (isset($v[$inner]) && is_array($v[$inner])) {
                    return $v[$inner];
                }
            }

            return array_is_list($v) ? $v : [];
        }
    }

    return [];
};
$totalOf = function (array $json, array $rows) {
    foreach ([['meta', 'total'], ['data', 'total'], ['total']] as $path) {
        $v = $json;

        foreach ($path as $k) {
            $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null;
        }

        if (is_numeric($v)) {
            return (int) $v;
        }
    }

    return count($rows);
};

// The first list of rows anywhere in an answer, whatever the screen calls it.
$rowsOf = function (array $json) use (&$rowsOf) {
    foreach ($json as $v) {
        if (is_array($v) && $v !== [] && array_is_list($v) && is_array($v[0])) {
            return $v;
        }

        if (is_array($v) && ! array_is_list($v) && ($found = $rowsOf($v))) {
            return $found;
        }
    }

    return [];
};

$suffix = substr((string) microtime(true), -6);
$before = ['school_setup' => $db->table('school_setup')->count(), 'industry_pack_map' => $db->table('industry_pack_map')->count(), 'industry_pack_applications' => $db->table('industry_pack_applications')->count()];

$db->beginTransaction();

try {
    $applier = new \App\Services\IndustryPack\IndustryPackApplier($conn);
    $pack = $applier->publishedPack($industry);

    if (! $pack) {
        throw new RuntimeException("No published pack for {$industry} on {$conn}.");
    }

    $offered = array_keys($applier->components($pack));
    printf("pack #%d v%d offers: %s\n\n", $pack->id, $pack->version, json_encode($applier->components($pack)));

    // ── 1. CREATE, with the ticks ───────────────────────────────────────────────────────────────
    [$code, $body] = $call('POST', '/api/platform/organizations', [
        'name' => 'Pack Evidence ' . $suffix, 'industry' => $industry, 'pack_components' => $offered,
        'admin_first_name' => 'Pack', 'admin_last_name' => 'Admin', 'admin_email' => 'pack.evidence.' . $suffix . '@example.test', 'admin_password' => 'Evidence12345',
    ], $ownerToken);
    printf("1. create -> HTTP %d, plan %s\n", $code, json_encode($body['data']['pack'] ?? $body));

    if ($code !== 201) {
        throw new RuntimeException('creation failed');
    }

    $tenant = (int) $body['data']['tenant_id'];
    printf("   organisation %d holds before the pack: %d departments, %d roles, %d competencies\n", $tenant,
        $db->table('hrms_departments')->where('sub_institute_id', $tenant)->count(), $db->table('s_user_jobrole')->where('sub_institute_id', $tenant)->count(), $db->table('competency')->where('sub_institute_id', $tenant)->count());

    // ── 1b. the capability engine is on for the new organisation, as the owner decided on 7 Dec (E1) ───────────────────────────────
    // Read through the engine's own reader, not by counting rows: that is what decides what a person sees.
    $engine = (new \App\Services\Competency\EngineSwitches())->for($tenant);
    $engineRows = (int) $db->table('s_competency_settings')->where('sub_institute_id', $tenant)->where('scope', 'engine')->whereNull('scope_id')->count();
    $engineOn = $engine === ['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180];
    printf("   engine switches read back: %s, %d rows  %s\n", json_encode($engine), $engineRows, $engineOn && $engineRows === 3 ? 'CORRECT' : 'WRONG');
    $sixth = (new \App\Services\Competency\EngineSwitches())->for(6);
    printf("   tenant 6 for comparison: %s  %s\n", json_encode($sixth), $sixth === $engine ? 'the same' : 'DIFFERENT');

    // ── 2. a preview, then the components one request at a time ─────────────────────────────────
    [$code, $dry] = $call('POST', "/api/platform/organizations/{$tenant}/industry-pack/apply", ['components' => 'all', 'dry_run' => true], $ownerToken);
    printf("\n2. preview (dry run) -> HTTP %d: %s\n", $code, implode('  ', array_map(fn ($r) => $r['component'] . ' +' . $r['created'], $dry['data']['results'] ?? [])));
    printf("   rows written by the preview: %d\n", $db->table('s_user_jobrole')->where('sub_institute_id', $tenant)->count());

    $started = microtime(true);

    foreach ($body['data']['pack']['components'] as $component) {
        $t0 = microtime(true);
        [$code, $res] = $call('POST', "/api/platform/organizations/{$tenant}/industry-pack/apply", ['components' => [$component]], $ownerToken);
        $r = $res['data']['results'][0] ?? ['status' => 'no result', 'created' => 0, 'existing' => 0, 'collisions_total' => 0];
        printf("   %-13s HTTP %d %-6s created %6d  existing %4d  collisions %d  (%.1fs)%s\n", $component, $code, $r['status'], $r['created'], $r['existing'], $r['collisions_total'], microtime(true) - $t0, $r['error'] ?? '' ? '  ERROR ' . $r['error'] : '');
    }

    printf("   all components: %.1fs\n", microtime(true) - $started);

    // ── 3. the organisation, read back through the screens' own endpoints ───────────────────────
    $admin = $db->table('tbluser')->where('sub_institute_id', $tenant)->first(['id', 'user_profile_id']);
    $adminToken = \App\Models\auth\tbluserModel::find($admin->id)->createToken('pack-evidence-admin')->plainTextToken;

    printf("\n3. as the new administrator, what the screens read:\n");

    $reads = [
        'Organization Management > Department Management' => '/api/departments-management',
        'Capability Intelligence > Job roles' => '/api/competency/library/jobroles',
        'Capability Intelligence > Tasks' => '/api/competency/library/jobrole-tasks',
        'Capability Intelligence > Skills' => '/api/competency/library/skills',
        'Capability Intelligence > Knowledge items' => '/api/competency/library/kasa/knowledge',
        'Capability Intelligence > Competencies' => '/api/competency-library/competency-list',
        'Capability Intelligence > what roles require' => '/api/competency/role-map',
        'Capability Intelligence > Competency groups' => '/api/competency/competency-taxonomy',
        'Capability Intelligence > Frameworks' => '/api/competency/frameworks',
        'Capability Intelligence > Proficiency scale' => '/api/competency/studio/proficiency-scale',
    ];

    // "what roles require" is asked for one role: the first that has a requirement.
    $roleWithNeed = $db->table('jobrole_competency_map')->where('sub_institute_id', $tenant)->value('jobrole_id');

    foreach ($reads as $label => $uri) {
        [$code, $json] = $call('GET', $uri, ['per_page' => 1000, 'jobrole_id' => $roleWithNeed], $adminToken);
        $rows = $rowsOf($json);
        printf("   %-50s HTTP %d  %d row(s) read, total %d\n", $label, $code, count($rows), $totalOf($json, $rows));
    }

    // the same figures straight from the tables, so the screens' numbers can be compared
    printf("\n   from the tables: taxonomy nodes %d, frameworks %d, scale rows %d\n", $db->table('competency_taxonomy')->where('sub_institute_id', $tenant)->count(), $db->table('s_competency_frameworks')->where('sub_institute_id', $tenant)->count(), $db->table('s_proficiency_levels')->where('sub_institute_id', $tenant)->count());
    printf("   from the tables: departments %d, roles %d (with department_id %d), tasks %d, skills %d, competencies %d, role requirements %d\n",
        $db->table('hrms_departments')->where('sub_institute_id', $tenant)->count(),
        $db->table('s_user_jobrole')->where('sub_institute_id', $tenant)->count(),
        $db->table('s_user_jobrole')->where('sub_institute_id', $tenant)->whereNotNull('department_id')->count(),
        $db->table('s_user_jobrole_task')->where('sub_institute_id', $tenant)->count(),
        $db->table('s_users_skills')->where('sub_institute_id', $tenant)->count(),
        $db->table('competency')->where('sub_institute_id', $tenant)->count(),
        $db->table('jobrole_competency_map')->where('sub_institute_id', $tenant)->count());

    // ── 4. integrity ────────────────────────────────────────────────────────────────────────────
    printf("\n4. integrity (every figure must be 0):\n");
    $zero = [
        'roles whose department_id is not a live department of this organisation' => "SELECT COUNT(*) FROM s_user_jobrole r LEFT JOIN hrms_departments d ON d.id = r.department_id AND d.sub_institute_id = r.sub_institute_id WHERE r.sub_institute_id = {$tenant} AND (r.department_id IS NULL OR d.id IS NULL)",
        'roles whose department TEXT differs from their department row' => "SELECT COUNT(*) FROM s_user_jobrole r JOIN hrms_departments d ON d.id = r.department_id WHERE r.sub_institute_id = {$tenant} AND r.department <> d.department",
        'roles whose industries differs from the organisation industry' => "SELECT COUNT(*) FROM s_user_jobrole r JOIN school_setup s ON s.id = r.sub_institute_id WHERE r.sub_institute_id = {$tenant} AND r.industries <> s.institute_type",
        'tasks not found by their role NAME and id together' => "SELECT COUNT(*) FROM s_user_jobrole_task t LEFT JOIN s_user_jobrole r ON r.id = t.jobrole_id AND r.jobrole = t.jobrole WHERE t.sub_institute_id = {$tenant} AND r.id IS NULL",
        'role-skill links without skill_id or jobrole_id' => "SELECT COUNT(*) FROM s_user_skill_jobrole WHERE sub_institute_id = {$tenant} AND (skill_id IS NULL OR jobrole_id IS NULL)",
        'competency items with no library row or no label' => "SELECT COUNT(*) FROM competency_kasba_item WHERE sub_institute_id = {$tenant} AND (item_id IS NULL OR item_label IS NULL OR item_label = '')",
        'competencies with no KASBA item' => "SELECT COUNT(*) FROM competency c WHERE c.sub_institute_id = {$tenant} AND NOT EXISTS (SELECT 1 FROM competency_kasba_item i WHERE i.competency_id = c.id)",
        'rows of this pack in ANOTHER organisation (map)' => "SELECT COUNT(*) FROM industry_pack_map WHERE sub_institute_id <> {$tenant} AND run_id IN (SELECT run_id FROM industry_pack_applications WHERE sub_institute_id = {$tenant})",
        'competencies with a type that are filed under no category' => "SELECT COUNT(*) FROM competency c WHERE c.sub_institute_id = {$tenant} AND c.competency_type IS NOT NULL AND NOT EXISTS (SELECT 1 FROM competency_taxonomy_link l WHERE l.competency_id = c.id)",
        'taxonomy links to a category that is not this organisation\'s' => "SELECT COUNT(*) FROM competency_taxonomy_link l LEFT JOIN competency_taxonomy n ON n.id = l.taxonomy_id AND n.sub_institute_id = l.sub_institute_id WHERE l.sub_institute_id = {$tenant} AND n.id IS NULL",
        'duplicate group or category names (folded) in this organisation' => "SELECT COUNT(*) FROM (SELECT parent_id, LOWER(TRIM(name)) n FROM competency_taxonomy WHERE sub_institute_id = {$tenant} GROUP BY parent_id, LOWER(TRIM(name)) HAVING COUNT(*) > 1) x",
        'framework items whose competency is not filed in that framework' => "SELECT COUNT(*) FROM s_competency_framework_items i LEFT JOIN competency c ON c.id = i.competency_id AND c.framework_id = i.framework_id WHERE i.sub_institute_id = {$tenant} AND c.id IS NULL",
        'duplicate framework names in this organisation' => "SELECT COUNT(*) FROM (SELECT LOWER(TRIM(name)) n FROM s_competency_frameworks WHERE sub_institute_id = {$tenant} AND deleted_at IS NULL GROUP BY LOWER(TRIM(name)) HAVING COUNT(*) > 1) x",
        'rows of the organisation scale other than five' => "SELECT ABS(COUNT(*) - 5) AS n FROM s_proficiency_levels WHERE sub_institute_id = {$tenant} AND skill_id IS NULL AND deleted_at IS NULL",
        'knowledge / ability / attitude / behaviour descriptor sets that are not five rows each' => "SELECT COALESCE(SUM(c <> 5), 0) AS n FROM (SELECT COUNT(*) c FROM s_proficiency_knowledge WHERE sub_institute_id = {$tenant} UNION ALL SELECT COUNT(*) FROM s_proficiency_ability WHERE sub_institute_id = {$tenant} UNION ALL SELECT COUNT(*) FROM s_proficiency_attitude WHERE sub_institute_id = {$tenant} UNION ALL SELECT COUNT(*) FROM s_proficiency_behaviour WHERE sub_institute_id = {$tenant}) x",
        'roles with tasks but empty responsibilities' => "SELECT COUNT(*) FROM s_user_jobrole r WHERE r.sub_institute_id = {$tenant} AND (r.responsibilities IS NULL OR r.responsibilities = '') AND EXISTS (SELECT 1 FROM s_user_jobrole_task t WHERE t.jobrole_id = r.id AND t.critical_work_function IS NOT NULL AND t.critical_work_function <> '')",
        'ledger components not done' => "SELECT COUNT(*) FROM industry_pack_applications WHERE sub_institute_id = {$tenant} AND status <> 'done'",
    ];

    foreach ($zero as $label => $sql) {
        $row = $db->selectOne(preg_replace('/^SELECT COUNT\(\*\)/', 'SELECT COUNT(*) AS n', $sql));
        assert(isset($row->n), 'the check has no n column: ' . $label);
        $n = (int) $row->n;
        printf("   %-70s %d  %s\n", $label, $n, $n === 0 ? 'CORRECT' : 'WRONG');
    }

    // ── 4b. every mapping the pack holds arrived in the organisation, count for count ──────────────────────────
    // A new organisation has nothing of its own, so no row is a collision and the number the pack holds must be the number the organisation got.
    printf("\n4b. mappings: what the pack holds against what the organisation received (must be equal):\n");
    $pid = (int) $pack->id;
    $mappings = [
        'role -> department (department_id set)' => ["SELECT COUNT(*) AS n FROM industry_pack_roles WHERE pack_id = {$pid} AND department_ref IS NOT NULL", "SELECT COUNT(*) AS n FROM s_user_jobrole WHERE sub_institute_id = {$tenant} AND department_id IS NOT NULL AND deleted_at IS NULL"],
        'task -> role (jobrole_id set)' => ["SELECT COUNT(*) AS n FROM industry_pack_tasks WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM s_user_jobrole_task WHERE sub_institute_id = {$tenant} AND jobrole_id IS NOT NULL AND deleted_at IS NULL"],
        'role <-> skill (text table, both ids set)' => ["SELECT COUNT(*) AS n FROM industry_pack_role_skills WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM s_user_skill_jobrole WHERE sub_institute_id = {$tenant} AND jobrole_id IS NOT NULL AND skill_id IS NOT NULL AND deleted_at IS NULL"],
        'role <-> skill (reference table: one per role and skill, number level)' => ["SELECT COUNT(*) AS n FROM (SELECT 1 FROM industry_pack_role_skills WHERE pack_id = {$pid} AND proficiency_level REGEXP '^[0-9]+\$' AND proficiency_level + 0 >= 1 GROUP BY role_ref, skill_ref) x", "SELECT COUNT(*) AS n FROM role_skill_reference WHERE sub_institute_id = {$tenant}"],
        'competency <-> KASBA item' => ["SELECT COUNT(*) AS n FROM industry_pack_competency_items WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM competency_kasba_item WHERE sub_institute_id = {$tenant} AND item_id IS NOT NULL"],
        'role <-> competency requirement' => ["SELECT COUNT(*) AS n FROM industry_pack_role_competencies WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM jobrole_competency_map WHERE sub_institute_id = {$tenant}"],
        'competency -> category' => ["SELECT COUNT(*) AS n FROM industry_pack_competencies WHERE pack_id = {$pid} AND taxonomy_ref IS NOT NULL", "SELECT COUNT(*) AS n FROM competency_taxonomy_link WHERE sub_institute_id = {$tenant}"],
        'category -> group (the tree)' => ["SELECT COUNT(*) AS n FROM industry_pack_taxonomy WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM competency_taxonomy WHERE sub_institute_id = {$tenant}"],
        'framework -> role' => ["SELECT COUNT(*) AS n FROM industry_pack_frameworks WHERE pack_id = {$pid} AND role_ref IS NOT NULL", "SELECT COUNT(*) AS n FROM s_competency_frameworks WHERE sub_institute_id = {$tenant} AND jobrole_id IS NOT NULL AND deleted_at IS NULL"],
        'framework -> competency (the member rows)' => ["SELECT COUNT(*) AS n FROM industry_pack_framework_items WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM s_competency_framework_items WHERE sub_institute_id = {$tenant} AND deleted_at IS NULL"],
        'competency -> its framework (competency.framework_id)' => ["SELECT COUNT(*) AS n FROM industry_pack_framework_items WHERE pack_id = {$pid}", "SELECT COUNT(*) AS n FROM competency WHERE sub_institute_id = {$tenant} AND framework_id IS NOT NULL"],
    ];

    foreach ($mappings as $label => [$expectedSql, $actualSql]) {
        $expected = (int) $db->selectOne($expectedSql)->n;
        $actual = (int) $db->selectOne($actualSql)->n;
        printf("   %-74s pack %6d   organisation %6d  %s\n", $label, $expected, $actual, $expected === $actual ? 'CORRECT' : 'WRONG');
    }

    // ── 5. the sidebar ──────────────────────────────────────────────────────────────────────────
    // The sidebar is a session (web) route, so the rule it applies is checked directly: a screen shows only when it AND every ancestor row has view for the profile
    // (tblmenumasterG2gController::buildMenuTree). Menus are found by access link, never by id.
    printf("\n5. sidebar of the new administrator (the screen and every ancestor must be viewable):\n");

    foreach ([
        '/module/capability-intelligence/capability-library' => 'Roles, Tasks & Skills',
        '/module/capability-intelligence/competency-library' => 'Competencies',
        '/module/capability-intelligence/competency-framework' => 'Frameworks & Requirements',
        '/module/organizational-management/organization-setup/department-management' => 'Department Management',
    ] as $link => $label) {
        $id = (int) $db->table('tblmenumaster_g2g')->where('access_link', $link)->value('id');
        $chain = [];

        for ($cursor = $id; $cursor > 0 && count($chain) < 8;) {
            $row = $db->table('tblmenumaster_g2g')->where('id', $cursor)->first(['id', 'parent_id', 'menu_name']);
            $viewable = (bool) $db->table('tblgroupwise_rights_g2g')->where('profile_id', $admin->user_profile_id)->where('menu_id', $cursor)->where('can_view', 1)->exists();
            $chain[] = ($viewable ? '' : '!') . $row->menu_name;
            $cursor = (int) $row->parent_id;
        }

        printf("   %-28s %s  (%s)\n", $label, count(array_filter($chain, fn ($c) => str_starts_with($c, '!'))) === 0 ? 'SHOWN' : 'HIDDEN', implode(' < ', $chain));
    }

    // ── 6. run again: nothing changes ───────────────────────────────────────────────────────────
    $count = fn () => $db->table('s_user_jobrole_task')->where('sub_institute_id', $tenant)->count() + $db->table('competency')->where('sub_institute_id', $tenant)->count() + $db->table('industry_pack_map')->where('sub_institute_id', $tenant)->count();
    $c1 = $count();
    [$code, $again] = $call('POST', "/api/platform/organizations/{$tenant}/industry-pack/apply", ['components' => 'all'], $ownerToken);
    printf("\n6. apply everything again -> HTTP %d, created %d, rows %d -> %d  %s\n", $code, array_sum(array_column($again['data']['results'] ?? [], 'created')), $c1, $count(), $c1 === $count() ? 'CORRECT: a re-run changes nothing' : 'WRONG');

    [$code, $status] = $call('GET', "/api/platform/organizations/{$tenant}/industry-pack", [], $ownerToken);
    printf("   status -> overall '%s'\n", $status['data']['overall'] ?? json_encode($status));
} finally {
    $db->rollBack();
    $after = ['school_setup' => $db->table('school_setup')->count(), 'industry_pack_map' => $db->table('industry_pack_map')->count(), 'industry_pack_applications' => $db->table('industry_pack_applications')->count()];
    printf("\nafter rollback:\n");

    foreach ($before as $table => $n) {
        printf("   %-28s %d -> %d  %s\n", $table, $n, $after[$table], $n === $after[$table] ? 'nothing kept' : 'WRONG: something was kept');
    }

    \App\Models\auth\tbluserModel::find($owner->id)->tokens()->where('name', 'pack-evidence')->delete();
}
