<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\BulkRecruitingSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * Who can be a recruiter, and assigning one to many candidates at once (22 Dec 2026, bulk actions on candidates).
 *
 * `recruiters` and `assignRecruiter` are the real controller methods, called with a real Sanctum token on in-memory sqlite. The route's role gate is tested in BulkRoutesTest.
 * What is proved here: the roster is the ACTIVE Recruiters and HR Managers of the caller's organisation and nobody else; a recruiter outside the roster is refused (422)
 * before anything is written; every application id is looked up INSIDE the caller's organisation, so another organisation's id is reported per id and never touched;
 * the actor is the token's owner, and the request cannot move the work into another organisation.
 */
class BulkRecruiterAssignmentTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    private int $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        $this->hr = $this->bwPerson('Hema', 19);
        $this->alice = $this->bwPerson('Alice', 22);
        $this->bwMember($this->alice, 'Recruiter');
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    // ── the roster ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_roster_is_the_active_recruiters_and_hr_managers_of_the_callers_organisation_only(): void
    {
        $bob = $this->bwPerson('Bob', 19);
        $this->bwMember($bob, 'HR Manager');
        $interviewer = $this->bwPerson('Ira');
        $this->bwMember($interviewer, 'Interviewer');
        $inactive = $this->bwPerson('Ivan');
        $this->bwMember($inactive, 'Recruiter', ['active' => 0]);
        $removed = $this->bwPerson('Rita');
        $this->bwMember($removed, 'Recruiter', ['deleted_at' => self::NOW]);
        $this->bwPerson('Nobody'); // a person who is not on the hiring team is not offered
        $theirs = $this->bwPerson('Theo', 22, self::OTHER_ORG);
        $this->bwMember($theirs, 'Recruiter', [], self::OTHER_ORG);
        // damaged data on purpose: a person of ours who is on another organisation's team, and a person of another organisation on ours
        $this->bwMember($this->bwPerson('Elsewhere'), 'Recruiter', [], self::OTHER_ORG);
        $this->bwMember($this->bwPerson('Visitor', 22, self::OTHER_ORG), 'Recruiter');

        [$status, $json] = $this->asPerson($this->hr, 'recruiters');

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame(
            [['user_id' => $this->alice, 'name' => 'Alice Tester', 'role' => 'Recruiter'], ['user_id' => $bob, 'name' => 'Bob Tester', 'role' => 'HR Manager']],
            $json['data']
        );
    }

    public function test_the_roster_gives_names_and_roles_only_never_an_address(): void
    {
        [, $json] = $this->asPerson($this->hr, 'recruiters');

        $this->assertSame(['user_id', 'name', 'role'], array_keys($json['data'][0]));
        $this->assertStringNotContainsString('@', json_encode($json));
    }

    public function test_a_person_with_both_roles_is_listed_once_and_a_deleted_account_is_not_listed(): void
    {
        $this->bwMember($this->alice, 'HR Manager');
        $gone = $this->bwPerson('Gone');
        $this->bwMember($gone, 'Recruiter');
        DB::table('tbluser')->where('id', $gone)->update(['deleted_at' => self::NOW]);

        [, $json] = $this->asPerson($this->hr, 'recruiters');

        $this->assertSame([$this->alice], array_column($json['data'], 'user_id'));
    }

    public function test_the_roster_needs_a_token_and_nothing_else_is_needed_from_the_database_update(): void
    {
        [$status] = $this->asPerson(null, 'recruiters');
        $this->assertSame(401, $status);

        // the roster reads only tables that exist today: it works before the migration is applied
        Schema::dropIfExists('talent_application_tags');
        Schema::dropIfExists('talent_candidate_messages');
        BulkRecruitingSchema::forget();
        [$status] = $this->asPerson($this->hr, 'recruiters');
        $this->assertSame(200, $status);
    }

    // ── assigning ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_recruiter_is_assigned_to_every_candidate_asked_for_and_to_nobody_else(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();
        $untouched = $this->bwApplication();

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a, $b], 'recruiter_id' => $this->alice]);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame(['updated' => 2, 'skipped' => []], $json['data']);
        $this->assertSame($this->alice, $this->bwRecruiterOf($a));
        $this->assertSame($this->alice, $this->bwRecruiterOf($b));
        $this->assertNull($this->bwRecruiterOf($untouched));
    }

    public function test_null_removes_the_recruiter(): void
    {
        $a = $this->bwApplication();
        DB::table('talent_job_applications')->where('id', $a)->update(['recruiter_id' => $this->alice]);

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => null]);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertNull($this->bwRecruiterOf($a));
    }

    public function test_the_actor_is_the_tokens_owner_and_the_request_cannot_name_another_actor_or_organisation(): void
    {
        $a = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', [
            'application_ids' => [$a, $theirs], 'recruiter_id' => $this->alice, 'updated_by' => 999, 'sub_institute_id' => self::OTHER_ORG, 'user_id' => 999,
        ]);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertSame($this->hr, (int) DB::table('talent_job_applications')->where('id', $a)->value('updated_by'));
        $this->assertNull($this->bwRecruiterOf($theirs), 'naming the other organisation in the body did not give access to its candidate');
    }

    public function test_an_id_of_another_organisation_a_missing_id_and_a_deleted_application_are_reported_per_id_and_the_rest_still_done(): void
    {
        $mine = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);
        $deleted = $this->bwApplication(['deleted_at' => self::NOW]);

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$theirs, $mine, 987654, $deleted], 'recruiter_id' => $this->alice]);

        $this->assertSame(200, $status, 'one stale id never fails the whole request');
        $this->assertSame(1, $json['data']['updated']);
        $this->assertSame(
            [
                ['application_id' => $theirs, 'reason' => 'Candidate not found.'],
                ['application_id' => 987654, 'reason' => 'Candidate not found.'],
                ['application_id' => $deleted, 'reason' => 'Candidate not found.'],
            ],
            $json['data']['skipped']
        );
        $this->assertSame($this->alice, $this->bwRecruiterOf($mine));
        $this->assertNull($this->bwRecruiterOf($theirs));
        $this->assertNull($this->bwRecruiterOf($deleted));
    }

    public function test_the_answer_for_another_organisations_id_is_the_same_as_for_an_id_that_does_not_exist(): void
    {
        $theirs = $this->bwApplication(['first_name' => 'SecretName'], self::OTHER_ORG);

        [, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$theirs, $theirs + 1000], 'recruiter_id' => $this->alice]);

        $this->assertSame($json['data']['skipped'][0]['reason'], $json['data']['skipped'][1]['reason']);
        $this->assertStringNotContainsString('SecretName', json_encode($json));
    }

    public function test_the_same_candidate_named_twice_is_one_update(): void
    {
        $a = $this->bwApplication();

        [, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a, $a, (string) $a], 'recruiter_id' => $this->alice]);

        $this->assertSame(['updated' => 1, 'skipped' => []], $json['data']);
    }

    // ── a recruiter who is not on the roster ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function peopleWhoCannotBeRecruiters(): array
    {
        return [
            'an employee who is not on the hiring team' => ['outsider'],
            'an interviewer'                            => ['interviewer'],
            'a member who is switched off'              => ['inactive'],
            'a member who was removed'                  => ['removed'],
            'a recruiter of another organisation'       => ['other_org'],
            'a person of ours on the team of another organisation' => ['team_elsewhere'],
            'a person of another organisation on our team' => ['user_elsewhere'],
            'an id that is nobody'                      => ['nobody'],
            'an account that was deleted'               => ['deleted_account'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('peopleWhoCannotBeRecruiters')]
    public function test_somebody_who_is_not_an_active_recruiter_or_hr_manager_of_this_organisation_is_refused_and_nothing_is_written(string $kind): void
    {
        $person = match ($kind) {
            'outsider' => $this->bwPerson('Outsider'),
            'interviewer' => tap($this->bwPerson('Interviewer'), fn ($id) => $this->bwMember($id, 'Interviewer')),
            'inactive' => tap($this->bwPerson('Inactive'), fn ($id) => $this->bwMember($id, 'Recruiter', ['active' => 0])),
            'removed' => tap($this->bwPerson('Removed'), fn ($id) => $this->bwMember($id, 'Recruiter', ['deleted_at' => self::NOW])),
            'other_org' => tap($this->bwPerson('Theirs', 22, self::OTHER_ORG), fn ($id) => $this->bwMember($id, 'Recruiter', [], self::OTHER_ORG)),
            // damaged data on purpose: each of the two tenant checks of the roster has to hold on its own
            'team_elsewhere' => tap($this->bwPerson('Elsewhere'), fn ($id) => $this->bwMember($id, 'Recruiter', [], self::OTHER_ORG)),
            'user_elsewhere' => tap($this->bwPerson('Visitor', 22, self::OTHER_ORG), fn ($id) => $this->bwMember($id, 'Recruiter')),
            'nobody' => 424242,
            'deleted_account' => tap($this->bwPerson('Deleted'), function ($id) {
                $this->bwMember($id, 'Recruiter');
                DB::table('tbluser')->where('id', $id)->update(['deleted_at' => self::NOW]);
            }),
        };
        $a = $this->bwApplication();

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $person]);

        $this->assertSame(422, $status);
        $this->assertSame(0, $json['status']);
        $this->assertSame('Choose an active Recruiter or HR Manager from your hiring team.', $json['message']);
        $this->assertNull($this->bwRecruiterOf($a));
    }

    public function test_an_hr_manager_of_the_hiring_team_can_be_chosen(): void
    {
        $manager = $this->bwPerson('Mona', 19);
        $this->bwMember($manager, 'HR Manager');
        $a = $this->bwApplication();

        [$status] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $manager]);

        $this->assertSame(200, $status);
        $this->assertSame($manager, $this->bwRecruiterOf($a));
    }

    // ── the shape of the request ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_request_must_name_candidates_and_say_who(): void
    {
        $a = $this->bwApplication();

        foreach ([
            'no ids' => [['recruiter_id' => $this->alice], 'Choose at least one candidate.'],
            'an empty list' => [['application_ids' => [], 'recruiter_id' => $this->alice], 'Choose at least one candidate.'],
            'ids that are not a list' => [['application_ids' => 'abc', 'recruiter_id' => $this->alice], 'Choose at least one candidate.'],
            'an id that is not a number' => [['application_ids' => [$a, 'x'], 'recruiter_id' => $this->alice], 'The list of candidates is not valid.'],
            'an id of zero' => [['application_ids' => [0], 'recruiter_id' => $this->alice], 'The list of candidates is not valid.'],
            'no recruiter_id at all' => [['application_ids' => [$a]], 'Choose a recruiter, or send null to remove the recruiter.'],
            'a recruiter that is not a number' => [['application_ids' => [$a], 'recruiter_id' => 'abc'], 'Choose a recruiter from the list.'],
        ] as $label => [$body, $message]) {
            [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', $body);

            $this->assertSame(422, $status, $label);
            $this->assertSame($message, $json['message'], $label);
        }

        $this->assertNull($this->bwRecruiterOf($a));
    }

    public function test_two_hundred_candidates_are_allowed_and_two_hundred_and_one_are_refused_before_anything_is_written(): void
    {
        $ids = [];
        for ($i = 0; $i < 201; $i++) {
            $ids[] = $this->bwApplication();
        }

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => $ids, 'recruiter_id' => $this->alice]);
        $this->assertSame(422, $status);
        $this->assertSame('Choose at most 200 candidates at a time.', $json['message']);
        $this->assertSame(0, DB::table('talent_job_applications')->whereNotNull('recruiter_id')->count());

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => array_slice($ids, 0, 200), 'recruiter_id' => $this->alice]);
        $this->assertSame(200, $status);
        $this->assertSame(200, $json['data']['updated']);
        $this->assertSame(200, DB::table('talent_job_applications')->whereNotNull('recruiter_id')->count());
    }

    public function test_without_a_token_nothing_happens(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->asPerson(null, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $this->alice]);

        $this->assertSame(401, $status);
        $this->assertNull($this->bwRecruiterOf($a));
    }

    public function test_before_the_database_update_the_answer_is_409_and_not_an_sql_error(): void
    {
        // the world as it is on a host the migration has not reached
        Schema::dropIfExists('talent_application_tags');
        Schema::dropIfExists('talent_candidate_messages');
        Schema::table('talent_job_applications', function ($t) {
            $t->dropIndex('talent_job_applications_recruiter_idx');
            $t->dropColumn('recruiter_id');
        });
        BulkRecruitingSchema::forget();
        $a = $this->bwApplication();

        [$status, $json] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $this->alice]);

        $this->assertSame(409, $status);
        $this->assertSame(0, $json['status']);
        $this->assertSame('This needs a database update that has not been applied yet.', $json['message']);
    }
}
