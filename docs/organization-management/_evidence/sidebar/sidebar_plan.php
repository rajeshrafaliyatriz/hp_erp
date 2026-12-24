<?php

/**
 * Organization sidebar: the read-only helper that goes with database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php.
 * It loads that migration file and asks it the same questions the migration asks itself (plan, replay of the served menu, before-image, fingerprint), so what it prints IS what the file would do.
 *
 *   php sidebar_plan.php tree   [--profile=ID] [--tenant=ID]   the Organization module as served today to one role (default: the role with the most View rights on the module)
 *   php sidebar_plan.php dry    [--profile=ID] [--tenant=ID]   the changes the migration would make, that role's tree BEFORE and AFTER, and who would lose or newly see an entry
 *   php sidebar_plan.php before --out=FILE [--host=NAME]       saves the before-image the migration would save (will not overwrite FILE); NAME is the connection name the migration will run on (default: OM_DB_LABEL or mysql)
 *   php sidebar_plan.php verify --before=FILE                  after a run: every row as planned, status / address / name untouched, everything else and every right identical to the image
 *   php sidebar_plan.php dump   --out=FILE                     every row of both tables, all columns, in id order (compare a database before the migration and after down(): they must be identical)
 *
 * CONNECTION: from the environment of the command, never from a .env file: OM_DB_HOST, OM_DB_PORT, OM_DB_NAME, OM_DB_USER, OM_DB_PASS (empty is fine).
 * READ-ONLY: the session is set READ ONLY, so even a mistake cannot write. A host other than 127.0.0.1 / localhost is refused unless OM_ALLOW_REMOTE=1 is also set, on purpose.
 *
 * Example (the local scratch database):
 *   OM_DB_HOST=127.0.0.1 OM_DB_PORT=3399 OM_DB_NAME=hp_erp_om OM_DB_USER=root OM_DB_PASS= php sidebar_plan.php dry
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
$migration = require $root.'/database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php';

[$mode] = [$argv[1] ?? ''];
$opt = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $opt[$m[1]] = $m[2] ?? true;
    }
}
if (! in_array($mode, ['tree', 'dry', 'before', 'verify', 'dump'], true)) {
    fwrite(STDERR, "usage: php sidebar_plan.php <tree|dry|before|verify|dump> [--profile=ID] [--tenant=ID] [--out=FILE] [--before=FILE] [--host=NAME]\n");
    exit(2);
}

$host = getenv('OM_DB_HOST');
$name = getenv('OM_DB_NAME');
if ($host === false || $host === '' || $name === false || $name === '') {
    fwrite(STDERR, "OM_DB_HOST and OM_DB_NAME (and OM_DB_PORT, OM_DB_USER, OM_DB_PASS) must be set in the environment of this command.\n");
    exit(2);
}
if (! in_array($host, ['127.0.0.1', 'localhost'], true) && getenv('OM_ALLOW_REMOTE') !== '1') {
    fwrite(STDERR, "Refusing to connect to '$host': only a local database is allowed unless OM_ALLOW_REMOTE=1 is set on purpose.\n");
    exit(2);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, getenv('OM_DB_PORT') ?: '3306', $name),
    (string) getenv('OM_DB_USER'),
    (string) getenv('OM_DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$server = (string) $pdo->query('SELECT VERSION() v')->fetch()['v'];
echo "host=$host:".(getenv('OM_DB_PORT') ?: '3306')." database=$name server=$server mode=$mode (read-only session)\n";

foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g'] as $table) {
    $found = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $found->execute([$table]);
    if (! $found->fetch()) {
        echo "$table is not on this database: nothing to show.\n";
        exit(0);
    }
}

$menu = $pdo->query('SELECT * FROM tblmenumaster_g2g ORDER BY id')->fetchAll();
$rights = $pdo->query('SELECT * FROM tblgroupwise_rights_g2g ORDER BY id')->fetchAll();
$live = array_filter($menu, fn ($r) => ($r['deleted_at'] ?? null) === null);
echo 'menu rows: '.count($menu).' (not deleted: '.count($live).') | rights rows: '.count($rights).' | roles holding a right: '.count(array_unique(array_column($rights, 'profile_id')))."\n";

// ── dump ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'dump') {
    $out = $opt['out'] ?? '';
    if (! is_string($out) || $out === '') {
        fwrite(STDERR, "--out=FILE is required\n");
        exit(2);
    }
    if (file_exists($out)) {
        fwrite(STDERR, "refusing to overwrite $out\n");
        exit(2);
    }
    file_put_contents($out, json_encode(['menu' => $menu, 'rights' => $rights], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo 'saved '.basename($out).': '.count($menu).' menu rows, '.count($rights)." rights rows\n";
    exit(0);
}

$plan = $migration->plan($menu);

// ── before ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'before') {
    $out = $opt['out'] ?? '';
    if (! is_string($out) || $out === '') {
        fwrite(STDERR, "--out=FILE is required\n");
        exit(2);
    }
    if (file_exists($out)) {
        fwrite(STDERR, "refusing to overwrite $out\n");
        exit(2);
    }
    if ($plan['module'] !== 'found' || $plan['changes'] === []) {
        echo "nothing to save: the migration would change no row here (module: {$plan['module']}).\n";
        exit(0);
    }
    $label = is_string($opt['host'] ?? null) ? $opt['host'] : (getenv('OM_DB_LABEL') ?: 'mysql');
    $image = $migration->image($menu, $rights, $plan, $label, date('c'));
    file_put_contents($out, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    printf("saved %s: %d menu rows, %d rights rows; others fingerprint menu n=%s rights n=%s; host label '%s'\n", basename($out), count($image['menu_rows']), count($image['rights_rows']), $image['others_fingerprint']['menu']['n'], $image['others_fingerprint']['rights']['n'], $label);
    exit(0);
}

// ── verify ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'verify') {
    $file = $opt['before'] ?? '';
    if (! is_string($file) || ! is_file($file)) {
        fwrite(STDERR, "--before=FILE is required\n");
        exit(2);
    }
    $image = json_decode((string) file_get_contents($file), true);
    if (($image['format'] ?? '') !== $migration::IMAGE_FORMAT) {
        fwrite(STDERR, "not a before-image of the sidebar migration\n");
        exit(2);
    }
    $bad = [];
    $ids = array_map(fn ($r) => (int) $r['id'], $image['menu_rows']);
    $byId = [];
    foreach ($menu as $row) {
        $byId[(int) $row['id']] = $row;
    }

    if ($plan['changes'] !== []) {
        $bad[] = count($plan['changes']).' row(s) are not where the plan puts them: '.implode(', ', array_column($plan['changes'], 'access_link'));
    }
    foreach ($image['menu_rows'] as $old) {
        $now = $byId[(int) $old['id']] ?? null;
        if ($now === null) {
            $bad[] = "row {$old['access_link']} is gone";

            continue;
        }
        foreach (['access_link', 'status', 'menu_name', 'sub_institute_id', 'page_type', 'menu_type', 'deleted_at'] as $column) {
            if ((string) ($now[$column] ?? '') !== (string) ($old[$column] ?? '')) {
                $bad[] = "{$old['access_link']}: $column changed";
            }
        }
    }
    $fingerprint = $migration->fingerprint($menu, $rights, $ids);
    if ($fingerprint['menu'] !== $image['others_fingerprint']['menu']) {
        $bad[] = 'a row other than the touched ones changed: before '.json_encode($image['others_fingerprint']['menu']).' now '.json_encode($fingerprint['menu']);
    }
    if ($fingerprint['rights'] !== $image['others_fingerprint']['rights']) {
        $bad[] = 'the rights changed: before '.json_encode($image['others_fingerprint']['rights']).' now '.json_encode($fingerprint['rights']);
    }
    echo 'image of '.count($ids).' row(s), taken '.($image['taken_at'] ?? '?').' on '.($image['host'] ?? '?')."\n";
    echo 'touched rows as planned: '.($plan['changes'] === [] ? 'yes' : 'NO').' | status, address and name of every touched row unchanged: '.(preg_grep('/changed$|is gone$/', $bad) === [] ? 'yes' : 'NO')
        .' | every other menu row identical: '.($fingerprint['menu'] === $image['others_fingerprint']['menu'] ? 'yes' : 'NO')
        .' | every right identical: '.($fingerprint['rights'] === $image['others_fingerprint']['rights'] ? 'yes' : 'NO')."\n";
    echo $bad === [] ? "VERIFY PASS\n" : "VERIFY FAIL:\n - ".implode("\n - ", $bad)."\n";
    exit($bad === [] ? 0 : 1);
}

// ── tree and dry ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($plan['module'] !== 'found') {
    echo 'The Organization module row ('.$migration::MODULE.') is '.($plan['module'] === 'absent' ? 'not on this host' : 'on this host more than once').': the migration would '.($plan['module'] === 'absent' ? 'do nothing.' : 'refuse.')."\n";
    exit(0);
}

$byProfile = [];
foreach ($rights as $right) {
    $byProfile[(int) $right['profile_id']][] = $right;
}
$subtree = [(int) $plan['root']['id'] => true];
do {
    $grew = false;
    foreach ($menu as $row) {
        if (isset($subtree[(int) ($row['parent_id'] ?? 0)]) && ! isset($subtree[(int) $row['id']])) {
            $subtree[(int) $row['id']] = true;
            $grew = true;
        }
    }
} while ($grew);

$profile = isset($opt['profile']) ? (int) $opt['profile'] : null;
if ($profile === null) {
    $best = -1;
    foreach ($byProfile as $id => $rows) {
        $views = count(array_unique(array_map(fn ($r) => (int) $r['menu_id'], array_filter($rows, fn ($r) => isset($subtree[(int) $r['menu_id']]) && (int) ($r['can_view'] ?? 0) === 1))));
        if ($views > $best) {
            [$best, $profile] = [$views, $id];
        }
    }
}
$profileRights = $byProfile[$profile] ?? [];
$tenant = isset($opt['tenant']) ? (string) $opt['tenant'] : '';
if (! isset($opt['tenant'])) {
    $stamps = array_count_values(array_filter(array_map(fn ($r) => (string) ($r['sub_institute_id'] ?? ''), $profileRights), fn ($s) => $s !== ''));
    arsort($stamps);
    $tenant = (string) (array_key_first($stamps) ?? '');
}

$print = function (array $served, string $title) use ($migration) {
    echo "\n$title\n";
    $shown = false;
    $walk = function (array $nodes, int $depth) use (&$walk, &$shown) {
        foreach ($nodes as $node) {
            $shown = true;
            printf(
                "%s%-4s %-34s %-34s %s\n",
                str_repeat('   ', $depth),
                (string) ($node['sort_order'] ?? ''),
                $node['label'],
                ($node['icon'] ?? '') !== '' && $node['icon'] !== null ? '[icon '.$node['icon'].']' : '',
                $node['access_link'] ?? ''
            );
            $walk($node['menus'] ?? $node['submenus'] ?? [], $depth + 1);
        }
    };
    foreach ($served as $module) {
        if (($module['access_link'] ?? null) === $migration::MODULE) {
            $walk([$module], 0);
        }
    }
    if (! $shown) {
        echo "   (the Organization module is not served to this role)\n";
    }
};

echo "\nModule row: id {$plan['root']['id']} '{$plan['root']['name']}' level {$plan['root']['level']}  ".$migration::MODULE."\n";
echo "Served to role $profile".($tenant !== '' ? " of organisation $tenant" : ' (no organisation stamp)').($profile === null ? ' (no role holds a right here)' : '')."\n";

if ($mode === 'tree') {
    $print($migration->served($menu, $profileRights, $tenant), 'AS SERVED NOW');
    echo "\nREAD-ONLY: nothing was written.\n";
    exit(0);
}

echo "\nPLAN: ".count($plan['changes']).' row(s) change, '.count($plan['in_place']).' already in place, '.count($plan['absent'])." link(s) not on this host\n";
$show = fn ($v) => $v === null ? 'none' : (is_string($v) ? '"'.$v.'"' : (string) $v);
foreach ($plan['changes'] as $change) {
    $parts = [];
    foreach ($change['to'] as $column => $to) {
        $parts[] = sprintf('%s %s -> %s', $column, $show($change['from'][$column]), $show($to));
    }
    printf("  %-6s id %-5s %-28s %s\n", $change['kind'], $change['id'], $change['menu_name'], implode('   ', $parts));
    if ($change['kind'] === 'folder') {
        echo "                                              (stays under the module row; status and rights untouched)\n";
    }
}
foreach ($plan['absent'] as $link) {
    echo "  not on this host, skipped: $link\n";
}
foreach ($plan['in_place'] as $link) {
    echo "  already in place: $link\n";
}
foreach ($plan['retired_present'] as $link) {
    echo "  still on this host (retired on 22 Dec 2026; the migration leaves it alone): $link\n";
}
foreach ($plan['notes'] as $note) {
    echo "  note: $note\n";
}

$after = $migration->applyChanges($menu, $plan['changes']);
$print($migration->served($menu, $profileRights, $tenant), 'BEFORE (as served today to that role)');
$print($migration->served($after, $profileRights, $tenant), 'AFTER (the same role, once the migration has run)');

$check = $migration->preflight($menu, $after, $rights);
echo "\nWHO WOULD LOSE OR NEWLY SEE AN ENTRY (the served menu replayed for {$check['pairs']} role and organisation pair(s), every module)\n";
echo '  would lose an entry: '.($check['lost'] === [] ? 'nobody' : count($check['lost']).' pair(s): the migration REFUSES')."\n";
foreach (array_slice($check['lost'], 0, 20) as $pair) {
    echo "    role {$pair['profile']}".($pair['tenant'] !== '' ? " of organisation {$pair['tenant']}" : '').': '.implode(', ', $pair['links'])."\n";
}
echo '  would newly see an entry: '.($check['revealed'] === [] ? 'nobody' : count($check['revealed']).' pair(s): the migration REFUSES unless ORG_SIDEBAR_ACCEPT_REVEALS=1')."\n";
foreach (array_slice($check['revealed'], 0, 20) as $pair) {
    echo "    role {$pair['profile']}".($pair['tenant'] !== '' ? " of organisation {$pair['tenant']}" : '').': '.implode(', ', $pair['links'])."\n";
}

echo "\nDRY RUN ONLY: nothing was written.\n";
