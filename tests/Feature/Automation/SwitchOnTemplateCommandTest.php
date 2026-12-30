<?php

namespace Tests\Feature\Automation;

use App\Console\Commands\AutomationsSwitchOnTemplate;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CompetencyProvider;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Services\Events\EventRecorder;
use App\Support\Competency\PlanOverdue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * `automations:switch-on-template`: switching a ready-made workflow on for one organisation where nobody can click (the live pilot, the proof on dev).
 *
 * What is pinned, and why:
 *   - a dry run is the default and writes NOTHING (not a workflow, a version, an event), and says before anyone says "go" who the owner would be, what the workflow does, whether
 *     a copy is already there and how many plans the next morning sweep would announce;
 *   - that count is written from the rule's words, so every clause of the rule has a plan that only that clause keeps out (the plans in `plans()` say which);
 *   - `--apply` makes exactly one workflow and one published version through the service, and a second `--apply` makes nothing, even when somebody else made the copy a moment after the
 *     first look;
 *   - it refuses, in a sentence and without writing, an unknown template, a template that is not for a whole organisation, an owner who is not an active administrator of THAT
 *     organisation, an organisation that does not exist, a bad number, and the live connection without --apply;
 *   - a switch-on that fails half way leaves nothing behind.
 *
 * The frozen "now" is Monday 14 Dec 2026, 10:00 UTC, so "today" is 2026-12-14. Organisation 1 is the one switched on; organisation 2 is the neighbour that must never be touched.
 */
class SwitchOnTemplateCommandTest extends TestCase
{
    use BuildsAutomationWorld;

    private const KEY = 'competency.plan_overdue_follow_up';

    private const COMMAND = 'automations:switch-on-template';

    /** @var array{id: int, profile: int, h: array<string, string>, name: string} */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        ProviderRegistry::useProviders([new CoreProvider(), new CompetencyProvider()]);

        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 30)->default('active');
            $t->string('approval_status', 30)->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'Org One'], ['id' => self::T2, 'SchoolName' => 'Org Two']]);

        $this->admin = $this->someone('administrator', 'Anita', 'Admin');
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── the world ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{id: int, profile: int, h: array<string, string>, name: string} */
    private function someone(string $role, string $first, string $last, int $tenant = self::T, array $over = []): array
    {
        return $this->person($role, [], $tenant, ['first_name' => $first, 'last_name' => $last] + $over) + ['name' => $first . ' ' . $last];
    }

    private function plan(array $person, string $title, string $due, array $extra = [], int $tenant = self::T): int
    {
        return (int) DB::table('s_competency_development_plans')->insertGetId($extra + ['sub_institute_id' => $tenant, 'title' => $title, 'user_id' => $person['id'], 'status' => 'active', 'due_date' => $due]);
    }

    /**
     * Organisation 1's people and plans, each plan there for ONE reason (the letter says which clause of the rule decides it). Today is 2026-12-14.
     *
     * Kept out: c due today, d finished (completed_at), e 45 days late (outside the 30-day window), f rejected, h on hold, i deleted, j the person is switched off, l 31 days late,
     * n the person belongs to another organisation, o due tomorrow, p completed. Kept: a, b, g, k, q, r. Of those, b has been announced already.
     *
     * @return array<string, int> plan letter => plan id
     */
    private function plans(): array
    {
        $this->someone('hr_manager', 'Hema', 'Joshi');
        $manager = $this->someone('reporting_manager', 'Meera', 'Shah');
        $under = ['reporting_manager_id' => $manager['id']];
        $pia = $this->someone('employee', 'Pia', 'Rao', self::T, $under);
        $qadir = $this->someone('employee', 'Qadir', 'Ali', self::T, $under);
        $rhea = $this->someone('employee', 'Rhea', 'Nair', self::T, $under);
        $lena = $this->someone('employee', 'Lena', 'Das');
        $off = $this->someone('employee', 'Otto', 'Gone', self::T, $under + ['status' => 0]);
        $omar = $this->someone('employee', 'Omar', 'Orphan', self::T, ['reporting_manager_id' => $off['id']]);
        $x2 = $this->someone('employee', 'Xena', 'Other', self::T2);

        $plans = [
            'a' => $this->plan($pia, 'a one day late', '2026-12-13'),
            'b' => $this->plan($qadir, 'b ten days late, stored as overdue', '2026-12-04', ['status' => 'overdue']),
            'c' => $this->plan($rhea, 'c due today', '2026-12-14'),
            'd' => $this->plan($pia, 'd finished', '2026-12-10', ['completed_at' => '2026-12-12 09:00:00']),
            'e' => $this->plan($qadir, 'e forty-five days late', '2026-10-30'),
            'f' => $this->plan($rhea, 'f rejected', '2026-12-09', ['approval_status' => 'rejected']),
            'g' => $this->plan($lena, 'g no manager', '2026-12-12'),
            'h' => $this->plan($pia, 'h on hold', '2026-12-10', ['status' => 'on_hold']),
            'i' => $this->plan($pia, 'i deleted', '2026-12-10', ['deleted_at' => '2026-12-11 08:00:00']),
            'j' => $this->plan($off, 'j person switched off', '2026-12-10'),
            'k' => $this->plan($qadir, 'k exactly thirty days late', '2026-11-14'),
            'l' => $this->plan($qadir, 'l thirty-one days late', '2026-11-13'),
            'n' => $this->plan($x2, 'n person of another organisation', '2026-12-10'),
            'o' => $this->plan($rhea, 'o due tomorrow', '2026-12-15'),
            'p' => $this->plan($rhea, 'p completed', '2026-12-10', ['status' => 'completed']),
            'q' => $this->plan($rhea, 'q waiting for approval', '2026-12-11', ['approval_status' => 'pending_approval']),
            'r' => $this->plan($omar, 'r manager switched off', '2026-12-08'),
        ];
        // Organisation 2's own plan: not counted for organisation 1.
        $plans['m'] = $this->plan($x2, 'm other organisation', '2026-12-10', [], self::T2);
        // The sweep announced plan b on an earlier morning (the event carries the sweep's own key).
        app(EventRecorder::class)->record(PlanOverdue::EVENT, self::T, 'development_plan', $plans['b'], null, ['plan_id' => $plans['b']], null, PlanOverdue::key(self::T, $plans['b'], '2026-12-04'));

        return $plans;
    }

    /** @return array<string, int> how many rows every table the command could write to holds */
    private function snapshot(): array
    {
        $out = [];
        foreach (['g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_event', 'g2g_event_delivery', 'g2g_notification',
            's_competency_development_plans', 'school_setup', 'tbluser'] as $table) {
            $out[$table] = DB::table($table)->count();
        }

        return $out;
    }

    /**
     * Run the command. By default for organisation 1 with its administrator as owner; the caller overrides what it is testing.
     *
     * @param  array<string, mixed>  $over
     * @return array{0: int, 1: string} the exit code and everything the command printed
     */
    private function switchOn(array $over = [], bool $apply = false): array
    {
        $args = $over + ['template' => self::KEY, '--tenant' => (string) self::T, '--owner' => (string) $this->admin['id']];
        $exit = Artisan::call(self::COMMAND, $args + ($apply ? ['--apply' => true] : []));

        return [$exit, $this->printed()];
    }

    /** What the last command printed, with Windows line ends turned into plain ones so a line can be matched with ^ and $. */
    private function printed(): string
    {
        return str_replace("\r\n", "\n", Artisan::output());
    }

    private function assertNothingWritten(array $before, string $why): void
    {
        $this->assertSame($before, $this->snapshot(), $why);
    }

    // ─── the dry run ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_dry_run_writes_nothing_and_says_who_owns_it_what_it_does_and_how_many_plans_the_next_sweep_would_announce(): void
    {
        $plans = $this->plans();
        $before = $this->snapshot();

        [$exit, $out] = $this->switchOn();

        $this->assertSame(0, $exit);
        $this->assertNothingWritten($before, 'a dry run is the default and writes nothing: no workflow, no version, no event');
        $this->assertStringContainsString('DRY RUN on connection ' . DB::getDefaultConnection() . ' (database', $out);
        $this->assertStringContainsString('nothing is written. Add --apply to switch it on.', $out);
        $this->assertMatchesRegularExpression('/^Organisation\s+1 \(Org One\)$/m', $out);
        $this->assertStringContainsString('Ready-made     competency.plan_overdue_follow_up: "Follow up when a development plan is overdue"', $out);
        $this->assertMatchesRegularExpression('/^Owner\s+user ' . $this->admin['id'] . ', Anita Admin \(an active administrator of this organisation\)$/m', $out);
        $this->assertStringContainsString('It does        When a development plan is overdue, give everyone who is an HR manager a task, then tell their manager.', $out);
        $this->assertStringContainsString('1. Give someone a task: everyone who is an HR manager. 1 person holds that role today.', $out);
        $this->assertStringContainsString('2. Tell someone: their manager. It depends on the person. 5 of 8 active people have no reporting manager recorded, and for them this step stops the run with a plain sentence.', $out);
        $this->assertStringContainsString('no copy exists in this organisation', $out);

        // The first run, counted from the rule: a, b, g, k, q, r fit (6); b was announced before; so five plans, three with a manager to tell, two with none, five tasks.
        $this->assertMatchesRegularExpression('/plans that fit the rule today\s+6\b/', $out);
        $this->assertMatchesRegularExpression('/told about before \(never again\)\s+1\b/', $out);
        $this->assertMatchesRegularExpression('/plans the next sweep would announce\s+5\b/', $out);
        $this->assertMatchesRegularExpression('/person has a manager to tell\s+3 \(3 notices\)/', $out);
        $this->assertMatchesRegularExpression('/no manager recorded\s+2 \(the run is shown as failed/', $out);
        $this->assertMatchesRegularExpression('/follow-up tasks\s+5 \(5 plans x 1 HR manager\)/', $out);
        $this->assertMatchesRegularExpression('/plan ids\s+' . implode(', ', [$plans['k'], $plans['r'], $plans['q'], $plans['g'], $plans['a']]) . '$/m', $out, 'oldest due date first');
        $this->assertStringContainsString('Dry run: nothing was written. Run again with --apply to switch it on.', $out);
    }

    public function test_the_count_follows_each_clause_of_the_rule_and_belongs_to_the_organisation_asked_about(): void
    {
        $this->plans();
        $this->someone('hr_manager', 'Hema', 'Two', self::T2);
        $admin2 = $this->someone('administrator', 'Anita', 'Two', self::T2);

        [, $one] = $this->switchOn();
        [, $two] = $this->switchOn(['--tenant' => (string) self::T2, '--owner' => (string) $admin2['id']]);

        $this->assertMatchesRegularExpression('/plans that fit the rule today\s+6\b/', $one);
        $this->assertMatchesRegularExpression('/plans that fit the rule today\s+1\b/', $two, 'organisation 2 has one plan of its own and it is the only one counted there');
        $this->assertMatchesRegularExpression('/plans the next sweep would announce\s+1\b/', $two);
        $this->assertStringContainsString('Organisation   2 (Org Two)', $two);
    }

    public function test_an_organisation_with_no_overdue_plans_and_nobody_in_the_hr_role_is_warned_before_anyone_says_go(): void
    {
        DB::table('school_setup')->insert(['id' => 3, 'SchoolName' => 'Org Three']);
        $admin3 = $this->someone('administrator', 'Anita', 'Three', 3);

        [$exit, $out] = $this->switchOn(['--tenant' => '3', '--owner' => (string) $admin3['id']]);

        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/plans the next sweep would announce\s+0\b/', $out);
        $this->assertStringNotContainsString('plan ids', $out);
        $this->assertStringContainsString('NOBODY holds that role in this organisation today, so every run would stop at this step: give the role to someone first.', $out);
        $this->assertMatchesRegularExpression('/follow-up tasks\s+0: nobody holds the HR manager role here/', $out);
    }

    // ─── --apply ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_apply_makes_exactly_one_workflow_and_one_published_version_for_that_organisation_and_a_second_apply_makes_nothing(): void
    {
        $this->plans();
        $before = $this->snapshot();

        [$exit, $out] = $this->switchOn([], true);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('APPLY on connection', $out);
        $workflows = DB::table(Tables::AUTOMATION)->get();
        $this->assertCount(1, $workflows);
        $w = $workflows[0];
        $this->assertSame(
            [self::T, 'Follow up when a development plan is overdue', 'competency', 'tenant', 0, $this->admin['id'], Status::ACTIVE, 'event', 'development_plan.overdue', self::KEY],
            [(int) $w->sub_institute_id, $w->name, $w->module, $w->scope_type, (int) $w->scope_ref, (int) $w->owner_user_id, $w->status, $w->trigger_kind, $w->trigger_event, $w->template_key],
        );
        $this->assertSame('2026-12-14 10:00:00.000', $w->activated_at, 'it listens from now: switching on never replays the past');
        $this->assertNull($w->draft_definition);

        $versions = DB::table(Tables::VERSION)->where('automation_id', $w->id)->get();
        $this->assertCount(1, $versions, 'one published version');
        $this->assertSame([1, (int) $w->current_version_id, $this->admin['id']], [(int) $versions[0]->version_no, (int) $versions[0]->id, (int) $versions[0]->published_by]);
        $definition = json_decode($versions[0]->definition, true);
        $this->assertSame(['follow_up', 'tell_manager'], array_column($definition['steps'], 'key'));
        $this->assertSame(['competency'], $definition['meta']['modules']);
        $this->assertSame('When a development plan is overdue, give everyone who is an HR manager a task, then tell their manager.', $definition['meta']['summary']);
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'automation.created')->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'automation.activated')->count());
        $this->assertStringContainsString('Switched on: workflow #' . $w->id . ', "Follow up when a development plan is overdue", owner user ' . $this->admin['id'] . ', since 2026-12-14 10:00:00 UTC.', $out);
        $this->assertStringContainsString('Read back: status active, 1 published version, listens for development_plan.overdue, belongs to organisation 1.', $out);

        $after = $this->snapshot();
        $this->assertSame(0, DB::table(Tables::AUTOMATION)->where('sub_institute_id', self::T2)->count(), 'the neighbour was not touched');
        $this->assertSame($before['tbluser'], $after['tbluser']);
        $this->assertSame($before['s_competency_development_plans'], $after['s_competency_development_plans'], 'no plan was changed or added');

        // A second --apply, and a dry run after it, write nothing and say the copy is there.
        [$again, $outAgain] = $this->switchOn([], true);
        $this->assertSame(0, $again);
        $this->assertSame($after, $this->snapshot(), 'a second --apply changes nothing');
        $this->assertStringContainsString('a copy is already switched on (workflow #' . $w->id . ')', $outAgain);
        $this->assertStringContainsString('Already there: nothing was written.', $outAgain);
        [$dry, $outDry] = $this->switchOn();
        $this->assertSame(0, $dry);
        $this->assertSame($after, $this->snapshot());
        $this->assertStringContainsString('Dry run: a copy is already there, so --apply would write nothing.', $outDry);
    }

    public function test_the_copy_of_another_organisation_does_not_count_and_an_archived_copy_does_not_block(): void
    {
        $template = (new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata');
        $theirs = $this->someone('administrator', 'Anita', 'Two', self::T2);
        $this->workflow($template['definition'], ['sub_institute_id' => self::T2, 'owner_user_id' => $theirs['id'], 'template_key' => self::KEY, 'module' => 'competency']);
        $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $this->admin['id'], 'template_key' => self::KEY, 'module' => 'competency', 'status' => Status::ARCHIVED, 'deleted_at' => '2026-12-01 00:00:00']);
        // removed by another road than "archive" (the row is marked deleted but its status was left at paused): it is gone, so it does not block either
        $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $this->admin['id'], 'template_key' => self::KEY, 'module' => 'competency', 'status' => Status::PAUSED, 'deleted_at' => '2026-12-02 00:00:00']);
        // archived but never marked deleted: the word "archived" alone is enough to say it is not there any more
        $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $this->admin['id'], 'template_key' => self::KEY, 'module' => 'competency', 'status' => Status::ARCHIVED]);
        // a switched-on workflow of ANOTHER ready-made template is not this one
        $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $this->admin['id'], 'template_key' => 'capability.gap_review', 'module' => 'competency']);

        [$exit] = $this->switchOn([], true);

        $this->assertSame(0, $exit);
        $this->assertSame(1, DB::table(Tables::AUTOMATION)->where('sub_institute_id', self::T)->where('template_key', self::KEY)->where('status', Status::ACTIVE)->count(), 'a new copy was made in organisation 1');
        $this->assertSame(1, DB::table(Tables::AUTOMATION)->where('sub_institute_id', self::T)->where('template_key', self::KEY)->whereNull('deleted_at')->where('status', '<>', Status::ARCHIVED)->count(), 'and it is the only one of this template that is still there');
        $this->assertSame(1, DB::table(Tables::AUTOMATION)->where('sub_institute_id', self::T2)->count(), 'and organisation 2 still has only its own');
        $this->assertSame(6, DB::table(Tables::AUTOMATION)->count(), 'nothing of the others was touched: the removed ones, the other template, the neighbour');
    }

    public function test_a_paused_or_a_draft_copy_is_left_as_it_is_and_the_command_says_so(): void
    {
        $template = (new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata');
        $paused = $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $this->admin['id'], 'template_key' => self::KEY, 'module' => 'competency', 'status' => Status::PAUSED]);
        $before = $this->snapshot();

        [$exit, $out] = $this->switchOn([], true);

        $this->assertSame(0, $exit);
        $this->assertNothingWritten($before, 'somebody paused it on purpose: it is not made again and not started again');
        $this->assertStringContainsString("a copy exists but is paused (workflow #{$paused})", $out);

        DB::table(Tables::AUTOMATION)->where('id', $paused)->update(['status' => Status::DRAFT]);
        [, $draft] = $this->switchOn([], true);
        $this->assertStringContainsString("a copy exists but is only a draft (workflow #{$paused})", $draft);
        $this->assertSame(1, DB::table(Tables::AUTOMATION)->count());
    }

    public function test_somebody_else_switching_it_on_between_the_first_look_and_the_lock_still_leaves_one_workflow(): void
    {
        $template = (new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata');
        $rival = $this->someone('administrator', 'Rival', 'Admin');
        RacedSwitchOnTemplate::$afterFirstLook = function () use ($template, $rival) {
            $this->workflow($template['definition'], ['sub_institute_id' => self::T, 'owner_user_id' => $rival['id'], 'template_key' => self::KEY, 'module' => 'competency', 'name' => 'Made by the other administrator']);
        };
        $command = new RacedSwitchOnTemplate();
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);

        $exit = $tester->execute(['template' => self::KEY, '--tenant' => (string) self::T, '--owner' => (string) $this->admin['id'], '--apply' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(['Made by the other administrator'], DB::table(Tables::AUTOMATION)->pluck('name')->all(), 'the check under the lock saw the other copy and made nothing');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'automation.created')->count(), 'and recorded nothing');
        $this->assertStringContainsString('Already there: a copy is already switched on', $tester->getDisplay());
        RacedSwitchOnTemplate::$afterFirstLook = null;
    }

    public function test_a_switch_on_that_fails_half_way_leaves_nothing_behind(): void
    {
        $this->plans();
        Schema::disableForeignKeyConstraints();
        Schema::drop('g2g_automation_version');   // the draft is written first; publishing the version is what fails
        Schema::enableForeignKeyConstraints();
        $workflows = DB::table(Tables::AUTOMATION)->count();
        $events = DB::table('g2g_event')->count();

        [$exit, $out] = $this->switchOn([], true);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('could not be switched on, and nothing was made', $out);
        $this->assertSame([$workflows, $events], [DB::table(Tables::AUTOMATION)->count(), DB::table('g2g_event')->count()], 'no half-made draft, no audit line for something that did not happen');
    }

    // ─── what it refuses ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_unknown_template_and_a_template_that_is_not_for_a_whole_organisation_are_refused_in_a_sentence(): void
    {
        $before = $this->snapshot();

        [$exit, $out] = $this->switchOn(['template' => 'no.such_thing'], true);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString("There is no ready-made workflow called 'no.such_thing' here. For a whole organisation you can use: ", $out);
        $this->assertStringContainsString(self::KEY, $out, 'it names what can be used');

        [$exit, $out] = $this->switchOn(['template' => 'personal.reminder'], true);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString("'personal.reminder' is for one person, one team or one department, not for a whole organisation", $out);

        $this->assertNothingWritten($before, 'a refusal writes nothing, with or without --apply');
    }

    public function test_an_owner_who_is_not_an_active_administrator_of_that_organisation_is_refused(): void
    {
        $hr = $this->someone('hr_manager', 'Hema', 'Joshi');
        $otherOrgAdmin = $this->someone('administrator', 'Anita', 'Two', self::T2);
        $switchedOff = $this->someone('administrator', 'Gone', 'Admin', self::T, ['status' => 0]);
        $deleted = $this->someone('administrator', 'Deleted', 'Admin', self::T, ['deleted_at' => '2026-12-01 00:00:00']);
        $flagOnly = $this->someone('employee', 'Flag', 'Only', self::T, ['is_admin' => 1]);
        $before = $this->snapshot();

        foreach (['an HR manager' => $hr['id'], 'an administrator of another organisation' => $otherOrgAdmin['id'], 'a switched-off administrator' => $switchedOff['id'],
            'a deleted administrator' => $deleted['id'], 'an employee who only carries the old admin flag' => $flagOnly['id'], 'nobody at all' => 987654] as $who => $id) {
            foreach ([false, true] as $apply) {
                [$exit, $out] = $this->switchOn(['--owner' => (string) $id], $apply);
                $this->assertSame(2, $exit, "$who, apply=" . var_export($apply, true));
                $this->assertStringContainsString("User {$id} is not an active administrator of organisation 1, so they cannot own the workflow.", $out, $who);
            }
        }
        $this->assertNothingWritten($before, 'nobody who may not own it ever got a workflow');
    }

    public function test_an_organisation_that_does_not_exist_is_refused_and_so_is_one_that_was_removed(): void
    {
        DB::table('school_setup')->insert(['id' => 5, 'SchoolName' => 'Removed Org', 'deleted_at' => '2026-12-01 00:00:00']);
        $before = $this->snapshot();

        foreach (['4242', '5'] as $tenant) {
            [$exit, $out] = $this->switchOn(['--tenant' => $tenant], true);
            $this->assertSame(2, $exit, $tenant);
            $this->assertStringContainsString("There is no organisation {$tenant} in this database, so nothing was switched on.", $out);
        }
        // Another organisation's number with this organisation's administrator is the owner's refusal, not a way in.
        [$exit, $out] = $this->switchOn(['--tenant' => (string) self::T2], true);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString('is not an active administrator of organisation 2', $out);
        $this->assertNothingWritten($before, 'nothing was written for any of them');
    }

    public function test_a_missing_or_unreadable_number_is_refused_before_anything_is_looked_up(): void
    {
        $before = $this->snapshot();

        foreach ([['--tenant' => 'abc'], ['--tenant' => '0'], ['--tenant' => '-3'], ['--owner' => 'abc'], ['--owner' => '0']] as $over) {
            [$exit, $out] = $this->switchOn($over, true);
            $option = array_key_first($over);
            $this->assertSame(2, $exit, json_encode($over));
            $this->assertStringContainsString("{$option} must be the id of ", $out);
        }
        // not given at all
        $this->assertSame(2, Artisan::call(self::COMMAND, ['template' => self::KEY, '--owner' => (string) $this->admin['id']]));
        $this->assertStringContainsString('--tenant must be the id of the organisation', $this->printed());
        $this->assertSame(2, Artisan::call(self::COMMAND, ['template' => self::KEY, '--tenant' => (string) self::T]));
        $this->assertStringContainsString('--owner must be the id of the administrator who will own the workflow', $this->printed());
        $this->assertNothingWritten($before, 'nothing was written');
    }

    public function test_the_live_connection_is_decided_by_its_name_alone_and_only_with_apply(): void
    {
        // Pure: the decision is made from the name alone, so it can be checked without ever opening that connection.
        $this->assertNull(AutomationsSwitchOnTemplate::connectionRefusal(null, false));
        $this->assertNull(AutomationsSwitchOnTemplate::connectionRefusal('', false));
        $this->assertNull(AutomationsSwitchOnTemplate::connectionRefusal('mysql_Dev', false), 'a connection that is not the live one needs no --apply');
        $this->assertStringContainsString('only used together with --apply', (string) AutomationsSwitchOnTemplate::connectionRefusal('live', false));
        $this->assertSame("There is no database connection called 'LIVE'.", AutomationsSwitchOnTemplate::connectionRefusal('LIVE', false), 'connection names are exact in Laravel, so a different spelling is simply not a connection');
        $this->assertStringContainsString('only used together with --apply', (string) AutomationsSwitchOnTemplate::connectionRefusal('db3', false), 'db3 is the same database under another name');
        $this->assertNull(AutomationsSwitchOnTemplate::connectionRefusal('live', true));
        $this->assertSame("There is no database connection called 'no_such_connection'.", AutomationsSwitchOnTemplate::connectionRefusal('no_such_connection', true));
    }

    /**
     * In the group `live-guard` so a mutation run can leave it out: with the guard broken on purpose this test would be the one that reaches for the live connection.
     */
    #[Group('live-guard')]
    public function test_the_live_connection_is_refused_before_a_single_query_without_apply_and_an_unknown_connection_never(): void
    {
        $default = DB::getDefaultConnection();
        $before = $this->snapshot();

        // Through the command: refused before a single query, and the default connection is still the one it was. (--apply with live is deliberately NOT run, here or anywhere.)
        foreach (['live', 'db3'] as $name) {
            [$exit, $out] = $this->switchOn(['--database' => $name]);
            $this->assertSame(2, $exit, $name);
            $this->assertStringContainsString('The live database is only used together with --apply', $out);
            $this->assertStringNotContainsString('DRY RUN on connection', $out, 'it did not even get as far as saying which database it is looking at');
        }
        [$exit, $out] = $this->switchOn(['--database' => 'no_such_connection'], true);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString("There is no database connection called 'no_such_connection'.", $out);
        $this->assertSame($default, DB::getDefaultConnection());
        $this->assertNothingWritten($before, 'nothing was written');
    }
}

/**
 * The real command, except that at the moment of its FIRST look for an existing copy something else happens (the hook): a second administrator switches the same workflow on after
 * the first look has seen nothing and before the command takes its lock. Two real processes could only do that by luck.
 */
class RacedSwitchOnTemplate extends AutomationsSwitchOnTemplate
{
    /** @var (\Closure(): void)|null */
    public static ?\Closure $afterFirstLook = null;

    private int $looks = 0;

    protected function existingCopy(int $tenant, string $key): ?object
    {
        $seen = parent::existingCopy($tenant, $key);
        if ($this->looks++ === 0 && self::$afterFirstLook !== null) {
            (self::$afterFirstLook)();
        }

        return $seen;
    }
}
