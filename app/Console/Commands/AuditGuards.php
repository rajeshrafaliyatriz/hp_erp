<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * THE DATABASE REFUSES TO CHANGE OR DELETE AN AUDIT ROW.
 *
 * BEFORE UPDATE and BEFORE DELETE triggers on `g2g_event` and `g2g_audit_change` that raise an error. Dry run by default: it prints the SQL. NEVER run it against the shared dev
 * database: other sessions' cleanup scripts delete their own test events there and would (correctly) be refused. It refuses the default connection unless you say
 * --allow-default. What it does not stop, stated plainly: TRUNCATE, and a user who can drop the trigger (the migration user). A restricted runtime database user is an owner step;
 * the seals (audit:seal, audit:verify) are what notice the rest.
 */
class AuditGuards extends Command
{
    protected $signature = 'audit:guards {--connection= : the database connection to protect} {--apply : create the triggers (default: only print them)} {--remove : drop them} {--allow-default : permit the default connection}';

    protected $description = 'Install (or print) the append-only triggers of the audit tables';

    private const TABLES = ['g2g_event', 'g2g_audit_change', 'g2g_audit_seal'];

    public function handle(): int
    {
        $connection = $this->option('connection') ?: null;

        if ($connection === null && ! $this->option('allow-default')) {
            $this->error('Name the connection with --connection=NAME (this command never guesses a database). Add --allow-default only for the default connection, and never for the shared dev database.');

            return self::FAILURE;
        }

        $db = DB::connection($connection);

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->error('Triggers are installed on MariaDB/MySQL only (this connection is ' . $db->getDriverName() . ').');

            return self::FAILURE;
        }

        $statements = [];

        foreach (self::TABLES as $table) {
            foreach (['update', 'delete'] as $verb) {
                $name = 'trg_' . $table . '_no_' . $verb;
                $statements[] = $this->option('remove')
                    ? "DROP TRIGGER IF EXISTS `{$name}`"
                    : "CREATE TRIGGER `{$name}` BEFORE " . strtoupper($verb) . " ON `{$table}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'";
            }
        }

        foreach ($statements as $sql) {
            if (! $this->option('apply')) {
                $this->line($sql . ';');

                continue;
            }

            try {
                if (str_starts_with($sql, 'CREATE')) {
                    $existing = $db->select('SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?', [preg_replace('/^CREATE TRIGGER `([^`]+)`.*$/', '$1', $sql)]);

                    if ($existing !== []) {
                        $this->line('exists, left as it is: ' . $sql);

                        continue;
                    }
                }

                $db->unprepared($sql);
                $this->info('done: ' . strtok($sql, ' ') . ' ' . substr($sql, strpos($sql, '`'), 60));
            } catch (\Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        if (! $this->option('apply')) {
            $this->comment('Dry run. Nothing was changed. Add --apply to create them (--remove --apply drops them).');
        }

        return self::SUCCESS;
    }
}
