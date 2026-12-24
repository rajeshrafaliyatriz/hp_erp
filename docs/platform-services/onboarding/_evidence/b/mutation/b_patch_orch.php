<?php
$f = __DIR__ . '/b_run_mutations.sh';
$s = file_get_contents($f);
$s = str_replace("IDS=\"\$@\"\n", "IDS=\"\$@\"\nmkdir -p \$DIR/out \$DIR/backup\n", $s, $c1);
$s = str_replace("  summary=\$(grep -E \"^(OK \(|Tests: )\" \$DIR/out/\$id.txt | tail -1)\n", "  summary=\$(grep -E \"^(OK \(|Tests: )\" \$DIR/out/\$id.txt 2>/dev/null | tail -1)\n  [ -z \"\$summary\" ] && summary=\"NO TEST COUNT: INVALID RUN\"\n", $s, $c2);
file_put_contents($f, $s);
echo "$c1 $c2\n";
