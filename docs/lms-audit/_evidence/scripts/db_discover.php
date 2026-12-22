<?php
// READ-ONLY discovery: which LMS-ish tables exist on each connection. Only SHOW / SELECT.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$pat = ['lms\_%', 'course%', '%\_course%', 'g2g\_simulation%', 'capability\_course%', 'chapter\_master', 'content\_master',
        'sub\_std\_map', 'question\_paper', 'g2g\_event%', 'tblmenumaster\_g2g', 'tblgroupwise\_rights\_g2g', 'tblindividual%rights%',
        'ai\_course%', 'suggested\_course', 'migrations', '%certificat%', 'quiz%', 'tbluserprofile%', 'tblprofile%', 'hrms\_departments'];
foreach (['mysql', 'live'] as $c) {
    $found = [];
    foreach ($pat as $p) {
        foreach (DB::connection($c)->select("SHOW TABLES LIKE '$p'") as $row) {
            $found[] = array_values((array)$row)[0];
        }
    }
    $found = array_values(array_unique($found));
    sort($found);
    echo "== $c (" . count($found) . ")\n" . implode(', ', $found) . "\n";
}
