<?php

namespace Tests\Feature\Communication;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The two Communication migrations can be undone and redone (DB-RULES.md: "a tested undo"). `up()` creates the six tables, `down()` removes exactly those six and nothing else, and both
 * may be run twice without error (a host where a table is already there, or already gone, must not fail the file).
 *
 * Which KIND of check this is: the migrations' own code on in-memory sqlite. The MariaDB statements are proven separately by the scratch-table probe on each host
 * (`_evidence/db/probe_ddl.php`), and a rollback on the shared dev database is deliberately NOT done (`migrate:rollback` takes the newest batch, which belongs to other sessions).
 */
class MigrationsTest extends TestCase
{
    private const LEDGER = '2027_01_14_100000_create_g2g_comm_ledger_tables';

    private const CONFIG = '2027_01_14_100100_create_g2g_comm_config_tables';

    private const TABLES = ['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_heartbeat', 'g2g_comm_template', 'g2g_comm_account', 'g2g_comm_account_health'];

    private function migration(string $name): object
    {
        return require base_path("database/migrations/{$name}.php");
    }

    private function present(): array
    {
        return array_values(array_filter(self::TABLES, fn (string $t) => Schema::hasTable($t)));
    }

    public function test_up_creates_the_six_tables_down_removes_exactly_those_and_both_can_run_twice(): void
    {
        Schema::create('an_unrelated_table', fn ($t) => $t->id());

        $this->assertSame([], $this->present());

        foreach ([self::LEDGER, self::CONFIG] as $name) {
            $this->migration($name)->up();
            $this->migration($name)->up();   // already there: no error, nothing duplicated
        }
        $this->assertSame(self::TABLES, $this->present());

        // undo in the reverse order of doing
        foreach ([self::CONFIG, self::LEDGER] as $name) {
            $this->migration($name)->down();
            $this->migration($name)->down();   // already gone: no error
        }
        $this->assertSame([], $this->present());
        $this->assertTrue(Schema::hasTable('an_unrelated_table'), 'down() removes only its own tables');

        // and redone
        foreach ([self::LEDGER, self::CONFIG] as $name) {
            $this->migration($name)->up();
        }
        $this->assertSame(self::TABLES, $this->present());
    }

    public function test_each_file_creates_only_its_own_tables(): void
    {
        $this->migration(self::LEDGER)->up();
        $this->assertSame(['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_heartbeat'], $this->present());

        $this->migration(self::CONFIG)->up();
        $this->assertSame(self::TABLES, $this->present());

        $this->migration(self::LEDGER)->down();
        $this->assertSame(['g2g_comm_template', 'g2g_comm_account', 'g2g_comm_account_health'], $this->present());
    }
}
