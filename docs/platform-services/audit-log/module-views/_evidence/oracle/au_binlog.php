<?php
/**
 * AuBinlog: ask the DATABASE ENGINE what a piece of work changed (21 Dec 2026, track O of the module-wise Audit Log).
 *
 * A library, not a test. It never writes to the database. Load it after the application is bootstrapped:
 *
 *     require __DIR__ . '/au_binlog.php';
 *     AuBinlog::attach();                 // once, right after bootstrap (tags this process's connections, starts the GTID recorder)
 *     $mark = AuBinlog::mark();           // binlog file + position, now
 *     ... real work through the real application (in-process kernel->handle) ...
 *     $slice = AuBinlog::since($mark);    // the transactions of THIS process between the mark and now, read back from the binlog
 *
 * WHAT THE ENGINE GIVES US (verified 21 Dec on the dev server, MariaDB 10.11.9: log_bin=ON, binlog_format=ROW, binlog_row_image=FULL, annotate_row_events=ON)
 *
 *   - The dev_db user may SHOW MASTER STATUS / SHOW BINARY LOGS and read the log with `mysqlbinlog --read-from-remote-server`.
 *   - THE BRIEF'S PREMISE "every transaction's Query event carries thread_id=" IS FALSE on this server: MariaDB 10.11 writes a transactional group as
 *     GTID event + Annotate_rows + Table_map + rows + Xid, with NO `Query BEGIN` event, so there is no thread_id in it (16 of 16 groups in the first sample had none).
 *     thread_id appears only on Query events (DDL, non-transactional groups). This library therefore attributes by THREE independent marks and says which one applied:
 *       1. `server_id` tag: attach() makes every connection of this PHP process run `SET @@session.server_id = <tag>` at connect time (PDO init command, so it also survives
 *          a reconnect). The tag is the `server id` in the header of every event of the group and the middle part of its GTID (0-<tag>-<seq>). dev_db has ALL PRIVILEGES.
 *          Footprint: the server's gtid_binlog_state gains one entry `0-<tag>-<n>`. The tag is a FIXED number, so there is only ever one such entry.
 *       2. GTID recorder: after every write statement and every commit this process runs on any connection, `SELECT @@last_gtid` (the GTID of the last group THIS SESSION
 *          committed) is read and remembered. A group whose GTID is in the set is ours even if the tag failed (raw PDO use, a connection made before attach()).
 *       3. thread_id: the CONNECTION_ID() of every connection of this process, matched against `thread_id=` where a Query event has one.
 *     A group is "mine" if ANY of the three says so; `attributed_by` lists which, and a disagreement (tag says mine, GTID recorder does not) is reported as a warning.
 *
 * NEVER SILENT: any failure (mysqlbinlog missing, non-zero exit, a slice that does not reach the end position, a non-empty slice that parsed to nothing) throws AuBinlogError.
 * "No changes" is only ever reported when the slice was read completely and contained no group of this process.
 *
 * SECRETS: the password is read from the application's own DB config, handed to mysqlbinlog through a temporary --defaults-extra-file (never on a command line, never
 * printed), and scrubbed from any error text. Values of columns named like password/token/secret/otp/api key are masked, and so are such values in the annotate SQL.
 * Rows of OTHER sessions are never stored: only a tally (count, server ids, table names) is kept for them.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

if (!class_exists('AuBinlogError')) {
    final class AuBinlogError extends RuntimeException
    {
    }
}

if (!class_exists('AuBinlog')) {
    final class AuBinlog
    {
        /** A fixed, unusual server id (the highest legal value is 4294967295). One fixed value = one extra entry in the server's gtid state, ever. */
        public const DEFAULT_SERVER_ID = 2099701000;
        public const SQL_LIMIT = 300;
        public const VALUE_LIMIT = 100;
        /** Column names whose values are never shown. */
        public const SENSITIVE = '/(pass(word|wd)?|token|secret|otp|api[_-]?key|credential|authorization|remember_me|hash)/i';

        private static bool $attached = false;
        private static bool $tagOn = false;
        private static int $serverId = self::DEFAULT_SERVER_ID;
        /** @var array<int, array{0:float,1:string,2:int}> every GTID read back from a connection of this process: [time, gtid, connection id] */
        private static array $gtidLog = [];
        private static array $columnCache = [];

        // ------------------------------------------------------------------------------------------------------------------------------------------------ setup

        /**
         * @param bool $tag false = do not change server_id (attribution then rests on the GTID recorder and thread ids only)
         */
        public static function attach(bool $tag = true, ?int $serverId = null): array
        {
            if (self::$attached) {
                return self::describe();
            }
            self::$serverId = $serverId ?? self::DEFAULT_SERVER_ID;
            $name = config('database.default');
            if (config("database.connections.$name.driver") !== 'mysql') {
                throw new AuBinlogError("the default connection '$name' is not a MySQL/MariaDB connection");
            }
            if ($tag) {
                $options = (array) config("database.connections.$name.options", []);
                $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET @@session.server_id=' . self::$serverId;
                config(["database.connections.$name.options" => $options]);
                DB::reconnect($name); // same Connection objects (the cache, queue and session stores hold them), a fresh PDO made from the NEW config; later reconnects use it too
            }
            self::$tagOn = $tag;
            self::$attached = true;

            DB::listen(static function (QueryExecuted $e): void {
                if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate|rename|call|load|lock|grant|revoke|optimize)\b/i', $e->sql)) {
                    self::recordGtid($e->connection);
                }
            });
            Event::listen(TransactionCommitted::class, static function (TransactionCommitted $e): void {
                self::recordGtid($e->connection);
            });

            $row = DB::connection($name)->selectOne('SELECT @@server_id AS s, @@log_bin AS l, @@binlog_format AS f, @@binlog_annotate_row_events AS a, @@binlog_row_image AS i');
            if ($tag && (int) $row->s !== self::$serverId) {
                throw new AuBinlogError('the server_id tag did not take: the session reports ' . $row->s);
            }
            if (!(int) $row->l || strtoupper((string) $row->f) !== 'ROW') {
                throw new AuBinlogError('the server does not have log_bin=ON with binlog_format=ROW (log_bin=' . $row->l . ', format=' . $row->f . ')');
            }

            return self::describe();
        }

        public static function describe(): array
        {
            $row = DB::connection()->selectOne('SELECT @@server_id AS session_server_id, CONNECTION_ID() AS connection_id, @@binlog_format AS format, @@binlog_row_image AS row_image, @@binlog_annotate_row_events AS annotate, @@version AS version');

            return ['tag_enabled' => self::$tagOn, 'tag' => self::$serverId, 'session_server_id' => (int) $row->session_server_id, 'connection_id' => (int) $row->connection_id,
                'binlog_format' => $row->format, 'row_image' => $row->row_image, 'annotate_rows' => (bool) $row->annotate, 'server_version' => $row->version];
        }

        public static function tag(): int
        {
            return self::$serverId;
        }

        /** CONNECTION_ID() of every connection this process has open (resolved connections with a live PDO). */
        public static function connectionIds(): array
        {
            $ids = [];
            foreach (DB::getConnections() as $name => $connection) {
                try {
                    $pdo = $connection->getRawPdo();
                    if ($pdo instanceof PDO) {
                        $ids[$name] = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
                    }
                } catch (Throwable) {
                    $ids[$name] = null;
                }
            }

            return $ids;
        }

        private static function recordGtid($connection): void
        {
            try {
                $pdo = $connection->getRawPdo();
                if (!$pdo instanceof PDO) {
                    return;
                }
                $row = $pdo->query('SELECT @@last_gtid, CONNECTION_ID()')->fetch(PDO::FETCH_NUM);
                if ($row && $row[0] !== null && $row[0] !== '') {
                    foreach (explode(',', (string) $row[0]) as $gtid) {
                        self::$gtidLog[] = [microtime(true), trim($gtid), (int) $row[1]];
                    }
                }
            } catch (Throwable) {
                // the recorder is a cross-check; the server_id tag is the primary mark
            }
        }

        // ------------------------------------------------------------------------------------------------------------------------------------------------ mark / since

        public static function mark(): array
        {
            self::assertAttached();
            $status = DB::connection()->selectOne('SHOW MASTER STATUS');
            if (!$status) {
                throw new AuBinlogError('SHOW MASTER STATUS returned nothing: the binary log is off or this user may not read it');
            }

            return ['file' => $status->File, 'pos' => (int) $status->Position, 'gtid_index' => count(self::$gtidLog), 'at' => microtime(true), 'tag' => self::$serverId, 'tag_enabled' => self::$tagOn,
                'connection_ids' => array_values(array_filter(self::connectionIds()))];
        }

        /**
         * Read the binary log from $mark to its current end and return the groups (transactions) of THIS process.
         *
         * @param array $options 'override_tag' => int to attribute by a different server id (used by the proofs); 'values' => bool keep after-images of every row
         */
        public static function since(array $mark, array $options = []): array
        {
            self::assertAttached();
            foreach (DB::getConnections() as $connection) { // one last read of each connection's last GTID, in case a write bypassed the query events
                self::recordGtid($connection);
            }
            $threads = array_values(array_filter(array_unique(array_merge($mark['connection_ids'] ?? [], array_values(array_filter(self::connectionIds()))))));
            $gtids = [];
            foreach (array_slice(self::$gtidLog, (int) $mark['gtid_index']) as [, $gtid]) {
                $gtids[$gtid] = true;
            }
            $tag = $options['override_tag'] ?? ($mark['tag_enabled'] ? $mark['tag'] : null);

            $end = DB::connection()->selectOne('SHOW MASTER STATUS');
            if (!$end) {
                throw new AuBinlogError('SHOW MASTER STATUS returned nothing at the end of the slice');
            }
            $names = array_map(static fn ($r) => $r->Log_name, DB::connection()->select('SHOW BINARY LOGS'));
            if (!in_array($mark['file'], $names, true)) {
                throw new AuBinlogError("the binary log file {$mark['file']} no longer exists on the server (purged): the slice cannot be read");
            }
            $files = array_values(array_filter($names, static fn ($n) => strcmp($n, $mark['file']) >= 0 && strcmp($n, $end->File) <= 0));
            if (!$files || $files[0] !== $mark['file'] || end($files) !== $end->File) {
                throw new AuBinlogError('could not list the binary log files between ' . $mark['file'] . ' and ' . $end->File);
            }
            $stop = (int) $end->Position;
            if ($end->File === $mark['file'] && $stop < $mark['pos']) {
                throw new AuBinlogError("the end position {$stop} is before the mark {$mark['pos']}");
            }

            $parsed = self::readLog($files, (int) $mark['pos'], $stop, $tag, $threads, $gtids, $options);
            $transactions = self::finish($parsed['mine'], $options);

            $warnings = $parsed['warnings'];
            foreach ($transactions as $t) {
                if ($tag !== null && in_array('server_id', $t['attributed_by'], true) && !in_array('gtid', $t['attributed_by'], true) && !$t['ddl']) {
                    $warnings[] = "group {$t['gtid']} carries this process's server id but its GTID was not seen by the recorder (a write that bypassed Laravel's query events?)";
                }
            }

            return [
                'mark' => ['file' => $mark['file'], 'pos' => (int) $mark['pos']],
                'end' => ['file' => $end->File, 'pos' => $stop],
                'files_read' => $files,
                'complete' => $parsed['complete'],
                'events_parsed' => $parsed['events'],
                'attribution' => ['server_id_tag' => $tag, 'connection_ids' => $threads, 'gtids_recorded' => count($gtids)],
                'transactions' => $transactions,
                'foreign' => ['groups' => $parsed['foreign_groups'], 'server_ids' => $parsed['foreign_servers'], 'tables' => $parsed['foreign_tables'], 'watched' => $parsed['foreign_watched']],
                'warnings' => $warnings,
            ];
        }

        // ------------------------------------------------------------------------------------------------------------------------------------------------ mysqlbinlog

        private static function binlogPath(): string
        {
            $path = getenv('AU_MYSQLBINLOG') ?: 'C:\\xampp\\mysql\\bin\\mysqlbinlog.exe';
            if (!is_file($path)) {
                throw new AuBinlogError('mysqlbinlog was not found at ' . $path . ' (set AU_MYSQLBINLOG)');
            }

            return $path;
        }

        private static function readLog(array $files, int $start, int $stop, ?int $tag, array $threads, array $gtids, array $options): array
        {
            $name = config('database.default');
            $cfg = config("database.connections.$name");
            $password = (string) ($cfg['password'] ?? '');
            $extra = tempnam(sys_get_temp_dir(), 'aub');
            $errFile = tempnam(sys_get_temp_dir(), 'aue');
            $quote = static fn (string $v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
            file_put_contents($extra, "[client]\nhost=" . $quote((string) $cfg['host']) . "\nport=" . (int) $cfg['port'] . "\nuser=" . $quote((string) $cfg['username']) . "\npassword=" . $quote($password) . "\n");
            @chmod($extra, 0600);

            $command = array_merge([self::binlogPath(), '--defaults-extra-file=' . $extra, '--read-from-remote-server', '--verbose', '--base64-output=decode-rows',
                '--start-position=' . $start, '--stop-position=' . $stop], $files);

            $process = null;
            try {
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes);
                if (!is_resource($process)) {
                    throw new AuBinlogError('could not start mysqlbinlog');
                }
                $result = self::parse($pipes[1], $stop, $tag, $threads, $gtids, $options);
                fclose($pipes[1]);
                $code = proc_close($process);
                $process = null;
                if ($code !== 0) {
                    $stderr = trim((string) @file_get_contents($errFile));
                    throw new AuBinlogError('mysqlbinlog exited with code ' . $code . ': ' . substr(str_replace($password, '***', $stderr), 0, 400));
                }
                // completeness: the last event read must end exactly at the stop position (the position came from SHOW MASTER STATUS, so it is an event boundary)
                if ($stop > $start || count($files) > 1) {
                    if ($result['events'] === 0) {
                        throw new AuBinlogError("mysqlbinlog exit 0 but no events were parsed for a non-empty slice ({$files[0]}:{$start} .. {$stop})");
                    }
                }
                if ($result['last_end_pos'] !== $stop && !($result['events'] === 0 && $stop === $start)) {
                    $result['warnings'][] = "the last event read ends at {$result['last_end_pos']}, not at the stop position {$stop}";
                    $result['complete'] = false;
                }
                if (!$result['complete']) {
                    throw new AuBinlogError('the binary log slice is not complete: ' . implode('; ', $result['warnings']));
                }

                return $result;
            } finally {
                if (is_resource($process)) {
                    proc_terminate($process);
                }
                @unlink($extra);
                @unlink($errFile);
            }
        }

        // ------------------------------------------------------------------------------------------------------------------------------------------------ parser

        private static function parse($stream, int $stop, ?int $tag, array $threads, array $gtids, array $options): array
        {
            $threadSet = array_flip($threads);
            $out = ['mine' => [], 'foreign_groups' => 0, 'foreign_servers' => [], 'foreign_tables' => [], 'events' => 0, 'last_end_pos' => 0, 'complete' => true, 'warnings' => [], 'foreign_watched' => []];
            $watch = array_values(array_filter((array) ($options['watch_sql'] ?? []), 'strlen')); // markers to look for in OTHER sessions' annotate SQL (a proof aid; nothing else of theirs is kept)
            $cur = null;       // the group being read
            $event = '';       // the event type the following lines belong to
            $queryText = [];
            $row = null;       // the row image being read
            $side = null;
            $headerRe = '/^#(\d{6}\s+\d{1,2}:\d{2}:\d{2}) server id (\d+)\s+end_log_pos (\d+)\s+(?:CRC32 0x[0-9a-fA-F]+\s+)?(.*)$/';

            $flushRow = static function () use (&$row, &$cur) {
                if ($row !== null && $cur !== null && $cur['mine']) {
                    $cur['rows'][] = $row;
                }
                $row = null;
            };
            $flushQuery = static function () use (&$queryText, &$cur, &$event, &$out) {
                if ($event === 'Query' && $cur !== null) {
                    $text = trim(implode("\n", $queryText));
                    if ($text !== '' && !preg_match('/^(BEGIN|COMMIT|ROLLBACK|START TRANSACTION)$/i', $text)) {
                        if ($cur['mine']) {
                            $cur['ddl'][] = self::maskSql($text);
                        }
                    }
                    if (preg_match('/^COMMIT$/i', $text)) {
                        $cur['committed'] = true;
                    }
                }
                $queryText = [];
            };
            $closeGroup = static function () use (&$cur, &$out, &$row, $flushRow) {
                $flushRow();
                if ($cur === null) {
                    return;
                }
                if ($cur['mine']) {
                    $out['mine'][] = $cur;
                } else {
                    $out['foreign_groups']++;
                    $out['foreign_servers'][$cur['server_id']] = ($out['foreign_servers'][$cur['server_id']] ?? 0) + 1;
                    if ($cur['watched']) {
                        $out['foreign_watched'][] = ['gtid' => $cur['gtid'], 'server_id' => $cur['server_id'], 'tables' => array_keys($cur['tables_seen']), 'markers' => array_keys($cur['watched'])];
                    }
                    foreach (array_keys($cur['tables_seen']) as $t) {
                        $out['foreign_tables'][$t] = ($out['foreign_tables'][$t] ?? 0) + 1;
                    }
                }
                $cur = null;
            };

            while (($line = fgets($stream)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                if ($line[0] === '#') {
                    if (strncmp($line, '### ', 4) === 0) {
                        if ($cur === null || !$cur['mine']) {
                            continue; // other sessions' row data is never read, let alone kept
                        }
                        $text = substr($line, 4);
                        if (preg_match('/^(INSERT INTO|UPDATE|DELETE FROM) `(.+?)`\.`(.+?)`$/', $text, $m)) {
                            $flushRow();
                            $op = ['INSERT INTO' => 'INSERT', 'UPDATE' => 'UPDATE', 'DELETE FROM' => 'DELETE'][$m[1]];
                            $row = ['db' => $m[2], 'table' => $m[3], 'op' => $op, 'where' => [], 'set' => [], 'stmt' => count($cur['stmts']) - 1];
                            $side = $op === 'INSERT' ? 'set' : 'where';
                            if ($cur['stmts']) {
                                $cur['stmts'][count($cur['stmts']) - 1]['tables'][$m[2] . '.' . $m[3]] = true;
                            }
                        } elseif ($text === 'WHERE') {
                            $side = 'where';
                        } elseif ($text === 'SET') {
                            $side = 'set';
                        } elseif ($row !== null && preg_match('/^\s+@(\d+)=(.*)$/', $text, $m)) {
                            $row[$side][(int) $m[1]] = $m[2];
                        }
                        continue;
                    }
                    if (strncmp($line, '#Q> ', 4) === 0) {
                        if ($cur !== null && $cur['mine'] && $cur['stmts']) {
                            $cur['stmts'][count($cur['stmts']) - 1]['sql'] .= (($cur['stmts'][count($cur['stmts']) - 1]['sql'] !== '') ? "\n" : '') . substr($line, 4);
                        } elseif ($cur !== null && !$cur['mine'] && $watch) {
                            foreach ($watch as $w) {
                                if (str_contains($line, $w)) {
                                    $cur['watched'][$w] = true;
                                }
                            }
                        }
                        continue;
                    }
                    if (preg_match($headerRe, $line, $m)) {
                        $flushQuery();
                        $flushRow();
                        $out['events']++;
                        $serverId = (int) $m[2];
                        $endPos = (int) $m[3];
                        $desc = $m[4];
                        if ($endPos > 0) {
                            $out['last_end_pos'] = $endPos;
                        }
                        $event = '';
                        if (preg_match('/^GTID (\d+-\d+-\d+)\b(.*)$/', $desc, $g)) {
                            $closeGroup();
                            $by = [];
                            if ($tag !== null && $serverId === $tag) {
                                $by[] = 'server_id';
                            }
                            if (isset($gtids[$g[1]])) {
                                $by[] = 'gtid';
                            }
                            $cur = ['gtid' => $g[1], 'server_id' => $serverId, 'kind' => trim($g[2]) ?: 'trans', 'end_pos' => $endPos, 'time' => $m[1], 'mine' => (bool) $by, 'attributed_by' => $by,
                                'threads' => [], 'stmts' => [], 'rows' => [], 'ddl' => [], 'tables_seen' => [], 'committed' => false, 'xid' => null, 'statement_format' => false, 'watched' => []];
                            $event = 'GTID';
                        } elseif ($cur !== null && str_starts_with($desc, 'Query')) {
                            $event = 'Query';
                            $queryText = [];
                            if (preg_match('/thread_id=(\d+)/', $desc, $t)) {
                                $cur['threads'][] = (int) $t[1];
                                if (isset($threadSet[(int) $t[1]]) && !in_array('thread_id', $cur['attributed_by'], true)) {
                                    $cur['attributed_by'][] = 'thread_id';
                                    $cur['mine'] = true;
                                }
                            }
                        } elseif ($cur !== null && str_starts_with($desc, 'Annotate_rows')) {
                            $event = 'Annotate';
                            if ($cur['mine']) {
                                $cur['stmts'][] = ['sql' => '', 'tables' => []];
                            }
                        } elseif ($cur !== null && preg_match('/^Table_map: `(.+?)`\.`(.+?)` mapped/', $desc, $t)) {
                            $cur['tables_seen'][$t[1] . '.' . $t[2]] = true;
                            $event = 'Table_map';
                        } elseif ($cur !== null && preg_match('/^(Write|Update|Delete)_rows/', $desc)) {
                            $event = 'Rows';
                        } elseif ($cur !== null && preg_match('/^Xid = (\d+)/', $desc, $x)) {
                            $cur['xid'] = (int) $x[1];
                            $cur['committed'] = true;
                            $cur['end_pos'] = $endPos;
                            $closeGroup();
                        } else {
                            $event = $desc;
                        }
                        if ($cur !== null) {
                            $cur['end_pos'] = $endPos ?: $cur['end_pos'];
                        }
                    }
                    continue; // "# at 123", "# Number of rows: 1" and the like
                }
                // a plain line: the text of a Query event
                if ($event === 'Query') {
                    if (preg_match('/^(SET (TIMESTAMP|@@session|@@SESSION|@OLD)|\/\*!|DELIMITER|use `)/', $line) || $line === '/*!*/;') {
                        continue;
                    }
                    $queryText[] = preg_replace('/\/\*!\*\/;?$/', '', $line);
                } elseif ($event === 'GTID') {
                    if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE)\b/i', $line) && $cur !== null && $cur['mine']) {
                        $cur['statement_format'] = true;
                    }
                }
            }
            $flushQuery();
            $closeGroup();
            if ($out['events'] === 0) {
                $out['last_end_pos'] = $stop; // nothing to read is only legitimate when start == stop; readLog() checks that
            }

            return $out;
        }

        // ------------------------------------------------------------------------------------------------------------------------------------------------ post-processing

        private static function finish(array $groups, array $options): array
        {
            $needed = [];
            foreach ($groups as $g) {
                foreach ($g['rows'] as $r) {
                    $needed[$r['db'] . '.' . $r['table']] = true;
                }
            }
            self::loadColumns(array_keys($needed));

            $result = [];
            foreach ($groups as $i => $g) {
                $tables = [];
                $rows = [];
                foreach ($g['rows'] as $r) {
                    $key = $r['db'] . '.' . $r['table'];
                    $info = self::$columnCache[$key] ?? null;
                    $names = $info['names'] ?? [];
                    $label = static fn (int $pos) => $names[$pos] ?? ('@' . $pos);
                    $before = [];
                    $after = [];
                    foreach ($r['where'] as $pos => $raw) {
                        $before[$label($pos)] = self::cell($label($pos), $raw);
                    }
                    foreach ($r['set'] as $pos => $raw) {
                        $after[$label($pos)] = self::cell($label($pos), $raw);
                    }
                    $image = $r['op'] === 'DELETE' ? $before : $after;
                    $pkColumns = $info['pk'] ?? [];
                    if (!$pkColumns && $names) {
                        $pkColumns = [reset($names)];
                    }
                    $pk = [];
                    foreach ($pkColumns as $c) {
                        $pk[$c] = $image[$c] ?? ($before[$c] ?? null);
                    }
                    $changed = [];
                    if ($r['op'] === 'UPDATE') { // compared on the RAW cells, so a changed secret is still listed as changed (its value stays masked)
                        foreach ($r['set'] as $pos => $rawAfter) {
                            if (($r['where'][$pos] ?? null) !== $rawAfter) {
                                $changed[] = $label($pos);
                            }
                        }
                    }
                    $tables[$key][$r['op']] = ($tables[$key][$r['op']] ?? 0) + 1;
                    $detail = ['table' => $r['table'], 'db' => $r['db'], 'op' => $r['op'], 'pk' => $pk, 'pk_columns' => $pkColumns, 'changed' => $changed, 'stmt' => $r['stmt']];
                    if ($r['op'] !== 'DELETE') {
                        $detail['values'] = $after;
                    } else {
                        $detail['values'] = $before;
                    }
                    if ($r['op'] === 'UPDATE') {
                        $detail['before'] = array_intersect_key($before, array_flip($changed));
                    }
                    $detail['values'] = array_slice($detail['values'], 0, 40, true);
                    $rows[] = $detail;
                }
                $stmts = [];
                foreach ($g['stmts'] as $s) {
                    $stmts[] = ['sql' => self::truncate(self::maskSql($s['sql']), self::SQL_LIMIT), 'tables' => array_keys($s['tables'])];
                }
                $result[] = [
                    'index' => $i, 'gtid' => $g['gtid'], 'server_id' => $g['server_id'], 'kind' => $g['kind'], 'time' => $g['time'], 'end_pos' => $g['end_pos'],
                    'attributed_by' => $g['attributed_by'], 'thread_ids' => $g['threads'], 'xid' => $g['xid'], 'committed' => $g['committed'], 'statement_format' => $g['statement_format'],
                    'ddl' => $g['ddl'], 'tables' => $tables, 'statements' => $stmts, 'rows' => $rows,
                ];
            }

            return $result;
        }

        private static function loadColumns(array $qualified): void
        {
            $byDb = [];
            foreach ($qualified as $q) {
                if (!isset(self::$columnCache[$q])) {
                    [$db, $table] = explode('.', $q, 2);
                    $byDb[$db][] = $table;
                }
            }
            foreach ($byDb as $db => $tables) {
                $marks = implode(',', array_fill(0, count($tables), '?'));
                $rows = DB::select("SELECT TABLE_NAME t, COLUMN_NAME c, ORDINAL_POSITION p, COLUMN_KEY k FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ($marks) ORDER BY TABLE_NAME, ORDINAL_POSITION", array_merge([$db], $tables));
                foreach ($rows as $r) {
                    $q = $db . '.' . $r->t;
                    self::$columnCache[$q]['names'][(int) $r->p] = $r->c;
                    if ($r->k === 'PRI') {
                        self::$columnCache[$q]['pk'][] = $r->c;
                    }
                }
                foreach ($tables as $t) {
                    self::$columnCache[$db . '.' . $t] ??= ['names' => [], 'pk' => []];
                }
            }
        }

        // ------------------------------------------------------------------------------------------------------------------------------------------------ values and masking

        /** One cell of a row image as printed by mysqlbinlog -v: NULL, a number, or a quoted string with backslash escapes. Masked by column name, truncated. */
        private static function cell(string $column, string $raw): ?string
        {
            if ($raw === 'NULL') {
                return null;
            }
            if (preg_match(self::SENSITIVE, $column)) {
                return '***masked***';
            }
            if (strlen($raw) >= 2 && $raw[0] === "'" && substr($raw, -1) === "'") {
                $raw = strtr(substr($raw, 1, -1), ['\\\\' => '\\', "\\'" => "'", '\\"' => '"', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\0' => "\0"]);
            }

            return self::truncate($raw, self::VALUE_LIMIT);
        }

        public static function truncate(string $s, int $n): string
        {
            return strlen($s) > $n ? substr($s, 0, $n) . '...[' . (strlen($s) - $n) . ' more]' : $s;
        }

        /** Mask secret-looking values in annotate SQL. Conservative: an INSERT that lists a sensitive column has its whole VALUES clause replaced. */
        public static function maskSql(string $sql): string
        {
            $word = '(?:pass(?:word|wd)?|token|secret|otp|api[_-]?key|credential|authorization|remember_me|hash)';
            if (!preg_match('/' . $word . '/i', $sql)) {
                return $sql;
            }
            if (preg_match('/^\s*(insert|replace)\b(.*?)\bvalues\b/is', $sql, $m) && preg_match('/' . $word . '/i', $m[2])) {
                return substr($sql, 0, strlen($m[0])) . ' (...masked: this statement carries a sensitive column)';
            }

            return preg_replace('/(`?\w*' . $word . '\w*`?\s*=\s*)(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[^,\s)]+)/i', "\$1'***'", $sql);
        }

        private static function assertAttached(): void
        {
            if (!self::$attached) {
                throw new AuBinlogError('AuBinlog::attach() has not been called');
            }
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------- CLI self-test
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require __DIR__ . '/../../../../../../vendor/autoload.php';
    $app = require_once __DIR__ . '/../../../../../../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    try {
        echo json_encode(AuBinlog::attach(), JSON_PRETTY_PRINT), "\n";
        $mark = AuBinlog::mark();
        sleep(3);
        $slice = AuBinlog::since($mark);
        echo json_encode(['mark' => $slice['mark'], 'end' => $slice['end'], 'complete' => $slice['complete'], 'events' => $slice['events_parsed'], 'mine' => count($slice['transactions']),
            'foreign_groups' => $slice['foreign']['groups'], 'foreign_server_ids' => $slice['foreign']['server_ids'], 'warnings' => $slice['warnings']], JSON_PRETTY_PRINT), "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "AU-BINLOG FAILED: " . $e->getMessage() . "\n");
        exit(2);
    }
}
