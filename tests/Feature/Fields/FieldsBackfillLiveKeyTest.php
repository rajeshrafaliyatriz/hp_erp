<?php

namespace Tests\Feature\Fields;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `fields:backfill-live-key`: data, so a command with a dry run by default (docs/agentic-crm/DB-RULES.md). It fills the unique `live_key` of the ACTIVE definitions that predate the column,
 * never overwrites a filled one, lists a clash and leaves it alone, and a second run changes nothing.
 */
class FieldsBackfillLiveKeyTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    private function keys(): array
    {
        return DB::table('tblcustom_fields')->orderBy('id')->pluck('live_key', 'id')->all();
    }

    public function test_a_dry_run_changes_nothing_and_says_what_it_would_do(): void
    {
        $one = $this->rawField(self::A, ['field_name' => 'emergency']);
        $two = $this->rawField(self::B, ['field_name' => 'emergency']);

        $this->artisan('fields:backfill-live-key')
            ->expectsOutputToContain('dry run on "sqlite": 2 active definition(s) without a key; 2 to fill; 0 written; 0 conflict(s).')
            ->expectsOutputToContain('Run again with --apply')
            ->assertExitCode(0);

        $this->assertSame([$one => null, $two => null], $this->keys());
    }

    public function test_apply_fills_the_active_ones_and_only_those_and_a_second_run_changes_nothing(): void
    {
        $active = $this->rawField(self::A, ['field_name' => 'emergency', 'table_name' => 'tbluser']);
        $platform = $this->rawField(self::A, ['field_name' => 'blood', 'sub_institute_id' => null, 'scope' => 'platform']);
        $hidden = $this->rawField(self::A, ['field_name' => 'old', 'status' => 0]);
        $removed = $this->rawField(self::A, ['field_name' => 'gone', 'status' => 0, 'is_deleted' => 'Y']);
        $filled = $this->rawField(self::B, ['field_name' => 'kept', 'live_key' => 'something|else']);

        $this->artisan('fields:backfill-live-key', ['--apply' => true])->expectsOutputToContain('2 written')->assertExitCode(0);

        $keys = $this->keys();
        $this->assertSame(self::A . '|tbluser|emergency', $keys[$active]);
        $this->assertSame('platform|tbluser|blood', $keys[$platform]);
        $this->assertNull($keys[$hidden], 'a hidden field holds no key');
        $this->assertNull($keys[$removed], 'a removed field holds no key');
        $this->assertSame('something|else', $keys[$filled], 'a filled key is never overwritten');

        $this->artisan('fields:backfill-live-key', ['--apply' => true])->expectsOutputToContain('0 active definition(s) without a key')->assertExitCode(0);
        $this->assertSame($keys, $this->keys());
    }

    public function test_two_active_fields_that_want_the_same_key_are_listed_and_left_alone(): void
    {
        $first = $this->rawField(self::A, ['field_name' => 'twin']);
        $second = $this->rawField(self::A, ['field_name' => 'twin']);

        $this->artisan('fields:backfill-live-key', ['--apply' => true])
            ->expectsOutputToContain('1 conflict(s)')
            ->expectsOutputToContain("field {$second} wants")
            ->assertExitCode(0);

        $this->assertSame(self::A . '|tbluser|twin', $this->keys()[$first]);
        $this->assertNull($this->keys()[$second], 'never renamed, never forced');
    }

    public function test_a_summary_file_can_be_written_for_the_evidence_folder(): void
    {
        $this->rawField(self::A, ['field_name' => 'emergency']);
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fs_backfill_summary_' . uniqid() . '.json';

        $this->artisan('fields:backfill-live-key', ['--summary' => $path])->assertExitCode(0);

        $summary = json_decode((string) file_get_contents($path), true);
        @unlink($path);
        $this->assertSame(['dry run', 1, 1, 0], [$summary['mode'], $summary['active_rows_without_a_key'], $summary['to_fill'], $summary['written']]);
    }
}
