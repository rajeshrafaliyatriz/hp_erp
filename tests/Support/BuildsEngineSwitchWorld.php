<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world for the FO1a-c tests: the engine tables of BuildsCompetencyEngineWorld, plus the module's settings store (`s_competency_settings`, where the three switches
 * live), plus - for the audience and preview tests - the people tables the comparison joins (`tbluser`, `s_user_jobrole`, `hrms_departments`).
 *
 * Switches are turned on by writing the row the real store holds (scope `engine`, no scope_id), so the REAL reader (EngineSwitches) is what the engine asks. Helpers are not called
 * `put`, `call`, `run`, `delete` or `seed` - TestCase owns those names.
 */
trait BuildsEngineSwitchWorld
{
    use BuildsCompetencyEngineWorld;

    protected function buildEngineSwitchWorld(bool $withSettingsTable = true): void
    {
        $this->buildCompetencyEngineWorld();

        if ($withSettingsTable) {
            Schema::create('s_competency_settings', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('scope', 50);
                $t->unsignedBigInteger('scope_id')->nullable();
                $t->string('key', 100);
                $t->text('value')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }
    }

    /** `tbluser` / `s_user_jobrole` / `hrms_departments` with only the columns the comparison and the preview read. */
    protected function buildPeopleTables(): void
    {
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->integer('status')->default(1);
            $t->dateTime('terminated_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department')->nullable();
        });

        // MariaDB's SUBSTRING_INDEX, which employeesBelowRequired() joins on (first element only is ever used).
        DB::connection()->getPdo()->sqliteCreateFunction('SUBSTRING_INDEX', function ($string, $delimiter, $count) {
            if ($string === null) {
                return null;
            }
            $parts = explode((string) $delimiter, (string) $string);

            return implode((string) $delimiter, array_slice($parts, 0, (int) $count));
        }, 3);
    }

    protected function person(int $id, ?int $role, int $tenant = self::TENANT, int $status = 1, string $name = ''): void
    {
        DB::table('tbluser')->insert([
            'id' => $id, 'sub_institute_id' => $tenant, 'first_name' => $name !== '' ? $name : 'Person', 'last_name' => (string) $id,
            'jobtitle_id' => $role, 'allocated_standards' => null, 'status' => $status,
        ]);
    }

    protected function role(int $id, string $name, int $tenant = self::TENANT): void
    {
        DB::table('s_user_jobrole')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'jobrole' => $name]);
    }

    /** Turn one switch on (or set it) for one organisation, in the real store. A bool is stored as '1' / '0', the number of days as text - exactly as the store keeps them. */
    protected function setSwitch(string $key, bool|int $value, int $tenant = self::TENANT): void
    {
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => $tenant, 'scope' => 'engine', 'scope_id' => null, 'key' => $key,
            'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The REAL gap trait, exposed. */
    protected function realEngine(): object
    {
        return new class {
            use ResolvesCompetencyGap;

            public function gap(int $tenant, int $user, int $role): array
            {
                return $this->competencyGapFor($tenant, $user, $role);
            }

            public function below(int $tenant, array $competencyIds): array
            {
                return $this->employeesBelowRequired($tenant, $competencyIds);
            }
        };
    }

    /** The frozen copy of the gap trait as it stood before the switches existed (tests/Support/TodaysCompetencyGap.php). */
    protected function todaysEngine(): object
    {
        return new class {
            use TodaysCompetencyGap;

            public function gap(int $tenant, int $user, int $role): array
            {
                return $this->competencyGapFor($tenant, $user, $role);
            }

            public function below(int $tenant, array $competencyIds): array
            {
                return $this->employeesBelowRequired($tenant, $competencyIds);
            }
        };
    }

    /** One competency with one item per weight, a target for the test role, and (optionally) one rating per item. Returns the item ids. @return list<int> */
    protected function requirement(int $competencyId, string $name, ?int $target, array $weights = [1], bool $mandatory = true, int $tenant = self::TENANT): array
    {
        $items = $this->competency($competencyId, $name, $weights, $tenant);
        $this->needsLevel($competencyId, $target, $mandatory, self::ROLE, $tenant);

        return $items;
    }

    /** The rows of a gap answer keyed by competency id. @return array<int, array<string, mixed>> */
    protected function byCompetency(array $gap): array
    {
        $out = [];
        foreach ($gap['competencies'] as $row) {
            $out[(int) $row['competency_id']] = $row;
        }

        return $out;
    }
}
