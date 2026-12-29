"""Makes w4_rehearse_multi.php and w4_rehearse_data.php from the two rehearsal tools of 26 Dec 2026 (../../tools/rehearse_live_multi.php and rehearse_live_data.php): the same rehearsal, but
  - the label (dev or live) is the FIRST argument and the host's address must match it before anything is done;
  - the scratch back-end tree is the code (the wave 4 migrations are there);
  - a metadata-lock wait longer than 20 seconds is an error instead of a hang on a busy host.
Raw strings only (no backslash is typed by hand)."""
import os

HERE = os.path.dirname(os.path.abspath(__file__))
TOOLS = os.path.join(HERE, '..', '..', 'tools')

CHDIR_OLD = "chdir('C:/Users/MILAN/Downloads/hp_erp');"
CHDIR_NEW = "chdir('D:/dev/w1-scratch/hp_erp');"

LABEL_BLOCK = r"""$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) {
    fwrite(STDERR, "the first argument must be dev or live\n");
    exit(2);
}
$argv = array_merge([$argv[0]], array_slice($argv, 2));
"""

CONN_BLOCK = r"""$connection = $label === 'live' ? 'live' : 'mysql';
$cfg = config('database.connections.' . $connection);
echo "label {$label}, connection {$connection} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
DB::setDefaultConnection($connection);
DB::statement('SET SESSION lock_wait_timeout = 20');
"""

CONN_OLD = r"""$cfg = config('database.connections.live');
echo "connection live -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
DB::setDefaultConnection('live');
"""


def make(source_name, target_name, file_line_old, patch_sum=False):
    text = open(os.path.join(TOOLS, source_name), encoding='utf-8').read()
    assert text.count(CHDIR_OLD) == 1, 'chdir anchor in ' + source_name
    assert text.count(CONN_OLD) == 1, 'connection anchor in ' + source_name
    assert text.count(file_line_old) == 1, 'file anchor in ' + source_name
    text = text.replace(CHDIR_OLD, CHDIR_NEW)
    text = text.replace(file_line_old, LABEL_BLOCK + file_line_old)
    text = text.replace(CONN_OLD, CONN_BLOCK)
    if patch_sum:
        assert text.count(SUM_OLD) == 1, 'checksum anchor'
        text = text.replace(SUM_OLD, SUM_NEW)
    text = text.replace('on the live database', 'on a shared host (dev or live, the first argument)')
    open(os.path.join(HERE, target_name), 'w', encoding='utf-8', newline='\n').write(text)
    print('made', target_name, len(text), 'bytes')



SUM_OLD = r"""$sum = function (string $table): string {
    $row = (array) DB::selectOne("CHECKSUM TABLE `$table`");

    return (string) ($row['Checksum'] ?? end($row));
};
"""

SUM_NEW = r"""$ignoreTimestamps = getenv('W4_IGNORE_TIMESTAMPS') === '1';
$sum = function (string $table) use ($ignoreTimestamps): string {
    if (! $ignoreTimestamps) {
        $row = (array) DB::selectOne("CHECKSUM TABLE `$table`");

        return (string) ($row['Checksum'] ?? end($row));
    }
    // W4_IGNORE_TIMESTAMPS=1: the same question without the two timestamp columns, "did a second run change anything but a timestamp?"
    $columns = array_values(array_filter(array_map(fn ($c) => $c->Field, DB::select("SHOW COLUMNS FROM `$table`")), fn ($c) => ! in_array($c, ['updated_at', 'created_at'], true)));
    $parts = implode(', ', array_map(fn ($c) => "IFNULL(`$c`, '~')", $columns));
    $row = DB::selectOne("SELECT COUNT(*) AS n, IFNULL(SUM(CRC32(CONCAT_WS('|', $parts))), 0) AS s FROM `$table`");

    return 'no-timestamps:' . $row->n . ':' . $row->s;
};
"""

make('rehearse_live_multi.php', 'w4_rehearse_multi.php', "$file = $argv[1] ?? '';")
make('rehearse_live_data.php', 'w4_rehearse_data.php', "$file = $argv[1] ?? '';", patch_sum=True)
