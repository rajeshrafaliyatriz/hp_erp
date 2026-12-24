<?php

/**
 * Organization sidebar rehearsal: puts stand-in copies of the two menu tables on the LOCAL scratch database, so the migration can be run on something that is not a real host.
 *
 *   php rehearsal_stub.php create   makes tblmenumaster_g2g and tblgroupwise_rights_g2g (the real table names) with invented ids and the columns of the real tables; ABORTS if either table already exists
 *   php rehearsal_stub.php show     counts the rows
 *   php rehearsal_stub.php drop     drops both, but only when they are the stand-ins this file made (the Organization stand-in row is there and the menu table holds 40 rows or fewer)
 *
 * The data is modelled on the dev snapshot (docs/platform-services/shift-schedule/_evidence/db3/): one Organization module row, three folders, eight pages, one page that is not in the list, a second module;
 * six roles: an Administrator, an HR role, an Employee, two roles that would newly see an entry once the pages are flat, and one with duplicate rights rows. The ids are invented ON PURPOSE
 * (501, 510 ...): the real ones differ from host to host, and the migration must work without knowing any.
 *
 * CONNECTION: the environment of the command (OM_DB_HOST, OM_DB_PORT, OM_DB_NAME, OM_DB_USER, OM_DB_PASS). This file connects ONLY to 127.0.0.1 port 3399, database hp_erp_om; anything else is refused.
 */
if (PHP_SAPI !== 'cli') {
    exit(2);
}

$mode = $argv[1] ?? '';
if (! in_array($mode, ['create', 'show', 'drop'], true)) {
    fwrite(STDERR, "usage: php rehearsal_stub.php <create|show|drop>\n");
    exit(2);
}
if (getenv('OM_DB_HOST') !== '127.0.0.1' || getenv('OM_DB_PORT') !== '3399' || getenv('OM_DB_NAME') !== 'hp_erp_om') {
    fwrite(STDERR, "Refusing: this file only connects to 127.0.0.1 port 3399, database hp_erp_om (set OM_DB_HOST, OM_DB_PORT, OM_DB_NAME in the environment of the command).\n");
    exit(2);
}

$pdo = new PDO('mysql:host=127.0.0.1;port=3399;dbname=hp_erp_om;charset=utf8mb4', (string) getenv('OM_DB_USER'), (string) getenv('OM_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
echo 'server='.$pdo->query('SELECT VERSION() v')->fetch()['v'].' sql_mode='.$pdo->query('SELECT @@sql_mode m')->fetch()['m']."\n";

$exists = function (string $table) use ($pdo): bool {
    $s = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $s->execute([$table]);

    return (bool) $s->fetch();
};
$menuTable = 'tblmenumaster_g2g';
$rightsTable = 'tblgroupwise_rights_g2g';

if ($mode === 'show') {
    foreach ([$menuTable, $rightsTable] as $table) {
        echo $table.': '.($exists($table) ? $pdo->query("SELECT COUNT(*) n FROM `$table`")->fetch()['n'].' rows' : 'absent')."\n";
    }
    exit(0);
}

if ($mode === 'drop') {
    if (! $exists($menuTable) && ! $exists($rightsTable)) {
        echo "nothing to drop\n";
        exit(0);
    }
    if ($exists($menuTable)) {
        $n = (int) $pdo->query("SELECT COUNT(*) n FROM `$menuTable`")->fetch()['n'];
        $standIn = (int) $pdo->query("SELECT COUNT(*) n FROM `$menuTable` WHERE id = 501 AND access_link = '/module/organizational-management'")->fetch()['n'];
        if ($n > 40 || $standIn !== 1) {
            fwrite(STDERR, "REFUSED: $menuTable does not look like the stand-in this file made ($n rows, stand-in module row ".($standIn ? 'present' : 'missing').").\n");
            exit(1);
        }
    }
    $pdo->exec("DROP TABLE IF EXISTS `$rightsTable`");
    $pdo->exec("DROP TABLE IF EXISTS `$menuTable`");
    echo "dropped $rightsTable and $menuTable\n";
    exit(0);
}

// create
foreach ([$menuTable, $rightsTable] as $table) {
    if ($exists($table)) {
        fwrite(STDERR, "ABORTED: $table already exists on this database (not made by this file, or not dropped): nothing was created.\n");
        exit(1);
    }
}

$pdo->exec("CREATE TABLE `$menuTable` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `menu_name` varchar(255) NOT NULL,
    `parent_id` int NOT NULL DEFAULT 0,
    `level` int NULL,
    `page_type` varchar(50) NULL,
    `access_link` varchar(255) NULL,
    `icon` varchar(100) NULL,
    `status` tinyint NOT NULL DEFAULT 1,
    `sort_order` int NULL,
    `sub_institute_id` text NULL,
    `menu_type` varchar(50) NULL,
    `deleted_at` timestamp NULL DEFAULT NULL,
    `created_at` timestamp NULL DEFAULT NULL,
    `updated_at` timestamp NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE `$rightsTable` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `menu_id` bigint unsigned NOT NULL,
    `profile_id` bigint unsigned NOT NULL,
    `can_view` tinyint NOT NULL DEFAULT 0,
    `can_add` tinyint NOT NULL DEFAULT 0,
    `can_edit` tinyint NOT NULL DEFAULT 0,
    `can_delete` tinyint NOT NULL DEFAULT 0,
    `dashboard_right` tinyint NOT NULL DEFAULT 0,
    `is_mobile` tinyint NOT NULL DEFAULT 0,
    `sub_institute_id` varchar(20) NULL,
    `created_at` timestamp NULL DEFAULT NULL,
    `right_view` tinyint NULL,
    `right_add` tinyint NULL,
    `right_edit` tinyint NULL,
    `right_delete` tinyint NULL,
    `right_dashboard` tinyint NULL,
    PRIMARY KEY (`id`),
    KEY `menu_id` (`menu_id`),
    KEY `profile_id` (`profile_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$o = '/module/organizational-management';
$menu = [
    // id, name, parent, level, link, icon, sort, organisations the row is open to (null = everyone)
    [501, 'Organization', 0, 1, $o, 'mdi mdi-domain', 3, null],
    [510, 'Organization Setup', 501, 2, "$o/organization-setup", 'mdi mdi-cog-outline', 1, null],
    [511, 'Organization Profile', 510, 3, "$o/organization-setup/organization-profile", 'mdi mdi-domain', 1, null],
    [512, 'Department Management', 510, 3, "$o/organization-setup/department-management", 'mdi mdi-sitemap', 2, null],
    [513, 'Centers', 510, 3, "$o/organization-setup/centers", null, 3, null],
    [514, 'My Department Documents', 510, 3, "$o/organization-setup/my-department-documents", 'mdi mdi-file-document-outline', 4, '3,6'],
    [520, 'User Management', 501, 2, "$o/user-management", 'mdi mdi-account-group', 2, null],
    [521, 'Employee Directory', 520, 3, "$o/user-management/employee-directory", 'mdi mdi-account-box-outline', 1, null],
    [522, 'Role and Permissions', 520, 3, "$o/user-management/role-and-permissions", 'mdi mdi-shield-account', 2, null],
    [530, 'Compliance and Discipline', 501, 2, "$o/compliance-and-discipline", 'mdi mdi-scale-balance', 3, null],
    [531, 'Compliance Library', 530, 3, "$o/compliance-and-discipline/compliance-library", 'mdi mdi-book-open-variant', 1, null],
    [532, 'Disciplinary Library', 530, 3, "$o/compliance-and-discipline/disciplinary-library", 'mdi mdi-gavel', 2, null],
    [540, 'Org Chart', 501, 2, "$o/org-chart", null, 95, null],
    [601, 'Sales', 0, 1, '/module/crm', 'mdi mdi-cash-multiple', 4, null],
    [611, 'Leads', 601, 2, '/module/crm/marketing/leads', null, 10, null],
    [612, 'Opportunities', 601, 2, '/module/crm/sales/opportunities', null, 30, null],
];
$insert = $pdo->prepare("INSERT INTO `$menuTable` (id, menu_name, parent_id, level, page_type, access_link, icon, status, sort_order, sub_institute_id, menu_type, created_at, updated_at) VALUES (?, ?, ?, ?, 'page', ?, ?, 1, ?, ?, NULL, '2026-09-07 13:35:22', '2026-09-07 13:35:22')");
foreach ($menu as [$id, $name, $parent, $level, $link, $icon, $order, $organisations]) {
    $insert->execute([$id, $name, $parent, $level, $link, $icon, $order, $organisations]);
}

$grant = $pdo->prepare("INSERT INTO `$rightsTable` (menu_id, profile_id, can_view, can_add, can_edit, can_delete, sub_institute_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, '2026-09-07 13:35:22')");
$give = function (int $profile, array $menus, ?string $stamp, bool $full = false, int $view = 1) use ($grant) {
    foreach ($menus as $menuId) {
        $grant->execute([$menuId, $profile, $view, (int) $full, (int) $full, (int) $full, $stamp]);
    }
};
$everything = [501, 510, 511, 512, 513, 514, 520, 521, 522, 530, 531, 532, 540, 601, 611, 612];
$give(11, $everything, '6', true);                                       // 11 Administrator of organisation 6: everything
$give(12, [501, 510, 511, 512, 513, 514, 520, 521, 530, 531, 532], null);  // 12 HR manager: all but Role and Permissions and Org Chart; rows without an organisation stamp, as on most of live
$give(12, [501, 510, 513], '6');
$give(13, [501, 510, 511, 601, 611], '6');                               // 13 Employee: the profile page and Sales
$give(14, [501, 513], '7');                                              // 14 Team lead of organisation 7: View on the module and on Centers, none on Organization Setup: would NEWLY SEE Centers
$give(15, [501, 530], '6');                                              // 15 View on the module and on a folder, none on its pages: would newly see the module (with the folder drawn as a page)
$give(16, [501, 520], '6');                                              // 16 duplicate rights rows: the one stamped with the organisation wins
$grant->execute([521, 16, 0, 0, 0, 0, null]);
$grant->execute([521, 16, 1, 0, 0, 0, '6']);
$grant->execute([522, 16, 1, 0, 0, 0, '6']);
$grant->execute([522, 16, 0, 0, 0, 0, null]);

echo 'created '.$menuTable.' ('.$pdo->query("SELECT COUNT(*) n FROM `$menuTable`")->fetch()['n'].' rows) and '.$rightsTable.' ('.$pdo->query("SELECT COUNT(*) n FROM `$rightsTable`")->fetch()['n']." rows)\n";
