<?php

namespace Tests\Feature\Fields;

use App\Domain\Reports\ReportModuleRegistry;
use App\Services\Fields\ReportFields;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Custom fields in REPORTS follow the same rules as custom fields on screens: the report builder asks `ReportFields`, which asks the resolver, instead of asking the table "which rows
 * name me, or say they are for everybody". Before this a field the platform offered and an organisation had switched on, or a field its group made for its branches, was on every form and
 * in no report; and a field limited to some roles, or marked sensitive, would have been offered to everybody who builds a report.
 *
 * Pinned here through the real report registry (`crm.leads`) and the real Field settings API.
 */
class ReportFieldsTest extends TestCase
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

    /** What the report builder lists as custom columns of `crm.leads` for an organisation. @return list<string> */
    private function reportable(int $org): array
    {
        $labels = array_map(
            static fn ($field) => $field->label,
            array_filter(app(ReportModuleRegistry::class)->fieldsFor('crm.leads', $org), static fn ($field) => $field->customFieldId !== null),
        );
        sort($labels);

        return array_values($labels);
    }

    private function lead(array $as, string $label, array $over = []): int
    {
        return $this->makeField($as, ['entity' => 'crm_leads', 'label' => $label, 'type' => 'text'] + $over);
    }

    public function test_an_organisation_reports_on_its_own_active_fields_and_nobody_elses(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $b = $this->fieldsAdmin(self::B);
        $this->lead($a, 'Source campaign');
        $hidden = $this->lead($a, 'Old badge');
        $this->lead($b, 'Their private field');
        $this->fapi('POST', "/fields/{$hidden}/hide", $a)->assertOk();

        $this->assertSame(['Source campaign'], $this->reportable(self::A), 'a hidden field is in no report, as it is on no form');
        $this->assertSame(['Their private field'], $this->reportable(self::B));
        $this->assertSame([], $this->reportable(self::C));
    }

    public function test_a_field_a_report_cannot_judge_for_the_reader_is_left_out(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $this->lead($a, 'Open question');
        $this->lead($a, 'Only for admins', ['view_roles' => ['administrator']]);
        $this->lead($a, 'Blood group', ['sensitive' => true]);

        $this->assertSame(['Open question'], $this->reportable(self::A), 'a role-limited field and a sensitive one are never offered to whoever opens a report');
    }

    public function test_an_offered_field_is_in_the_reports_of_the_organisations_that_switched_it_on_only(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $c = $this->fieldsAdmin(self::C);
        $this->makePlatformOwner($a);
        $field = $this->lead($a, 'Region of interest');
        $this->fapi('POST', "/fields/{$field}/offer", $a)->assertOk();

        $this->assertSame(['Region of interest'], $this->reportable(self::A), 'the organisation it came from keeps it');
        $this->assertSame([], $this->reportable(self::C), 'offered, not switched on: not C\'s field yet');

        $this->fapi('POST', "/fields/{$field}/org-state", $c, ['enabled' => true])->assertOk();
        $this->assertSame(['Region of interest'], $this->reportable(self::C));

        $this->fapi('POST', "/fields/{$field}/org-state", $c, ['enabled' => false])->assertOk();
        $this->assertSame([], $this->reportable(self::C), 'switched off again');
    }

    public function test_a_field_made_for_a_group_and_its_branches_is_in_the_branch_reports_and_not_in_anybody_elses(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $this->lead($a, 'Territory', ['scope' => 'group']);

        $this->assertSame(['Territory'], $this->reportable(self::A));
        $this->assertSame(['Territory'], $this->reportable(self::A1), 'the branch of A');
        $this->assertSame([], $this->reportable(self::B));
    }

    public function test_the_older_rule_still_answers_for_a_table_that_carries_no_governed_fields(): void
    {
        $this->assertNull(app(ReportFields::class)->for('some_other_table', self::A), 'null means: ask the table, as before');
        $this->rawField(self::A, ['table_name' => 'crm_leads', 'field_label' => 'Made the old way', 'common_to_all' => 1, 'sub_institute_id' => self::B]);

        $this->assertSame(['Made the old way'], $this->reportable(self::A), 'an old "on for everyone" field is still in everybody\'s reports');
        $this->assertSame(1, DB::table('tblcustom_fields')->count());
    }
}
