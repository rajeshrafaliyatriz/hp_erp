<?php

namespace Tests\Feature;

use App\Services\Competency\EvidenceRecorder;
use App\Services\Competency\EvidenceSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A step S2 (7 Dec 2026): the one writer of competency evidence, and the settings that gate what a fact may do to a level. "Post it, then read it back" for both.
 */
class EvidenceRecorderTest extends TestCase
{
    use BuildsEvidenceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
    }

    private function fact(array $over = []): array
    {
        return array_merge([
            'tenant' => self::ET, 'user_id' => 63, 'competency_id' => 5, 'source_type' => 'lms_assessment', 'source_id' => 70, 'course_id' => 12,
            'outcome' => 'assessment_passed', 'direction' => 'positive', 'verification' => 'system', 'level_allowed' => 3, 'rule_key' => 'assessment_course_level', 'applied_note' => 'Passed with 82%.',
            'recorded_by' => 63,
        ], $over);
    }

    public function test_a_fact_is_written_and_read_back_with_everything_the_rule_decided(): void
    {
        $result = (new EvidenceRecorder())->record($this->fact());

        $this->assertSame('created', $result['status']);
        $row = DB::table('competency_evidence')->find($result['id']);
        $this->assertSame(self::ET, (int) $row->sub_institute_id);
        $this->assertSame(63, (int) $row->user_id);
        $this->assertSame(5, (int) $row->competency_id);
        $this->assertSame('lms_assessment', $row->source_type);
        $this->assertSame(70, (int) $row->source_id);
        $this->assertSame(12, (int) $row->course_id);
        $this->assertSame('positive', $row->direction);
        $this->assertSame('system', $row->verification);
        $this->assertSame(3, (int) $row->level_allowed);
        $this->assertSame('assessment_course_level', $row->rule_key);
        $this->assertSame('Passed with 82%.', $row->applied_note);
    }

    public function test_the_same_fact_twice_is_one_row_and_a_changed_fact_updates_it(): void
    {
        $recorder = new EvidenceRecorder();
        $first = $recorder->record($this->fact());
        $again = $recorder->record($this->fact());

        $this->assertSame('unchanged', $again['status']);
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(1, DB::table('competency_evidence')->count());

        $changed = $recorder->record($this->fact(['level_allowed' => 4, 'applied_note' => 'Raised by a rule change.']));
        $this->assertSame('updated', $changed['status']);
        $this->assertSame(1, DB::table('competency_evidence')->count());
        $this->assertSame(4, (int) DB::table('competency_evidence')->value('level_allowed'));
    }

    public function test_two_competencies_are_two_rows_and_another_organisation_is_its_own_row(): void
    {
        $recorder = new EvidenceRecorder();
        $recorder->record($this->fact());
        $recorder->record($this->fact(['competency_id' => 6]));
        $recorder->record($this->fact(['tenant' => self::EO]));

        $this->assertSame(3, DB::table('competency_evidence')->count());
        $this->assertSame(2, DB::table('competency_evidence')->where('sub_institute_id', self::ET)->count());
        $this->assertSame(1, DB::table('competency_evidence')->where('sub_institute_id', self::EO)->count());
    }

    public function test_a_fact_with_no_competency_or_no_person_or_no_source_is_refused_not_written(): void
    {
        $recorder = new EvidenceRecorder();

        foreach ([['competency_id' => 0], ['competency_id' => null], ['user_id' => 0], ['source_id' => 0], ['source_type' => ''], ['tenant' => 0]] as $bad) {
            $this->assertSame('skipped', $recorder->record($this->fact($bad))['status'], json_encode($bad));
        }
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_what_hr_dismissed_stays_dismissed_when_the_fact_is_written_again(): void
    {
        $recorder = new EvidenceRecorder();
        $id = $recorder->record($this->fact())['id'];
        DB::table('competency_evidence')->where('id', $id)->update(['dismissed_reason' => 'not relevant', 'dismissed_by' => 28, 'dismissed_at' => '2026-12-06 10:00:00']);

        $recorder->record($this->fact(['level_allowed' => 2]));

        $row = DB::table('competency_evidence')->find($id);
        $this->assertSame('not relevant', $row->dismissed_reason);
        $this->assertSame(28, (int) $row->dismissed_by);
        $this->assertSame(2, (int) $row->level_allowed);
    }

    public function test_it_writes_to_the_old_shape_of_the_table_leaving_the_new_columns_out(): void
    {
        \Illuminate\Support\Facades\Schema::drop('competency_evidence');
        $this->buildEvidenceTable(false);

        $result = (new EvidenceRecorder())->record($this->fact());

        $this->assertSame('created', $result['status']);
        $row = DB::table('competency_evidence')->find($result['id']);
        $this->assertSame('lms_assessment', $row->source_type);
        $this->assertObjectNotHasProperty('level_allowed', $row);
        $this->assertSame('unchanged', (new EvidenceRecorder())->record($this->fact())['status']);
    }

    public function test_a_missing_table_writes_nothing_and_does_not_throw(): void
    {
        \Illuminate\Support\Facades\Schema::drop('competency_evidence');

        $result = (new EvidenceRecorder())->record($this->fact());

        $this->assertSame('skipped', $result['status']);
    }

    public function test_withdraw_marks_only_the_positive_rows_of_that_task_and_person(): void
    {
        $recorder = new EvidenceRecorder();
        $recorder->record($this->fact(['source_type' => 'task', 'source_id' => 9, 'verification' => 'verified']));
        $recorder->record($this->fact(['source_type' => 'task', 'source_id' => 9, 'verification' => 'verified', 'user_id' => 64]));
        $recorder->record($this->fact(['source_type' => 'task', 'source_id' => 10, 'verification' => 'verified']));

        $changed = $recorder->withdraw(self::ET, 'task', 9, 63, 'withdrawn: the task was reopened');

        $this->assertSame(1, $changed);
        $this->assertSame('withdrawn', DB::table('competency_evidence')->where('source_id', 9)->where('user_id', 63)->value('verification'));
        $this->assertSame('verified', DB::table('competency_evidence')->where('source_id', 9)->where('user_id', 64)->value('verification'));
        $this->assertSame('verified', DB::table('competency_evidence')->where('source_id', 10)->value('verification'));
    }

    public function test_the_settings_are_saved_and_read_back_per_organisation_and_a_stored_five_reads_as_four(): void
    {
        $settings = new EvidenceSettings();
        $this->assertSame('automatic', $settings->for(self::ET)['evidence_mode'], 'unsaved reads as the owner-approved automatic default');

        $saved = $settings->save(self::ET, ['evidence_mode' => 'automatic', 'max_auto_level' => 5, 'task_moves_level' => true, 'task_min_verified' => 4, 'not_a_key' => 'x'], 28);

        $this->assertSame('automatic', $saved['evidence_mode']);
        $this->assertSame(4, $saved['max_auto_level'], 'level 5 can never be switched on');
        $this->assertTrue($saved['task_moves_level']);
        $this->assertSame(4, $saved['task_min_verified']);
        $this->assertSame(180, $saved['task_window_days'], 'a key that was not sent keeps its default');
        $this->assertSame($saved, (new EvidenceSettings())->for(self::ET), 'read back from the store');
        $this->assertSame('automatic', (new EvidenceSettings())->for(self::EO)['evidence_mode'], 'another organisation is untouched and uses the automatic default');
        $this->assertSame(0, DB::table('s_competency_settings')->where('key', 'not_a_key')->count());
    }

    public function test_unreadable_settings_read_as_the_defaults(): void
    {
        \Illuminate\Support\Facades\Schema::drop('s_competency_settings');

        $this->assertSame(EvidenceSettings::DEFAULTS, (new EvidenceSettings())->for(self::ET));
    }
}
