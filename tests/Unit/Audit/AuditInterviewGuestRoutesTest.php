<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Support\MenuRightsEnforcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE OUTSIDE-GUEST DOOR IN THE AUDIT LOG, AND THROUGH THE MIDDLEWARE OF THE API GROUP (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5).
 *
 * The five HR routes are declared (against the interview, tracking only its status, so the floor writes nothing for them: the typed line is written by the service) and the guest's own routes are
 * NOT: they carry no bearer token, so the coverage floor cannot see them, and the code writes the two lines of its own ("opened", "locked"). A save, a submission, an amendment and "did not
 * attend" are lines the scorecard service writes, so they appear exactly once. No line holds an e-mail address, a passcode, an address or a session.
 *
 * The routes sit in the `api` group, so TouchTokenActivity, RequireTwoFactorEnrolment, MirrorCrmAssignments, EnforceMenuRights and AuditChangeFloor still run on a guest call. Each reads the bearer token (or
 * a body field named `token`) and does nothing when there is none: proved here by a guest working through the whole door with every report of an exception being counted, and by the rule list never
 * naming a guest route.
 */
class AuditInterviewGuestRoutesTest extends TestCase
{
    use BuildsGuestInterviewWorld;
    use CreatesEventStore;

    private const TYPES = [
        'recruitment.guest_interviewer_added', 'recruitment.guest_access_viewed', 'recruitment.guest_access_regenerated', 'recruitment.guest_access_revoked', 'recruitment.guest_access_emailed',
        'recruitment.guest_opened_brief', 'recruitment.guest_access_locked',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    /** @return list<string> every line of the recruitment family, oldest first (the panel notices of slice S6 are not this test's business) */
    private function types(): array
    {
        return DB::table('g2g_event')->where('type', 'like', 'recruitment.%')->orderBy('id')->pluck('type')->all();
    }

    public function test_every_type_is_in_the_catalogue_once_under_recruitment_with_a_sentence_and_no_field_that_could_hold_a_secret(): void
    {
        $everywhere = '';
        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        foreach (self::TYPES as $type) {
            $this->assertSame(1, substr_count($everywhere, "'" . $type . "' =>"), $type . ' is defined exactly once');
            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, $type);
            $this->assertSame('recruitment', $definition['module'], $type);
            $this->assertSame('Interviews', $definition['sub_module'], $type);
            $this->assertSame('interview_schedule', $definition['subject'], $type);
            $this->assertNotSame('', trim((string) $definition['label']), $type);
            $this->assertNotSame('', trim((string) $definition['summary']), $type);
            $this->assertFalse(AuditCatalogue::failsClosed($type), $type . ' fails open, like every other Talent event');

            foreach (array_keys((array) ($definition['fields'] ?? [])) as $field) {
                $this->assertSame('status', $field, $type);
                $this->assertNotSame('never_store', ChangeSet::classify((string) $field));
            }
        }

        // the two lines of a guest's own say the guest's NAME first, because nobody was signed in
        foreach (['recruitment.guest_opened_brief'] as $type) {
            $this->assertStringStartsWith('{with:guest|', AuditCatalogue::definition($type)['summary']);
            $this->assertFalse(AuditCatalogue::definition($type)['changes'] ?? true);
        }
    }

    public function test_the_five_hr_routes_are_real_declared_with_their_types_and_well_formed_and_the_guest_routes_are_not_declared(): void
    {
        $expected = [
            ['POST', '/api/interview-schedules/5/guests', 'api/interview-schedules/{id}/guests', 'recruitment.guest_interviewer_added'],
            ['POST', '/api/interview-schedules/5/participants/7/access', 'api/interview-schedules/{id}/participants/{pid}/access', 'recruitment.guest_access_viewed'],
            ['POST', '/api/interview-schedules/5/participants/7/regenerate', 'api/interview-schedules/{id}/participants/{pid}/regenerate', 'recruitment.guest_access_regenerated'],
            ['POST', '/api/interview-schedules/5/participants/7/revoke', 'api/interview-schedules/{id}/participants/{pid}/revoke', 'recruitment.guest_access_revoked'],
            ['POST', '/api/interview-schedules/5/participants/7/resend', 'api/interview-schedules/{id}/participants/{pid}/resend', 'recruitment.guest_access_emailed'],
        ];

        foreach ($expected as [$verb, $uri, $pattern, $type]) {
            $route = app('router')->getRoutes()->match(Request::create($uri, $verb));

            $this->assertSame($pattern, $route->uri(), $uri);
            $declared = RouteDeclarations::find($verb, $route->uri(), $route->getActionName());
            $this->assertNotNull($declared, "$verb $pattern is declared");
            $this->assertSame($type, $declared['type']);
            $this->assertSame('talent_interview_schedules', $declared['table']);
            $this->assertSame('sub_institute_id', $declared['tenant']);
            $this->assertSame([], RouteDeclarations::problems("$verb $pattern", $declared));
        }

        foreach (['open', 'brief', 'resume-link', 'scorecard', 'scorecard/submit', 'attendance'] as $path) {
            $route = app('router')->getRoutes()->match(Request::create('/api/interview-guest/' . $path, 'POST'));
            $this->assertNull(RouteDeclarations::find('POST', $route->uri(), $route->getActionName()), $path . ' carries no staff token: nothing for the floor to read');
        }
    }

    public function test_the_guest_opening_the_brief_is_one_line_a_day_with_the_guests_name_and_nothing_else_about_them(): void
    {
        $guest = $this->gwGuest($this->gwInterview(), ['name' => 'Dr. Rao', 'email' => 'rao@outside.example.test']);
        $row = DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();
        $passcode = $this->gwPasscode($row);

        $this->gwOpen($row->access_id, $passcode, ['REMOTE_ADDR' => '203.0.113.99'])->assertOk();
        $this->gwOpen($row->access_id, $passcode)->assertOk();
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_opened_brief'], $this->types(), 'added once, opened twice the same day: one line of opening');

        $this->ivFreezeClock('2027-03-11 09:00:00');
        $this->gwOpen($row->access_id, $passcode)->assertOk();
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_opened_brief', 'recruitment.guest_opened_brief'], $this->types(), 'the next day: another');

        $line = DB::table('g2g_event')->where('type', 'recruitment.guest_opened_brief')->orderBy('id')->first();
        $this->assertNull($line->actor_id);
        $this->assertSame('anonymous', $line->actor_kind);
        $this->assertStringStartsWith('Dr. Rao opened the brief of an interview', (string) $line->summary);
        $this->assertSame('interview_schedule', $line->entity_type);
        $this->assertSame((int) $row->interview_id, (int) $line->entity_id);

        $everything = json_encode(DB::table('g2g_event')->get());
        foreach ([$passcode, str_replace('-', '', $passcode), 'rao@outside', $row->access_id, $row->passcode_nonce, '203.0.113.99', 'session'] as $needle) {
            $this->assertStringNotContainsString($needle, $everything, $needle . ' is in no line');
        }
    }

    public function test_the_lock_is_one_line_however_many_wrong_tries_follow_it(): void
    {
        $guest = $this->gwGuest($this->gwInterview(), ['name' => 'Dr. Rao']);
        $row = DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();

        for ($i = 0; $i < 9; $i++) {
            $this->gwOpen($row->access_id, 'AAAA-AAAA', ['REMOTE_ADDR' => '203.0.113.' . (10 + $i)]);
        }

        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_access_locked'], $this->types());
        $line = DB::table('g2g_event')->where('type', 'recruitment.guest_access_locked')->first();
        $this->assertStringContainsString('Dr. Rao', (string) $line->summary);
        $this->assertStringNotContainsString('AAAA', json_encode($line));
    }

    public function test_a_guests_scorecard_lines_are_the_ones_the_service_writes_once_each_and_they_hold_no_words_of_the_scorecard(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $session = $this->gwSession($guest);
        $body = $this->ivCard(['comments' => 'COMMENT-MARKER-TEXT', 'strengths' => 'STRENGTH-MARKER-TEXT', 'concerns' => 'CONCERN-MARKER-TEXT']);

        $this->gwPost('scorecard', ['session' => $session] + $body)->assertOk();
        $this->gwPost('scorecard', ['session' => $session] + $body)->assertOk();
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_opened_brief'], $this->types(), 'a draft, saved twice: nothing');

        $this->gwPost('scorecard/submit', ['session' => $session] + $body)->assertOk();
        $this->gwPost('scorecard/submit', ['session' => $session] + $body)->assertOk();
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_opened_brief', 'recruitment.scorecard_submitted'], $this->types(), 'one submission, one line (not two: this door writes none of its own)');

        $this->gwPost('attendance', ['session' => $session, 'attended' => true])->assertOk();
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_opened_brief', 'recruitment.scorecard_submitted'], $this->types(), 'saying "I did attend" when nothing changes writes nothing');

        $everything = json_encode(DB::table('g2g_event')->get());
        foreach (['MARKER-TEXT', 'Knows the syllabus well', $session] as $needle) {
            $this->assertStringNotContainsString($needle, $everything);
        }

        // the scorecard service has no user for a guest: the line says "somebody who was not signed in" (NOT "the system", which is what an actor of nothing used to read as), the way a
        // candidate's answer to an offer does, names the participant as a fact and carries the guest's NAME (never the e-mail address)
        $submitted = DB::table('g2g_event')->where('type', 'recruitment.scorecard_submitted')->first();
        $this->assertNull($submitted->actor_id);
        $this->assertSame('anonymous', $submitted->actor_kind);
        $this->assertStringContainsString('"participant_id":' . $guest->id, (string) $submitted->payload);
        $name = (string) DB::table('talent_interview_interviewers')->where('id', $guest->id)->value('guest_name');
        $this->assertNotSame('', $name);
        $this->assertStringContainsString('"interviewer":' . json_encode($name), (string) $submitted->payload);
        $this->assertStringNotContainsString((string) DB::table('talent_interview_interviewers')->where('id', $guest->id)->value('guest_email'), $everything, 'never the address');
    }

    public function test_a_guest_call_passes_every_middleware_of_the_api_group_without_a_trace_and_without_a_floor_line(): void
    {
        Exceptions::fake();

        $guest = $this->gwGuest($this->gwInterview());
        $row = DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();
        $session = $this->gwOpen($row->access_id, $this->gwPasscode($row))->assertOk()->json('data.session');
        $this->gwPost('brief', ['session' => $session])->assertOk();
        $this->gwPost('scorecard', ['session' => $session] + $this->ivCard())->assertOk();
        $this->gwPost('scorecard/submit', ['session' => $session] + $this->ivCard())->assertOk();
        $this->gwPost('attendance', ['session' => $session, 'attended' => true])->assertOk();
        $this->gwOpen($row->access_id, 'AAAA-AAAA')->assertStatus(403);

        // nothing was reported: no middleware tried to read a settings table, a token or a person for a request that has none
        Exceptions::assertNothingReported();

        // the coverage floor wrote no generic "something was changed" line for any of those POSTs, and the menu-rights shadow log wrote nothing
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count());
        foreach (['open', 'brief', 'resume-link', 'scorecard', 'scorecard/submit', 'attendance'] as $path) {
            $this->assertNull(MenuRightsEnforcement::match(Request::create('/api/interview-guest/' . $path, 'POST')), $path . ' is judged by no screen right');
        }
    }

    public function test_the_hr_routes_are_judged_by_the_recruitment_rule_in_shadow_and_never_refuse_on_it(): void
    {
        $this->assertSame('shadow', MenuRightsEnforcement::globalMode());

        foreach (['/api/interview-schedules/5/guests', '/api/interview-schedules/5/participants/7/access', '/api/interview-schedules/5/participants/7/revoke'] as $uri) {
            $match = MenuRightsEnforcement::match(Request::create($uri, 'POST'));

            $this->assertNotNull($match, $uri);
            $this->assertSame('recruitment', $match[0]);
            $this->assertSame('shadow', MenuRightsEnforcement::modeOf($match[0], $match[1]));
        }
    }
}
