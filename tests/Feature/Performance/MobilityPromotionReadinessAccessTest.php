<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Mobility\MobilityPromotionController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may read a person's promotion readiness (cold review, 23 Dec 2026).
 *
 * `GET /api/mobility/promotions/{id}/readiness` answers with the competency gaps of the person a promotion is for, against the role they are proposed into. It was tenant-only: any Employee
 * could read a named colleague's gaps by counting promotion ids. It now answers the person it is about, the people who read the organisation's people records (HR, executives, auditors) and
 * the two line-management roles; everybody else is refused before anything about the promotion is said, and a person of another organisation is told the promotion does not exist.
 */
class MobilityPromotionReadinessAccessTest extends OwnReviewWorldTestCase
{
    private int $ravisPromotion;

    private int $ashasPromotion;

    protected function setUp(): void
    {
        parent::setUp();

        // the two tables the gap comparison reads, empty: a role with no requirements answers an empty gap
        Schema::create('competency', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('code')->nullable();
            $t->string('approve_status')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(false);
        });

        // Ravi reports to Meera and Meera to Dhruv, so both line managers have Ravi in their team (23 Dec 2026: they read the readiness of their team; TeamScopeMobilityTest says what happens outside it)
        DB::table('tbluser')->where('id', $this->ravi)->update(['reporting_manager_id' => $this->meera]);
        DB::table('tbluser')->where('id', $this->meera)->update(['reporting_manager_id' => $this->dhruv]);

        $this->ravisPromotion = $this->promotion($this->ravi, self::ORG);
        $this->ashasPromotion = $this->promotion($this->asha, self::ORG);
    }

    private function promotion(int $userId, int $tenant): int
    {
        return (int) DB::table('s_mobility_promotions')->insertGetId([
            'sub_institute_id' => $tenant, 'user_id' => $userId, 'current_designation' => 'Developer', 'proposed_designation' => 'Principal Engineer - not a catalogue role', 'proposed_grade' => 'G7',
            'effective_date' => '2027-01-01', 'status' => 'Pending', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function readiness(int $caller, int $promotionId): array
    {
        return $this->asPerson($caller, MobilityPromotionController::class, 'readiness', arguments: ['id' => $promotionId]);
    }

    public function test_an_employee_cannot_read_the_readiness_of_a_colleagues_promotion(): void
    {
        [$status, $body] = $this->readiness($this->asha, $this->ravisPromotion);

        $this->assertSame(403, $status);
        $this->assertSame(0, $body['status']);
        $this->assertSame('You may only view your own promotion readiness.', $body['message']);
        $this->assertArrayNotHasKey('data', $body, 'nothing about the promotion is said');
        $this->assertStringNotContainsString('Principal Engineer', (string) json_encode($body));
    }

    public function test_the_person_a_promotion_is_for_reads_their_own_readiness(): void
    {
        [$status, $body] = $this->readiness($this->asha, $this->ashasPromotion);

        $this->assertSame(200, $status);
        $this->assertSame($this->ashasPromotion, $body['data']['promotion_id']);
    }

    public function test_hr_auditors_and_the_line_management_roles_read_the_readiness_of_the_people_they_reach(): void
    {
        foreach (['HR' => $this->hema, 'an auditor' => $this->arun, 'a reporting manager' => $this->meera, 'a department head' => $this->dhruv] as $who => $caller) {
            [$status, $body] = $this->readiness($caller, $this->ravisPromotion);

            $this->assertSame(200, $status, $who);
            $this->assertSame($this->ravisPromotion, $body['data']['promotion_id'], $who);
        }
    }

    public function test_a_promotion_into_a_catalogue_role_answers_the_people_who_may_read_it_with_the_gap_of_that_role(): void
    {
        DB::table('s_user_jobrole')->insert(['id' => 77, 'sub_institute_id' => self::ORG, 'jobrole' => 'Senior Analyst']);
        DB::table('s_mobility_promotions')->where('id', $this->ravisPromotion)->update(['proposed_designation' => 'Senior Analyst']);

        foreach (['Ravi himself' => $this->ravi, 'HR' => $this->hema, 'a reporting manager' => $this->meera] as $who => $caller) {
            [$status, $body] = $this->readiness($caller, $this->ravisPromotion);

            $this->assertSame(200, $status, $who);
            $this->assertSame(77, $body['data']['jobrole_id'], $who);
            $this->assertSame('Senior Analyst', $body['data']['jobrole']);
            $this->assertSame([], $body['data']['gap']['competencies']);
        }
    }

    public function test_a_promotion_that_does_not_exist_or_belongs_to_another_organisation_is_not_found(): void
    {
        $foreign = $this->promotion($this->olga, self::OTHER_ORG);

        foreach ([$this->asha, $this->hema] as $caller) {
            foreach ([9999, $foreign] as $id) {
                [$status, $body] = $this->readiness($caller, $id);
                $this->assertSame(404, $status, 'caller ' . $caller . ' promotion ' . $id);
                $this->assertSame('Promotion record not found', $body['message']);
            }
        }

        [$status] = $this->readiness($this->olga, $this->ashasPromotion);
        $this->assertSame(404, $status, 'a person of another organisation is not told the promotion exists');
    }

    public function test_a_colleague_is_refused_before_the_job_role_is_looked_up(): void
    {
        // a promotion into a role that IS in the catalogue: the refusal must not depend on it (and must not reveal it)
        DB::table('s_user_jobrole')->insert(['id' => 77, 'sub_institute_id' => self::ORG, 'jobrole' => 'Senior Analyst']);
        DB::table('s_mobility_promotions')->where('id', $this->ravisPromotion)->update(['proposed_designation' => 'Senior Analyst']);

        [$status, $body] = $this->readiness($this->asha, $this->ravisPromotion);

        $this->assertSame(403, $status);
        $this->assertStringNotContainsString('Senior Analyst', (string) json_encode($body));
        $this->assertStringNotContainsString('jobrole', (string) json_encode($body));
    }
}
