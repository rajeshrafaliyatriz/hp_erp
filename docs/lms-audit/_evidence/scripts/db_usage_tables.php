<?php
// READ-ONLY: is there any table that records page/menu/API usage? (needed for usage-ranked sidebar design)
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (['live'] as $c) {
    $names = [];
    foreach (['%log%', '%activity%', '%audit%', '%access%', '%visit%', '%hit%', '%request%', '%session%', '%token%'] as $p) {
        foreach (DB::connection($c)->select("SHOW TABLES LIKE '$p'") as $r) $names[] = array_values((array)$r)[0];
    }
    sort($names);
    echo "== $c: " . implode(', ', array_unique($names)) . "\n";
    foreach (array_unique($names) as $t) {
        if (preg_match('/(personal_access_tokens|api_audit|activity|access_log|audit_log|user_log|request_log)/i', $t)) {
            $cols = array_map(fn($x) => $x->Field, DB::connection($c)->select("SHOW COLUMNS FROM `$t`"));
            $n = DB::connection($c)->selectOne("SELECT COUNT(*) n FROM `$t`")->n;
            echo "   $t ($n rows): " . implode(',', array_slice($cols, 0, 14)) . "\n";
        }
    }
}
// individual rights on LMS menus
$R = json_decode(file_get_contents(__DIR__ . '/../db-live.json'), true);
echo "individual_rights_on_lms_menus (live): " . json_encode($R['individual_rights_on_lms_menus']) . "\n";
$R = json_decode(file_get_contents(__DIR__ . '/../db-mysql.json'), true);
echo "individual_rights_on_lms_menus (mysql): " . json_encode($R['individual_rights_on_lms_menus']) . "\n";
