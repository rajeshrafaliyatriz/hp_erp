<?php

namespace Tests\Feature\Performance;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world the team rule of 23 Dec 2026 is tested in ("a reporting manager or a department head reaches only the people of their own team", the owner's "team nu").
 *
 * OwnReviewWorldTestCase has the people (Asha and Ravi are Employees, Hema is HR, Meera is a reporting manager, Dhruv a department head, Arun an auditor, Olga is of another organisation)
 * but no reporting line and no department head. This adds what a team is made of, on top of it, in organisation 6 (organisation 7 is the other one):
 *
 *   the reporting line   Meera <- Asha <- Ravi <- Nila (Meera's direct report, and her report's report, and one more level);   Maya <- Omar;   Nina has nobody, Eve has no line.
 *   the departments      Development (11, headed by Dhruv) > Platform (13) > Platform QA (14), with Dev1, Plat1 and Qa1 in them; Legal (12, nobody heads it); a RETIRED department (16, deleted,
 *                        headed by Dhruv) with Ghost in it; in organisation 7 a department (21) that Dhruv is named head of although he is not of that organisation.
 *   others               an administrator (Adam) and an executive (Xavier); Lena, whom nobody's line or department reaches but whose review names Meera as its manager (HR named her);
 *                        Pia of organisation 7, who names Meera as her manager; Oscar, the reporting manager of Olga in organisation 7.
 *
 * Everybody of organisation 6 who has no department of their own is in Legal, so that Dhruv's department holds exactly the people put in it. Every review names HR (Hema) as its manager unless a
 * test says otherwise, so a review is reached by the team rule and not by the manager named on it.
 *
 * What each person reaches (the matrix tests and the unit tests pin it):
 *   Meera  Meera, Asha, Ravi, Nila               Dhruv  Dhruv, Dev1, Plat1, Qa1               Maya  Maya, Omar               Nina  Nina               Eve  Eve
 *   Adam, Hema, Xavier, Arun: everybody of organisation 6, and nobody of organisation 7.
 */
abstract class TeamScopeWorldTestCase extends OwnReviewWorldTestCase
{
    protected const DEVELOPMENT = 11;

    protected const LEGAL = 12;

    protected const PLATFORM = 13;

    protected const PLATFORM_QA = 14;

    protected const RETIRED = 16;

    protected const OTHER_ORG_OPS = 21;

    protected int $adam;

    protected int $xavier;

    protected int $maya;

    protected int $nina;

    protected int $eve;

    protected int $nila;

    protected int $omar;

    protected int $lena;

    protected int $dev1;

    protected int $plat1;

    protected int $qa1;

    protected int $ghost;

    protected int $pia;

    protected int $oscar;

    /** @var array<int, int> user id => the id of that person's review of the cycle (organisation 6 and Olga) */
    protected array $reviewOf = [];

    /** @var array<int, int> user id => the id of that person's goal */
    protected array $goalOf = [];

    protected function setUp(): void
    {
        parent::setUp();

        // the route of a review's explanation takes the graph retriever, and Neo4jService refuses an empty NEO4J_URI (Neo4jTargetGuard): the matrix must not depend on the .env of the machine it runs on (nothing listens on this address)
        config(['neo4j.uri' => 'bolt://127.0.0.1:7687', 'neo4j.expected_port' => 7687]);

        // a goal that is written is also recorded as an event (EventRecorder), whose table the shared world does not make
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();

        // the people lists name each person's designation
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
        });

        Schema::table('hrms_departments', function ($t) {
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 24, 'name' => 'Executive', 'role_key' => 'executive'],
            ['id' => 25, 'name' => 'Administrator', 'role_key' => 'administrator'],
        ]);

        // the departments of organisation 6 (Development and Legal exist in the base world) and one department of organisation 7
        DB::table('hrms_departments')->where('id', self::DEVELOPMENT)->update(['head_user_id' => $this->dhruv]);
        $none = ['parent_id' => null, 'head_user_id' => null, 'deleted_at' => null];
        DB::table('hrms_departments')->insert([
            ['id' => self::PLATFORM, 'department' => 'Platform', 'sub_institute_id' => self::ORG, 'parent_id' => self::DEVELOPMENT] + $none,
            ['id' => self::PLATFORM_QA, 'department' => 'Platform QA', 'sub_institute_id' => self::ORG, 'parent_id' => self::PLATFORM] + $none,
            ['id' => self::RETIRED, 'department' => 'Retired', 'sub_institute_id' => self::ORG, 'head_user_id' => $this->dhruv, 'deleted_at' => '2026-11-01 10:00:00'] + $none,
            ['id' => self::OTHER_ORG_OPS, 'department' => 'Operations', 'sub_institute_id' => self::OTHER_ORG, 'head_user_id' => $this->dhruv] + $none,
        ]);

        // everybody of the base world sits in Legal, except Dhruv (in Development, which he heads) and Olga (organisation 7, whose department id is, by accident, Development's: it must never count)
        DB::table('tbluser')->whereIn('id', [$this->asha, $this->ravi, $this->hema, $this->meera, $this->arun])->update(['department_id' => self::LEGAL]);

        $this->adam = $this->person('Adam', 25, self::ORG, self::LEGAL);
        $this->xavier = $this->person('Xavier', 24, self::ORG, self::LEGAL);
        $this->maya = $this->person('Maya', 21, self::ORG, self::LEGAL);
        $this->nina = $this->person('Nina', 21, self::ORG, self::LEGAL);
        $this->eve = $this->person('Eve', 17, self::ORG, self::LEGAL);
        $this->nila = $this->person('Nila', 17, self::ORG, self::LEGAL);
        $this->omar = $this->person('Omar', 17, self::ORG, self::LEGAL);
        $this->lena = $this->person('Lena', 17, self::ORG, self::LEGAL);
        $this->dev1 = $this->person('Dev', 17, self::ORG, self::DEVELOPMENT);
        $this->plat1 = $this->person('Plat', 17, self::ORG, self::PLATFORM);
        $this->qa1 = $this->person('Qa', 17, self::ORG, self::PLATFORM_QA);
        $this->ghost = $this->person('Ghost', 17, self::ORG, self::RETIRED);
        $this->pia = $this->person('Pia', 17, self::OTHER_ORG, self::OTHER_ORG_OPS);
        $this->oscar = $this->person('Oscar', 21, self::OTHER_ORG, self::OTHER_ORG_OPS);

        // the reporting line
        $this->reportsTo($this->asha, $this->meera);
        $this->reportsTo($this->ravi, $this->asha);
        $this->reportsTo($this->nila, $this->ravi);
        $this->reportsTo($this->omar, $this->maya);
        $this->reportsTo($this->pia, $this->meera);        // a person of ANOTHER organisation naming Meera: not in her team
        $this->reportsTo($this->olga, $this->oscar);       // Olga's own manager is of her organisation

        // a review and a goal for everybody in the picture, HR named as the manager of each review; Lena's review names Meera (HR named her), Olga's is of organisation 7
        foreach ([
            $this->asha, $this->ravi, $this->nila, $this->meera, $this->dhruv, $this->dev1, $this->plat1, $this->qa1, $this->ghost,
            $this->omar, $this->maya, $this->nina, $this->eve, $this->hema, $this->arun,
        ] as $userId) {
            $this->reviewOf[$userId] = $this->review($userId, 'manager_review', ['manager_id' => $this->hema]);
        }
        $this->reviewOf[$this->lena] = $this->review($this->lena, 'manager_review', ['manager_id' => $this->meera]);
        $this->reviewOf[$this->olga] = $this->review($this->olga, 'manager_review', ['sub_institute_id' => self::OTHER_ORG, 'manager_id' => $this->oscar, 'cycle_id' => $this->cycle('FY26 other organisation', self::OTHER_ORG)]);

        foreach (array_keys($this->reviewOf) as $userId) {
            $this->goalOf[$userId] = $this->goalFor($userId);
        }
    }

    /** @var array<int, string> user id => the Sanctum token of that person, made once */
    private array $apiTokens = [];

    /**
     * One real request over the real route table as a person (the gates of the route run too). `$path` follows `/api/performance`.
     *
     * @param  array<string, mixed>  $body
     */
    protected function api(int $userId, string $method, string $path, array $body = []): TestResponse
    {
        $this->apiTokens[$userId] ??= tbluserModel::findOrFail($userId)->createToken('team-scope')->plainTextToken;

        return $this->json($method, '/api' . $path, $body, ['Authorization' => 'Bearer ' . $this->apiTokens[$userId]]);
    }

    /**
     * The user ids of people named as the world names them ('meera', 'dev1'), ascending.
     *
     * @param  array<int, string>  $names
     * @return array<int, int>
     */
    protected function idsOf(array $names): array
    {
        $ids = array_map(fn (string $name) => (int) $this->{$name}, $names);
        sort($ids);

        return $ids;
    }

    protected function reportsTo(int $person, int $manager): void
    {
        DB::table('tbluser')->where('id', $person)->update(['reporting_manager_id' => $manager]);
    }

    protected function goalFor(int $userId): int
    {
        $tenant = (int) DB::table('tbluser')->where('id', $userId)->value('sub_institute_id');

        return (int) DB::table('s_performance_goals')->insertGetId([
            'sub_institute_id' => $tenant, 'user_id' => $userId, 'title' => 'Goal of ' . $userId, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /**
     * Every row of a performance table of the person, one each, so a list tells whose rows it was given (appraisal, compensation revision, bonus award: all approved, so a person reads them).
     *
     * @return array<string, array<int, int>>  table => user id => row id
     */
    protected function payRowsForEverybody(): array
    {
        $rows = ['s_performance_appraisals' => [], 's_performance_compensation_revisions' => [], 's_performance_bonus_awards' => []];

        foreach (array_keys($this->reviewOf) as $userId) {
            $tenant = (int) DB::table('tbluser')->where('id', $userId)->value('sub_institute_id');
            $common = ['sub_institute_id' => $tenant, 'user_id' => $userId, 'status' => 'approved', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];

            $rows['s_performance_appraisals'][$userId] = (int) DB::table('s_performance_appraisals')->insertGetId($common);
            $rows['s_performance_compensation_revisions'][$userId] = (int) DB::table('s_performance_compensation_revisions')->insertGetId($common + ['current_ctc' => 100000, 'proposed_ctc' => 110000, 'increment_amount' => 10000, 'increment_pct' => 10]);
            $rows['s_performance_bonus_awards'][$userId] = (int) DB::table('s_performance_bonus_awards')->insertGetId($common + ['amount' => 5000]);
        }

        return $rows;
    }

    /**
     * The people of the organisation, by the name the world gave them, for a failure message that says who rather than a number.
     *
     * @param  array<int, int>  $ids
     */
    protected function namesOf(array $ids): string
    {
        $names = DB::table('tbluser')->whereIn('id', $ids)->orderBy('first_name')->pluck('first_name')->all();

        return '[' . implode(', ', $names) . ']';
    }

    /** The people of organisation 6 whom everybody who reads the organisation reaches: everybody of it, and nobody of organisation 7. */
    protected function everybodyOfTheOrganisation(): array
    {
        $ids = DB::table('tbluser')->where('sub_institute_id', self::ORG)->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($ids);

        return $ids;
    }
}
