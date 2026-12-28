<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\InterviewRulesArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewPolicy;
use App\Services\Talent\InterviewReminders;
use App\Services\Talent\InterviewScorecardService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\Support\BuildsInterviewRulesWorld;
use Tests\Support\StandInInterviewerPack;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Interview rules (the twin of `WiringLedgerHiringStagesTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person could
 * really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the question that reader answers: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones in the world they run in (in-memory sqlite, the real roster, scorecards, events and routes, a frozen clock: 2027-03-10 12:00 UTC = 17:30 in India): the policy
 * itself, the blind rule (`InterviewBrief::others`, and the brief's `for`), the scorecard (`form` and `save`, through the employee's routes), the feedback state's three lists and the guest's brief,
 * the reminder timetable (`state`, `windowOpen`) and the sweep that asks it for everybody (`sweepTenant`, in a dry run), HR's Remind (`nudge`, `deliver`) and the guest links (`addGuest`,
 * `regenerate`, `extendFor`). Nothing here can send a message: the one seam of the guest e-mail is a recording copy.
 */
class WiringLedgerInterviewRulesTest extends TestCase
{
    use BuildsInterviewNoticeWorld;
    use BuildsInterviewRulesWorld;

    private InterviewRulesArea $area;

    private int $job;

    private int $application;

    /** an interview under way (it started 20 minutes ago and ends in ten) with Meera (12) and Dev (15) on the panel */
    private int $underWay;

    /** an interview that ended 30 hours ago, and one that ended 3 hours ago, each with Meera on the panel */
    private int $ended30;

    private int $ended3;

    private InterviewGuestLinks $links;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        $this->irPolicyTable();
        $this->assertSame(self::ORG, self::IR_A, 'the organisation of the interview world is the one these rules are saved for');

        $this->area = new InterviewRulesArea();
        $this->links = $this->nwRecordingMail();

        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah']);
        $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel']);
        $this->job = $this->iwPosting();
        $this->application = $this->iwApplication($this->job);
        $this->ivPack->use(StandInInterviewerPack::pack($this->application));

        $this->underWay = $this->ivInterview($this->application, [12, 15], ['job_id' => $this->job], -10 / 60)->id;
        $this->ended30 = $this->ivInterview($this->application, [12], ['job_id' => $this->job], 30.0)->id;
        $this->ended3 = $this->ivInterview($this->application, [12], ['job_id' => $this->job], 3.0)->id;
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    // ── saving a version ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Save one setting as the organisation's own rule (replacing any earlier flip), then check the reader sees it. */
    private function saved(string $key, mixed $value): void
    {
        $this->irSave([$key => $value]);

        $this->assertNotSame([], app(InterviewPolicy::class)->saved(self::ORG), 'the flipped version is read through the organisation\'s own rules');
    }

    private function schedule(int $interview): object
    {
        return DB::table('talent_interview_schedules')->where('id', $interview)->first();
    }

    /** Meera's roster row on an interview, with how many reminders she has had and when the last one went (UTC text). */
    private function reminded(int $interview, int $sent, ?string $last): void
    {
        DB::table('talent_interview_interviewers')->where('interview_id', $interview)->where('user_id', 12)->update(['reminders_sent' => $sent, 'last_reminded_at' => $last]);
    }

    /** Both of Meera's interviews as a person who has never been reminded. */
    private function nobodyReminded(): void
    {
        $this->reminded($this->ended30, 0, null);
        $this->reminded($this->ended3, 0, null);
    }

    // ── the readers, each asked its own question ────────────────────────────────────────────────────────────────────────────────

    /** "Can the person on the panel read the others' scorecards before submitting their own?" */
    private function viaOthers(): bool
    {
        return app(InterviewBrief::class)->others($this->underWay, self::ORG, $this->ivRow($this->underWay, 12), false)['visible'];
    }

    private function viaBriefFor(): bool
    {
        return app(InterviewBrief::class)->for($this->underWay, self::ORG, 12)['others']['visible'];
    }

    /** The scorecard form, in the brief the employee's route gives: how many hours it says a submitted scorecard can be changed for. */
    private function viaForm(): mixed
    {
        return $this->ivBrief($this->underWay, 12)->assertOk()->json('data.my_scorecard.edit_window_hours');
    }

    /** A scorecard submitted on an interview under way, changed 30 hours later through the employee's route: the status of that change. */
    private function viaSave(): int
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -10 / 60)->id;
        $this->ivSubmit($id, 12, $this->ivCard())->assertOk();

        $this->ivFreezeClock('2027-03-11 18:00:00');
        $status = $this->ivPut($id, 12, ['comments' => 'Changed after sleeping on it, with a better example.'])->getStatusCode();
        $this->ivFreezeClock(self::NOW);

        return $status;
    }

    private function viaForUser(): bool
    {
        return InterviewFeedbackState::forUser(self::ORG, 12, [$this->ended30])[$this->ended30]['overdue'];
    }

    private function viaPending(): bool
    {
        foreach (InterviewFeedbackState::pendingByInterview(self::ORG)[$this->ended30]['pending'] as $person) {
            if ($person['user_id'] === 12) {
                return $person['overdue'];
            }
        }

        $this->fail('Meera owes a scorecard on the interview that ended 30 hours ago');
    }

    private function viaParticipants(): bool
    {
        return InterviewFeedbackState::participantsByInterview(self::ORG, [$this->ended30])[$this->ended30][0]['overdue'];
    }

    /** The outside guest's own brief of an interview that ended 30 hours ago: is their missing scorecard overdue? (The guest and the interview are taken away again, so the sweep counts nobody else.) */
    private function viaGuestBrief(): bool
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], 30.0)->id;
        $guest = $this->nwGuest($id);

        $overdue = app(InterviewBrief::class)->forParticipant($id, self::ORG, $guest)['my_scorecard']['overdue'];

        DB::table('talent_interview_interviewers')->where('interview_id', $id)->delete();
        DB::table('talent_interview_schedules')->where('id', $id)->delete();

        return $overdue;
    }

    /** @return array{0: bool, 1: string, 2: ?string} is a reminder due for Meera on this interview now, why not, and when it falls due */
    private function viaState(int $interview): array
    {
        $when = InterviewReminders::state($this->ivRow($interview, 12), $this->schedule($interview), self::ORG);

        return [$when['due'], $when['why'], $when['due_at']?->toIso8601String()];
    }

    /** @return array<string, int> what the sweep would do for the organisation in a dry run: how many are due, not yet due, waiting for the morning and at the cap */
    private function viaSweep(): array
    {
        return Arr::only(InterviewReminders::sweepTenant(self::ORG, true, 100), ['due', 'not_yet', 'outside_hours', 'capped']);
    }

    /** HR presses Remind for a person who was reminded 3 hours ago: the answer and its code. */
    private function viaNudge(): array
    {
        // the reminder HR sent a moment ago in an earlier question is not there to be found again: each question starts from a person who was reminded 3 hours ago and nothing else
        DB::table('g2g_event')->delete();
        $this->reminded($this->ended30, 1, '2027-03-10 09:00:00');
        $answer = InterviewReminders::nudge(self::ORG, $this->ended30, (int) $this->ivRow($this->ended30, 12)->id, 1);

        return [$answer['http'], $answer['code']];
    }

    /** A reminder HR asks for twice in the same hour: the sentence the second says, which names how long a person is left alone. */
    private function viaDeliver(): string
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -10 / 60)->id;
        $schedule = $this->schedule($id);

        InterviewReminders::deliver($this->ivRow($id, 12), $schedule, self::ORG, 'hr', 1);
        $again = InterviewReminders::deliver($this->ivRow($id, 12), $schedule, self::ORG, 'hr', 1);

        return $again['code'] . ': ' . $again['reason'];
    }

    /** An outside guest HR adds to an interview under way: until when their access lasts. */
    private function viaAddGuest(): string
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -10 / 60)->id;
        $added = $this->links->addGuest(self::ORG, $id, 'Dr. Rao', 'rao.' . $id . '@outside.example.test', null);
        $this->assertTrue($added['ok'], $added['message']);

        return (string) DB::table('talent_interview_interviewers')->where('id', $added['data']['participant']['id'])->value('access_expires_at');
    }

    /** A guest whose access has run out gets new details: until when the new access lasts. */
    private function viaRegenerate(): string
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -10 / 60)->id;
        $guest = $this->nwGuest($id, ['access_expires_at' => '2027-03-09 00:00:00']);

        $done = $this->links->regenerate(self::ORG, $id, $guest, null);
        $this->assertTrue($done['ok'], $done['message']);

        return (string) DB::table('talent_interview_interviewers')->where('id', $guest)->value('access_expires_at');
    }

    /** An interview with a guest on it is moved (its write-through asks `extendFor`): until when the guest's access now lasts. */
    private function viaExtend(): string
    {
        $id = $this->ivInterview($this->application, [12], ['job_id' => $this->job], -10 / 60)->id;
        $guest = $this->nwGuest($id, ['access_expires_at' => '2027-03-10 12:00:00']);

        $this->assertSame(1, $this->links->extendFor($id));

        return (string) DB::table('talent_interview_interviewers')->where('id', $guest)->value('access_expires_at');
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked. `prepare` puts the people's counters where the flip needs them (a setting that decides on a
     * counter needs one that has moved), and is run before each question.
     *
     * @return array<string, array{a: mixed, b: mixed, prepare: callable(): void, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $none = fn () => $this->nobodyReminded();
        $readers = [];

        // who may read the others' scorecards
        $readers['scorecard_visibility'] = ['a' => 'always', 'b' => 'never', 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::scorecardVisibility' => fn () => InterviewPolicy::scorecardVisibility(self::ORG),
            InterviewBrief::class . '::others' => fn () => $this->viaOthers(),
            InterviewBrief::class . '::for' => fn () => $this->viaBriefFor(),
        ]];

        // how long a submitted scorecard can still be changed
        $readers['edit_window_hours'] = ['a' => 48, 'b' => 12, 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::editWindowHours' => fn () => InterviewPolicy::editWindowHours(self::ORG),
            InterviewScorecardService::class . '::form' => fn () => $this->viaForm(),
            InterviewScorecardService::class . '::save' => fn () => $this->viaSave(),
        ]];

        // when a missing scorecard is overdue
        $readers['overdue_after_hours'] = ['a' => 48, 'b' => 12, 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::overdueAfterHours' => fn () => InterviewPolicy::overdueAfterHours(self::ORG),
            InterviewFeedbackState::class . '::forUser' => fn () => $this->viaForUser(),
            InterviewFeedbackState::class . '::pendingByInterview' => fn () => $this->viaPending(),
            InterviewFeedbackState::class . '::participantsByInterview' => fn () => $this->viaParticipants(),
            InterviewBrief::class . '::forParticipant' => fn () => $this->viaGuestBrief(),
        ]];

        // the first reminder: Meera has had none, on an interview that ended 3 hours ago
        $readers['first_after_minutes'] = ['a' => 0, 'b' => 600, 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::reminders' => fn () => InterviewPolicy::reminders(self::ORG)['first_after_minutes'],
            InterviewReminders::class . '::state' => fn () => $this->viaState($this->ended3),
            InterviewReminders::class . '::sweepTenant' => fn () => $this->viaSweep(),
        ]];

        // the next ones: Meera was reminded 3 hours ago on an interview that ended 30 hours ago
        $readers['repeat_every_hours'] = ['a' => 1, 'b' => 48, 'prepare' => function () {
            $this->nobodyReminded();
            $this->reminded($this->ended30, 1, '2027-03-10 09:00:00');
        }, 'readers' => [
            InterviewPolicy::class . '::reminders' => fn () => InterviewPolicy::reminders(self::ORG)['repeat_every_hours'],
            InterviewReminders::class . '::state' => fn () => $this->viaState($this->ended30),
            InterviewReminders::class . '::sweepTenant' => fn () => $this->viaSweep(),
        ]];

        // the most: Meera has had two, the last a day ago
        $readers['max'] = ['a' => 5, 'b' => 2, 'prepare' => function () {
            $this->nobodyReminded();
            $this->reminded($this->ended30, 2, '2027-03-09 11:00:00');
        }, 'readers' => [
            InterviewPolicy::class . '::reminders' => fn () => InterviewPolicy::reminders(self::ORG)['max'],
            InterviewReminders::class . '::state' => fn () => $this->viaState($this->ended30),
            InterviewReminders::class . '::sweepTenant' => fn () => $this->viaSweep(),
        ]];

        // the hours reminders go in: it is 17:30 on the organisation's clock
        foreach (['window_start' => ['08:00', '19:00'], 'window_end' => ['20:00', '17:00']] as $key => [$a, $b]) {
            $readers[$key] = ['a' => $a, 'b' => $b, 'prepare' => $none, 'readers' => [
                InterviewPolicy::class . '::reminders' => fn () => InterviewPolicy::reminders(self::ORG)[$key],
                InterviewReminders::class . '::windowOpen' => fn () => InterviewReminders::windowOpen(self::ORG),
                InterviewReminders::class . '::state' => fn () => $this->viaState($this->ended30),
                InterviewReminders::class . '::sweepTenant' => fn () => $this->viaSweep(),
            ]];
        }

        // HR's Remind
        $readers['manual_nudge_hours'] = ['a' => 1, 'b' => 12, 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::reminders' => fn () => InterviewPolicy::reminders(self::ORG)['manual_nudge_hours'],
            InterviewReminders::class . '::nudge' => fn () => $this->viaNudge(),
            InterviewReminders::class . '::deliver' => fn () => $this->viaDeliver(),
        ]];

        // how long a guest's access lasts
        $readers['guest_access_days'] = ['a' => 2, 'b' => 10, 'prepare' => $none, 'readers' => [
            InterviewPolicy::class . '::guestAccessDays' => fn () => InterviewPolicy::guestAccessDays(self::ORG),
            InterviewGuestLinks::class . '::addGuest' => fn () => $this->viaAddGuest(),
            InterviewGuestLinks::class . '::regenerate' => fn () => $this->viaRegenerate(),
            InterviewGuestLinks::class . '::extendFor' => fn () => $this->viaExtend(),
        ]];

        return $readers;
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['edit_window_hours', 'first_after_minutes', 'guest_access_days', 'manual_nudge_hours', 'max', 'overdue_after_hours', 'repeat_every_hours', 'scorecard_visibility', 'window_end', 'window_start'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(InterviewRulesArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new InterviewRulesArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($key, $case['a']);
            ($case['prepare'])();
            $withA = $observe();

            $this->saved($key, $case['b']);
            ($case['prepare'])();
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . " or " . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    /**
     * The answer of one reader under value A and under value B of a setting (what a flip looks at), so a test can say WHAT they are and not only that they differ.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function both(string $key, string $reader): array
    {
        $case = $this->cases()[$key];
        $answers = [];

        foreach (['a', 'b'] as $which) {
            $this->saved($key, $case[$which]);
            ($case['prepare'])();
            $answers[] = ($case['readers'][$reader])();
        }

        return $answers;
    }

    public function test_the_flips_move_the_answers_the_way_the_rules_say_and_not_only_somehow(): void
    {
        $reminders = InterviewReminders::class;
        $brief = InterviewBrief::class;
        $state = InterviewFeedbackState::class;

        // the blind rule: "always" lets a person read the others' scorecards before their own, "never" does not
        $this->assertSame([true, false], $this->both('scorecard_visibility', $brief . '::others'));
        $this->assertSame([true, false], $this->both('scorecard_visibility', $brief . '::for'));

        // 48 hours or 12: what the form says, and whether a scorecard changed 30 hours after it was submitted is accepted (200) or locked (422)
        $this->assertSame([48, 12], $this->both('edit_window_hours', InterviewScorecardService::class . '::form'));
        $this->assertSame([200, 422], $this->both('edit_window_hours', InterviewScorecardService::class . '::save'));

        // an interview that ended 30 hours ago is not overdue after 48 hours and is after 12, in every list that says so
        foreach ([$state . '::forUser', $state . '::pendingByInterview', $state . '::participantsByInterview', $brief . '::forParticipant'] as $reader) {
            $this->assertSame([false, true], $this->both('overdue_after_hours', $reader), $reader);
        }

        // the first reminder: due at once, or ten hours after the end (so not yet, three hours after it ended)
        [$now, $later] = $this->both('first_after_minutes', $reminders . '::state');
        $this->assertSame([true, 'due'], [$now[0], $now[1]]);
        $this->assertSame([false, 'not_yet', '2027-03-11T00:30:00+05:30'], [$later[0], $later[1], $later[2]], 'the interview ended at 14:30 on the organisation\'s clock, so ten hours later is 00:30 the next day');
        $this->assertSame([['due' => 2, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0], ['due' => 1, 'not_yet' => 1, 'outside_hours' => 0, 'capped' => 0]], $this->both('first_after_minutes', $reminders . '::sweepTenant'));

        // the next one: an hour after the last, or two days
        $this->assertSame([[true, 'due'], [false, 'not_yet']], array_map(static fn (array $s): array => [$s[0], $s[1]], $this->both('repeat_every_hours', $reminders . '::state')));
        $this->assertSame([['due' => 2, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0], ['due' => 1, 'not_yet' => 1, 'outside_hours' => 0, 'capped' => 0]], $this->both('repeat_every_hours', $reminders . '::sweepTenant'));

        // the most: five, so a third is due after two; two, so there is no third
        $this->assertSame([[true, 'due'], [false, 'cap']], array_map(static fn (array $s): array => [$s[0], $s[1]], $this->both('max', $reminders . '::state')));
        $this->assertSame([['due' => 2, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0], ['due' => 1, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 1]], $this->both('max', $reminders . '::sweepTenant'));

        // the hours: 17:30 on the organisation's clock is inside 08:00 to 20:00 and outside 19:00 to 20:00 and outside 08:00 to 17:00
        foreach (['window_start', 'window_end'] as $key) {
            $this->assertSame([true, false], $this->both($key, $reminders . '::windowOpen'), $key);
            $this->assertSame([[true, 'due'], [false, 'outside_hours']], array_map(static fn (array $s): array => [$s[0], $s[1]], $this->both($key, $reminders . '::state')), $key);
            $this->assertSame([['due' => 2, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0], ['due' => 0, 'not_yet' => 0, 'outside_hours' => 2, 'capped' => 0]], $this->both($key, $reminders . '::sweepTenant'), $key);
        }

        // HR's Remind for somebody reminded three hours ago: allowed if they are only left alone for an hour, refused (429) if for twelve
        $this->assertSame([[200, 'sent'], [429, 'recent']], $this->both('manual_nudge_hours', $reminders . '::nudge'));
        $this->assertSame(['recent: A reminder was sent less than an hour ago.', 'recent: A reminder was sent less than 12 hours ago.'], $this->both('manual_nudge_hours', $reminders . '::deliver'));

        // the guest's access: the interview ends at 12:10 UTC (it is under way), so two days or ten days after it
        foreach (['::addGuest', '::regenerate', '::extendFor'] as $reader) {
            $this->assertSame(['2027-03-12 12:10:00', '2027-03-20 12:10:00'], $this->both('guest_access_days', InterviewGuestLinks::class . $reader), $reader);
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($key, $case['a']);
                ($case['prepare'])();
                $first = $observe();

                $this->saved($key, $case['a']);
                ($case['prepare'])();

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_policy_readers_say_exactly_the_value_that_was_saved(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach (['a', 'b'] as $which) {
                $this->saved($key, $case[$which]);

                $answer = [
                    'scorecard_visibility' => InterviewPolicy::scorecardVisibility(self::ORG),
                    'edit_window_hours' => InterviewPolicy::editWindowHours(self::ORG),
                    'overdue_after_hours' => InterviewPolicy::overdueAfterHours(self::ORG),
                    'guest_access_days' => InterviewPolicy::guestAccessDays(self::ORG),
                ][$key] ?? InterviewPolicy::reminders(self::ORG)[$key];

                $this->assertSame($case[$which], $answer, "{$key} = " . json_encode($case[$which]));
            }
        }
    }

    public function test_one_setting_changed_leaves_every_other_reader_with_its_number(): void
    {
        $this->saved('edit_window_hours', 100);

        $this->assertSame(['after_own', 24, 3, 100], [InterviewPolicy::scorecardVisibility(self::ORG), InterviewPolicy::overdueAfterHours(self::ORG), InterviewPolicy::guestAccessDays(self::ORG), InterviewPolicy::editWindowHours(self::ORG)]);
        $this->assertSame(['first_after_minutes' => 60, 'repeat_every_hours' => 24, 'max' => 7, 'window_start' => '08:00', 'window_end' => '20:00', 'manual_nudge_hours' => 6], InterviewPolicy::reminders(self::ORG));
    }

    public function test_with_nothing_saved_every_reader_obeys_the_config_file_exactly_as_before_the_area_existed(): void
    {
        $this->irClear();

        $this->assertSame([], app(InterviewPolicy::class)->saved(self::ORG));
        $this->assertSame('after_own', InterviewPolicy::scorecardVisibility(self::ORG));
        $this->assertFalse($this->viaOthers(), 'the person has not submitted their own: they read nobody\'s');
        $this->assertSame(24, $this->viaForm());
        $this->assertSame(422, $this->viaSave(), 'a scorecard changed 30 hours after it was submitted is locked');
        $this->assertTrue($this->viaForUser(), 'an interview that ended 30 hours ago is overdue after 24');

        $this->nobodyReminded();
        $this->assertTrue($this->viaState($this->ended3)[0], 'a reminder is due an hour after the interview ended');
        $this->assertSame(['due' => 2, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0], $this->viaSweep());

        // config the way an operator may have set it: still what a person with nothing saved gets
        config(['talent_interviews.edit_window_hours' => 48, 'talent_interviews.overdue_after_hours' => 48, 'talent_interviews.reminders.first_after_minutes' => 600]);
        app(InterviewPolicy::class)->forget();

        $this->assertSame(48, $this->viaForm());
        $this->assertSame(200, $this->viaSave());
        $this->assertFalse($this->viaForUser());
        $this->assertFalse($this->viaState($this->ended3)[0]);
    }

    public function test_one_organisation_flipping_a_setting_never_changes_another_organisation(): void
    {
        $this->saved('edit_window_hours', 48);

        // another organisation, with its own person on its own interview, saved nothing: it has today's 24 hours
        $this->iwUser(['id' => 60, 'first_name' => 'Other', 'last_name' => 'Person'], self::OTHER_ORG);
        $job = $this->iwPosting([], self::OTHER_ORG);
        $app = $this->iwApplication($job, [], self::OTHER_ORG);
        $theirs = $this->ivInterview($app, [60], ['job_id' => $job], -10 / 60, self::OTHER_ORG)->id;

        $this->assertSame(24, $this->ivBrief($theirs, 60)->assertOk()->json('data.my_scorecard.edit_window_hours'));
        $this->assertSame(48, $this->viaForm());
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"talent.interview_rules"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertSame(35, $pairs, 'ten settings: 3 + 3 + 5 + 3 + 3 + 3 + 4 + 4 + 3 + 4 readers');
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerInterviewRulesTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
