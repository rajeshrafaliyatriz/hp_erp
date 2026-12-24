<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The store of Master Setup policies: append-only, effective-dated, one organisation never sees another's rows.
 * Runs on the in-memory sqlite database with the REAL migration file. (sqlite proves the logic; it does not prove MariaDB's locking, that is `MasterSetupMariaDbTest` and the two-process script.)
 */
class PolicyStoreTest extends TestCase
{
    private const TODAY = '2027-04-01';

    private PolicyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->store = new PolicyStore();
    }

    private function save(int $tenant, string $scope, string $id, array $payload, string $from = self::TODAY, string $area = 'leave.policy'): Version
    {
        return $this->store->append($tenant, $area, $scope, $id, Version::SET, $payload, $from, self::TODAY, 'test', 1);
    }

    public function test_versions_are_numbered_per_scope_and_the_latest_in_force_wins(): void
    {
        $a = $this->save(10, Scope::ORGANISATION, '', ['days' => 21]);
        $b = $this->save(10, Scope::ORGANISATION, '', ['days' => 24], '2027-06-01');
        $c = $this->save(10, Scope::DEPARTMENT, '5', ['days' => 12]);

        $this->assertSame([1, 2, 1], [$a->versionNo, $b->versionNo, $c->versionNo]);
        $this->assertSame(21, $this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', '2027-05-31')?->payload['days']);
        $this->assertSame(24, $this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', '2027-06-01')?->payload['days']);
        $this->assertSame(12, $this->store->inForce(10, 'leave.policy', Scope::DEPARTMENT, '5', '2027-04-01')?->payload['days']);
    }

    public function test_a_version_saved_for_a_future_date_does_nothing_until_that_date(): void
    {
        $this->save(10, Scope::ORGANISATION, '', ['days' => 24], '2027-06-01');

        $this->assertNull($this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', '2027-05-31'), 'nothing is in force before it starts');
        $this->assertSame(2027, (int) substr($this->store->latest(10, 'leave.policy', Scope::ORGANISATION, '')->effectiveFrom, 0, 4));
        $this->assertNotNull($this->store->scopesOf(10, 'leave.policy', '2027-05-31')[0]['latest']);
        $this->assertNull($this->store->scopesOf(10, 'leave.policy', '2027-05-31')[0]['in_force'], 'it is listed as scheduled, not as in force');
    }

    public function test_a_later_save_wins_once_both_are_in_force(): void
    {
        $this->save(10, Scope::ORGANISATION, '', ['days' => 21], '2027-06-01');
        $this->save(10, Scope::ORGANISATION, '', ['days' => 18], '2027-05-01');   // saved later, starts earlier

        $this->assertSame(18, $this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', '2027-05-15')?->payload['days']);
        $this->assertSame(18, $this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', '2027-07-01')?->payload['days'], 'the later save supersedes once both have started');
    }

    public function test_a_change_cannot_start_in_the_past(): void
    {
        try {
            $this->save(10, Scope::ORGANISATION, '', ['days' => 21], '2027-03-31');
            $this->fail('a retroactive version must be refused');
        } catch (PolicyException $e) {
            $this->assertSame('retroactive', $e->reason);
            $this->assertArrayHasKey('effective_from', $e->fields);
        }

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_inherit_needs_no_payload_and_is_not_allowed_for_the_whole_organisation(): void
    {
        $v = $this->store->append(10, 'leave.policy', Scope::DEPARTMENT, '5', Version::INHERIT, null, self::TODAY, self::TODAY, null, 1);
        $this->assertFalse($v->isSet());
        $this->assertNull($v->payload);

        $this->expectException(PolicyException::class);
        $this->store->append(10, 'leave.policy', Scope::ORGANISATION, '', Version::INHERIT, null, self::TODAY, self::TODAY, null, 1);
    }

    public function test_a_set_version_needs_a_payload_and_a_valid_scope(): void
    {
        foreach ([
            [Version::SET, null, Scope::ORGANISATION, ''],          // nothing to save
            [Version::SET, ['a' => 1], Scope::DEPARTMENT, 'abc'],   // department ids are numbers
            [Version::SET, ['a' => 1], Scope::ORGANISATION, '7'],   // the organisation has no scope id
            [Version::SET, ['a' => 1], 'galaxy', ''],               // unknown level
            ['maybe', ['a' => 1], Scope::ORGANISATION, ''],         // unknown state
        ] as [$state, $payload, $scope, $id]) {
            try {
                $this->store->append(10, 'leave.policy', $scope, $id, $state, $payload, self::TODAY, self::TODAY, null, 1);
                $this->fail("should have refused: $state / $scope / '$id'");
            } catch (PolicyException $e) {
                $this->assertSame('invalid', $e->reason);
            }
        }
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_payload_over_the_size_cap_is_refused_not_truncated(): void
    {
        $this->expectException(PolicyException::class);
        $this->save(10, Scope::ORGANISATION, '', ['blob' => str_repeat('x', 70000)]);
    }

    public function test_one_organisation_never_sees_another_organisations_rows(): void
    {
        $this->save(10, Scope::ORGANISATION, '', ['days' => 21]);
        $this->save(11, Scope::ORGANISATION, '', ['days' => 30]);

        $this->assertSame(21, $this->store->inForce(10, 'leave.policy', Scope::ORGANISATION, '', self::TODAY)->payload['days']);
        $this->assertSame(30, $this->store->inForce(11, 'leave.policy', Scope::ORGANISATION, '', self::TODAY)->payload['days']);
        $this->assertNull($this->store->inForce(12, 'leave.policy', Scope::ORGANISATION, '', self::TODAY));
        $this->assertCount(1, $this->store->scopesOf(10, 'leave.policy', self::TODAY));
        $this->assertSame([], $this->store->scopesOf(12, 'leave.policy', self::TODAY));
        $this->assertSame([], $this->store->allInForce(12, 'leave.policy', self::TODAY));
        $this->assertSame([], $this->store->history(12, 'leave.policy', Scope::ORGANISATION, ''));
    }

    public function test_history_is_newest_first(): void
    {
        $this->save(10, Scope::ORGANISATION, '', ['days' => 21]);
        $this->save(10, Scope::ORGANISATION, '', ['days' => 22]);
        $this->save(10, Scope::ORGANISATION, '', ['days' => 23]);

        $this->assertSame([3, 2, 1], array_map(fn (Version $v) => $v->versionNo, $this->store->history(10, 'leave.policy', Scope::ORGANISATION, '')));
    }

    public function test_the_database_itself_refuses_a_duplicate_version_number(): void
    {
        $this->save(10, Scope::ORGANISATION, '', ['days' => 21]);

        $this->expectException(QueryException::class);
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => 10, 'area_key' => 'leave.policy', 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::TODAY, 'state' => 'set', 'payload' => '{}', 'schema_version' => 1,
        ]);
    }

    public function test_nothing_in_the_application_updates_or_deletes_a_version(): void
    {
        $store = (string) file_get_contents(base_path('app/Domain/MasterSetup/PolicyStore.php'));
        foreach (['->update(', '->delete(', '->truncate(', '->upsert(', '->increment(', '->decrement(', 'updateOrInsert', 'DB::statement', 'DB::update', 'DB::delete'] as $verb) {
            $this->assertStringNotContainsString($verb, $store, "PolicyStore must stay append-only: found $verb");
        }

        // No other file may write to the table at all; only PolicyStore, the migration that creates it, and tests may name it.
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'PolicyStore.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, 'g2g_ms_policy_version') || str_contains($source, 'PolicyStore::TABLE')) {
                $offenders[] = str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }
        $this->assertSame([], $offenders, 'only PolicyStore may touch g2g_ms_policy_version');
    }
}
