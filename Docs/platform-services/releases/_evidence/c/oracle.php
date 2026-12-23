<?php
/**
 * Track C oracle for Platform services > Releases (read-only).
 *
 * For each user id it prints: user id, profile id and name, organisation, and the set of level-1 module links the
 * person may open, computed by a DIRECT SQL join on tblmenumaster_g2g and tblgroupwise_rights_g2g (not through the
 * application's own classes). The exact SQL it ran is printed first. As a second opinion it then asks the product's
 * own App\Support\MenuRight::allowed() for the same menus and says whether the two agree.
 *
 * The product's one precedence (App\Support\MenuRight), restated in SQL:
 *   - level-1 menu rows only: parent_id = 0, status = 1, deleted_at IS NULL, a non-empty access_link;
 *   - the row must be visible to the person's organisation: sub_institute_id IS NULL, '' or FIND_IN_SET(org, csv);
 *   - of the person's rights rows for that menu (profile_id), the row STAMPED with the organisation wins; a legacy row
 *     (NULL or another stamp) is used only when no stamped one exists;
 *   - the chosen row must have can_view = 1 and right_view must not be 'deny'.
 *
 * Read-only by construction: every statement goes through ro(), which refuses anything but SELECT / SHOW.
 * It selects explicit columns only. It never reads or prints a password, a token or a hash, and it never prints a person's
 * name (only a masked e-mail); names are read in --candidates mode only to recognise test sentinels (e2e / sentinel).
 *
 * Usage (from the repository root):
 *   php Docs/platform-services/releases/_evidence/c/oracle.php [--connection=mysql] <userId> [<userId> ...]
 *   php Docs/platform-services/releases/_evidence/c/oracle.php [--connection=mysql] --candidates
 */

$root = 'C:/Users/MILAN/Downloads/hp_erp';

$connection = 'mysql';
$userIds = [];
$candidates = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $connection = substr($arg, strlen('--connection='));
    } elseif ($arg === '--candidates') {
        $candidates = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "usage: php oracle.php [--connection=mysql] <userId> [<userId> ...]\n       php oracle.php [--connection=mysql] --candidates\n");
        exit(0);
    } elseif (ctype_digit($arg)) {
        $userIds[] = (int) $arg;
    } else {
        fwrite(STDERR, "unknown argument: $arg\n");
        exit(2);
    }
}
if (!$candidates && $userIds === []) {
    fwrite(STDERR, "give at least one user id, or --candidates\n");
    exit(2);
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection($connection);
DB::setDefaultConnection($connection); // so the product's own MenuRight reads the same database

/** The only door to the database in this script. */
function ro($db, string $sql, array $bindings = []): array
{
    if (!preg_match('/^\s*(select|show)\b/i', $sql)) {
        throw new RuntimeException('oracle is read-only: only SELECT and SHOW are allowed');
    }
    if (preg_match('/\b(insert|update|delete|replace|alter|drop|create|truncate|grant)\b\s/i', preg_replace("/'[^']*'/", "''", $sql)) && !preg_match('/^\s*show\b/i', $sql)) {
        // words such as "update" must not appear as statements; column names are fine because they are never followed by a space + object in our SQL
        // (this guard is deliberately blunt; our SQL contains none of these words)
        throw new RuntimeException('oracle is read-only: write keyword found in statement');
    }
    return $db->select($sql, $bindings);
}

// ---------------------------------------------------------------------------------------------------------------
// The SQL it runs (printed once, then run with the bound values shown for each person)
// ---------------------------------------------------------------------------------------------------------------
$SQL_PERSON = <<<'SQL'
SELECT u.id, u.user_profile_id, u.sub_institute_id, u.status, u.deleted_at, u.email,
       p.name AS profile_name, p.role_key, s.SchoolName AS organisation_name, s.deleted_at AS organisation_deleted_at
FROM tbluser u
LEFT JOIN tbluserprofilemaster p ON p.id = u.user_profile_id
LEFT JOIN school_setup s ON s.id = u.sub_institute_id
WHERE u.id = ?
SQL;

$SQL_OWNER = <<<'SQL'
SELECT id, user_id, revoked_at FROM platform_owners WHERE user_id = ? ORDER BY id
SQL;

$SQL_MODULES = <<<'SQL'
SELECT m.id AS menu_id, m.menu_name, m.access_link, m.sort_order
FROM tblmenumaster_g2g m
WHERE m.parent_id = 0
  AND m.status = 1
  AND m.deleted_at IS NULL
  AND m.access_link IS NOT NULL AND m.access_link <> ''
  AND (m.sub_institute_id IS NULL OR m.sub_institute_id = '' OR FIND_IN_SET(?, m.sub_institute_id))
  AND EXISTS (
        SELECT 1 FROM tblgroupwise_rights_g2g r
        WHERE r.id = (
                SELECT r2.id FROM tblgroupwise_rights_g2g r2
                WHERE r2.menu_id = m.id AND r2.profile_id = ?
                ORDER BY (CAST(r2.sub_institute_id AS CHAR) = ?) DESC, r2.id ASC
                LIMIT 1)
          AND r.can_view = 1
          AND (r.right_view IS NULL OR r.right_view <> 'deny'))
ORDER BY m.sort_order, m.id
SQL;

$SQL_WHY = <<<'SQL'
SELECT m.id AS menu_id, m.menu_name, m.access_link, m.status, m.sub_institute_id AS menu_org,
       (m.sub_institute_id IS NULL OR m.sub_institute_id = '' OR FIND_IN_SET(?, m.sub_institute_id)) AS org_visible,
       (SELECT COUNT(*) FROM tblgroupwise_rights_g2g r WHERE r.menu_id = m.id AND r.profile_id = ?) AS right_rows,
       (SELECT r2.can_view FROM tblgroupwise_rights_g2g r2 WHERE r2.menu_id = m.id AND r2.profile_id = ?
          ORDER BY (CAST(r2.sub_institute_id AS CHAR) = ?) DESC, r2.id ASC LIMIT 1) AS can_view,
       (SELECT r3.right_view FROM tblgroupwise_rights_g2g r3 WHERE r3.menu_id = m.id AND r3.profile_id = ?
          ORDER BY (CAST(r3.sub_institute_id AS CHAR) = ?) DESC, r3.id ASC LIMIT 1) AS right_view
FROM tblmenumaster_g2g m
WHERE m.parent_id = 0 AND m.deleted_at IS NULL
ORDER BY m.sort_order, m.id
SQL;

function oneLine(string $sql): string
{
    return trim(preg_replace('/\s+/', ' ', $sql));
}

function maskEmail(?string $email): string
{
    if (!$email || !str_contains($email, '@')) {
        return '(none)';
    }
    [$local, $domain] = explode('@', $email, 2);
    return mb_substr($local, 0, 3) . '***@' . $domain;
}

/** @return array<int,object> level-1 module rows the person may open */
function modulesFor($db, string $sqlModules, int $profileId, int $orgId): array
{
    return ro($db, $sqlModules, [(string) $orgId, $profileId, (string) $orgId]);
}

echo "# Track C oracle: which level-1 modules may a person open? (read-only)\n";
echo '# connection: ' . $connection . ' | database version: ' . ro($db, 'SELECT VERSION() AS v')[0]->v . "\n";
echo '# run at: ' . gmdate('Y-m-d H:i:s') . " (clock of this machine)\n";
echo "#\n# SQL 1 (person):\n#   " . oneLine($SQL_PERSON) . "\n";
echo "# SQL 2 (platform owner):\n#   " . oneLine($SQL_OWNER) . "\n";
echo "# SQL 3 (modules the person may open; bindings: organisation id as text, profile id, organisation id as text):\n#   " . oneLine($SQL_MODULES) . "\n";
echo "# SQL 4 (why a module is not open; bindings: org, profile, profile, org, profile, org):\n#   " . oneLine($SQL_WHY) . "\n#\n";

// ---------------------------------------------------------------------------------------------------------------
if ($candidates) {
    $isSentinel = function (object $u): bool {
        $hay = strtolower(($u->email ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? '') . ' ' . ($u->user_name ?? ''));
        return str_ends_with(strtolower((string) ($u->email ?? '')), '.invalid') || str_contains($hay, 'e2e') || str_contains($hay, 'sentinel');
    };
    $cache = [];
    $linksOf = function (int $profileId, int $orgId) use ($db, $SQL_MODULES, &$cache): array {
        $k = $profileId . ':' . $orgId;
        return $cache[$k] ??= array_map(fn ($r) => $r->access_link, modulesFor($db, $SQL_MODULES, $profileId, $orgId));
    };
    $realOrg = "s.deleted_at IS NULL AND s.SchoolName NOT LIKE '%(delete me)%' AND s.id < 99000";

    echo "## Platform owners (platform_owners.revoked_at IS NULL)\n";
    $rows = ro($db, "SELECT o.user_id, u.user_profile_id, u.sub_institute_id, u.status, u.deleted_at, u.email, u.first_name, u.last_name, u.user_name, p.name AS profile_name FROM platform_owners o JOIN tbluser u ON u.id = o.user_id LEFT JOIN tbluserprofilemaster p ON p.id = u.user_profile_id WHERE o.revoked_at IS NULL ORDER BY o.user_id");
    foreach ($rows as $r) {
        printf("user %d | profile %s (%s) | org %s | status %s | deleted %s | %s%s\n", $r->user_id, $r->user_profile_id, $r->profile_name, $r->sub_institute_id, $r->status, var_export($r->deleted_at, true), maskEmail($r->email), $isSentinel($r) ? '  [SENTINEL: excluded]' : '');
    }

    foreach ([
        'HR or manager profiles (role_key hr_manager, hr_executive, reporting_manager, department_head), active people of real organisations' => ['hr_manager', 'hr_executive', 'reporting_manager', 'department_head'],
        'Ordinary employee profiles (role_key employee), active people of real organisations' => ['employee'],
    ] as $title => $roleKeys) {
        echo "\n## $title\n";
        $in = implode(',', array_fill(0, count($roleKeys), '?'));
        $rows = ro($db, "SELECT u.id, u.user_profile_id, u.sub_institute_id, u.email, u.first_name, u.last_name, u.user_name, p.name AS profile_name, p.role_key, s.SchoolName FROM tbluser u JOIN tbluserprofilemaster p ON p.id = u.user_profile_id JOIN school_setup s ON s.id = u.sub_institute_id WHERE u.status = 1 AND u.deleted_at IS NULL AND p.deleted_at IS NULL AND p.role_key IN ($in) AND $realOrg ORDER BY u.sub_institute_id, u.user_profile_id, u.id", $roleKeys);
        // one line per (organisation, profile): how many people, which level-1 links, three sample user ids (sentinels left out)
        $groups = [];
        foreach ($rows as $r) {
            if ($isSentinel($r)) {
                continue;
            }
            $k = $r->sub_institute_id . ':' . $r->user_profile_id;
            $groups[$k] ??= ['r' => $r, 'ids' => [], 'n' => 0];
            $groups[$k]['n']++;
            if (count($groups[$k]['ids']) < 3) {
                $groups[$k]['ids'][] = (int) $r->id;
            }
        }
        foreach ($groups as $g) {
            $r = $g['r'];
            $links = $linksOf((int) $r->user_profile_id, (int) $r->sub_institute_id);
            printf("org %d %s | profile %d %s (%s) | %d active people, e.g. users %s | %d level-1 links: %s\n", $r->sub_institute_id, $r->SchoolName, $r->user_profile_id, $r->profile_name, $r->role_key, $g['n'], implode(', ', $g['ids']), count($links), implode(' ', array_map(fn ($l) => preg_replace('#^/module/#', '', $l), $links)) ?: '(none)');
        }
    }
    exit(0);
}

// ---------------------------------------------------------------------------------------------------------------
foreach ($userIds as $id) {
    echo "\n=== user $id ===\n";
    $rows = ro($db, $SQL_PERSON, [$id]);
    if ($rows === []) {
        echo "no such user\n";
        continue;
    }
    $u = $rows[0];
    $org = (int) $u->sub_institute_id;
    $profile = (int) $u->user_profile_id;
    $owners = ro($db, $SQL_OWNER, [$id]);
    $isOwner = false;
    foreach ($owners as $o) {
        if ($o->revoked_at === null) {
            $isOwner = true;
        }
    }
    echo "user id       : {$u->id}\n";
    echo 'email (masked): ' . maskEmail($u->email) . "\n";
    echo "profile id    : {$profile} ({$u->profile_name}, role_key " . var_export($u->role_key, true) . ")\n";
    echo "organisation  : {$org} ({$u->organisation_name})" . ($u->organisation_deleted_at ? '  [organisation deleted]' : '') . "\n";
    echo 'status        : ' . var_export($u->status, true) . ' (1 = active); deleted_at: ' . var_export($u->deleted_at, true) . "\n";
    echo 'platform owner: ' . ($isOwner ? 'YES (sees every release, line and doc)' : 'no') . "\n";

    $mods = modulesFor($db, $SQL_MODULES, $profile, $org);
    $links = array_map(fn ($r) => $r->access_link, $mods);
    echo 'level-1 modules this person may open (' . count($mods) . "):\n";
    foreach ($mods as $m) {
        printf("  %-38s %-42s (menu %d)\n", $m->access_link, $m->menu_name, $m->menu_id);
    }

    echo "level-1 modules this person may NOT open:\n";
    $why = ro($db, $SQL_WHY, [(string) $org, $profile, $profile, (string) $org, $profile, (string) $org]);
    $none = true;
    foreach ($why as $w) {
        if (in_array($w->access_link, $links, true)) {
            continue;
        }
        $none = false;
        if ((int) $w->status !== 1) {
            $reason = 'menu is switched off (status ' . var_export($w->status, true) . ')';
        } elseif (!(int) $w->org_visible) {
            $reason = "menu is restricted to organisation(s) '" . $w->menu_org . "'";
        } elseif ((int) $w->right_rows === 0) {
            $reason = 'no rights row for this profile';
        } elseif ($w->right_view === 'deny') {
            $reason = 'individual deny on view';
        } elseif ((int) $w->can_view !== 1) {
            $reason = 'can_view = 0';
        } else {
            $reason = 'not matched by SQL 3 (check access_link)';
        }
        printf("  %-38s %-42s %s\n", (string) $w->access_link, $w->menu_name, $reason);
    }
    if ($none) {
        echo "  (none)\n";
    }

    // second opinion from the product's own function
    $ids = array_map(fn ($r) => (int) $r->menu_id, $mods);
    $allLevelOne = ro($db, "SELECT id, access_link FROM tblmenumaster_g2g WHERE parent_id = 0 AND status = 1 AND deleted_at IS NULL AND access_link IS NOT NULL AND access_link <> '' AND (sub_institute_id IS NULL OR sub_institute_id = '' OR FIND_IN_SET(?, sub_institute_id))", [(string) $org]);
    $candidateIds = array_map(fn ($r) => (int) $r->id, $allLevelOne);
    $product = $candidateIds === [] ? [] : App\Support\MenuRight::allowed($profile, $org, $candidateIds, 'view');
    sort($product);
    $mine = $ids;
    sort($mine);
    echo 'cross-check with App\Support\MenuRight::allowed(): ' . ($product === $mine ? 'AGREES' : 'DIFFERS: product says ' . json_encode($product) . ', SQL says ' . json_encode($mine)) . "\n";
    echo 'LINKS user=' . $id . ' : ' . implode(',', $links) . "\n";
}
