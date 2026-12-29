<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Talent\ApplicationResumeLinkController;
use App\Services\Talent\ResumeStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsResumeWorld;
use Tests\Support\CreatesEventStore;
use Tests\Support\RecordingResumeDisk;
use Tests\TestCase;

/**
 * HR'S SIGNED LINK TO A RESUME (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026): `GET api/talent/applications/{id}/resume-link`, through the real router, the real gate and a real token.
 *
 * EXPECTED, written before the assertions:
 *   who         the administrator, HR and a recruiter get `{status: 1, data: {url, expires_at, file_name}}`; an employee is refused (403), nobody with no token is let in (401)
 *   the address a signed address on the store's own disk that works for 5 minutes, never the stored public address, never kept by a cache (`Cache-Control: no-store, private`)
 *   the key     made from the application row on the server: nothing in the request (a query, a body) chooses it, and the organisation is the token's
 *   404         another organisation's application, a deleted one and a number that is nothing answer ONE 404 with one sentence; an application with no file, an address that is not one of ours,
 *               a file that is not in the store and a store that cannot sign answer a 404 with another plain sentence; never a 500
 *   audit       one typed line `recruitment.candidate_resume_opened` for every address handed out (who, the application's number), none for a refusal, none that holds a name, a file name or an
 *               address; the route is declared and the catalogue knows the type
 */
class ApplicationResumeLinkTest extends TestCase
{
    use BuildsResumeWorld;
    use CreatesEventStore;

    private const OBJECT = 'resume_6_Meera__Shah_a1b2c3d4.pdf';

    private int $admin;

    private int $hr;

    private int $recruiter;

    private int $employee;

    private int $otherOrgHr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();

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
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->admin = $this->hsPerson('Ada', 20);
        $this->hr = $this->hsPerson('Hari', 19);
        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Emma', 17);
        $this->otherOrgHr = $this->hsPerson('Olga', 19, self::HS_T2);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: \Illuminate\Testing\TestResponse} */
    private function open(int $application, ?int $as, string $query = ''): array
    {
        // headers set with withHeaders() stay on the test client: each request starts from none, so "no token" is really none
        $this->flushHeaders();
        $headers = $as === null ? [] : ['Authorization' => 'Bearer ' . $this->hsToken($as)];
        $response = $this->withHeaders($headers)->getJson('/api/talent/applications/' . $application . '/resume-link' . $query);

        return [$response->getStatusCode(), (array) $response->json(), $response];
    }

    /** @return list<object> */
    private function lines(): array
    {
        return DB::table('g2g_event')->where('type', 'recruitment.candidate_resume_opened')->orderBy('id')->get()->all();
    }

    // ---- the route and its gate -------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_route_is_in_the_talent_route_file_behind_the_recruiter_gate_and_not_in_the_shared_one(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/talent/applications/5/resume-link', 'GET'));

        $this->assertSame(ApplicationResumeLinkController::class . '@show', $route->getActionName());
        $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware());
        $this->assertSame(['GET', 'HEAD'], $route->methods(), 'it only reads');

        $this->assertStringNotContainsString('resume-link', (string) file_get_contents(base_path('routes/api.php')), 'nothing was added to routes/api.php');
        $this->assertStringContainsString('slice S8B', (string) file_get_contents(base_path('routes/talent_assessment.php')));

        // a number that is not a number is no route at all
        $this->assertSame(404, $this->getJson('/api/talent/applications/abc/resume-link')->getStatusCode());
    }

    public function test_no_token_and_an_employee_are_refused_and_an_administrator_hr_and_a_recruiter_get_the_link(): void
    {
        $application = $this->rwApplication([], 'Assessment', self::OBJECT);

        [$status] = $this->open($application, null);
        $this->assertSame(401, $status);

        [$status, $answer] = $this->open($application, $this->employee);
        $this->assertSame(403, $status);
        $this->assertSame(0, $answer['status']);
        $this->assertSame(0, count($this->lines()), 'a refused person leaves no line and gets no address');

        foreach (['administrator' => $this->admin, 'HR' => $this->hr, 'recruiter' => $this->recruiter] as $who => $person) {
            [$status, $answer] = $this->open($application, $person);
            $this->assertSame(200, $status, $who);
            $this->assertSame(1, $answer['status'], $who);
            $this->assertSame(['url', 'expires_at', 'file_name'], array_keys($answer['data']), $who);
        }
    }

    // ---- the address ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_address_is_signed_works_for_five_minutes_and_is_never_the_stored_public_one_or_cached(): void
    {
        $application = $this->rwApplication([], 'Assessment', self::OBJECT);

        [$status, $answer, $response] = $this->open($application, $this->hr);
        $data = $answer['data'];

        $this->assertSame(200, $status);
        $this->assertStringContainsString('public/hp_resume/' . self::OBJECT, $data['url']);
        $this->assertStringContainsString('expiration=', $data['url'], 'it is the store\'s signed address');
        $this->assertNotSame(DB::table('talent_job_applications')->where('id', $application)->value('resume_path'), $data['url']);
        $this->assertSame(self::OBJECT, $data['file_name']);

        $expires = \Carbon\Carbon::parse($data['expires_at']);
        $this->assertEqualsWithDelta(5 * 60, now()->diffInSeconds($expires, false), 5);
        preg_match('/expiration=(\d+)/', $data['url'], $stamp);
        $this->assertEqualsWithDelta($expires->getTimestamp(), (int) $stamp[1], 1);

        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);

        // the answer holds nothing the report does not already give HR, and never the stored address
        $this->assertStringNotContainsString('"resume_path"', $response->getContent());
    }

    public function test_it_works_on_a_private_object_which_is_the_point(): void
    {
        $application = $this->rwApplication([], 'Assessment', self::OBJECT);
        $this->store->setVisibility('public/hp_resume/' . self::OBJECT, 'private');

        [$status, $answer] = $this->open($application, $this->hr);

        $this->assertSame(200, $status);
        $this->assertStringContainsString(self::OBJECT, $answer['data']['url']);
    }

    public function test_nothing_in_the_request_chooses_which_file_is_signed_or_whose_it_is(): void
    {
        $mine = $this->rwApplication([], 'Assessment', self::OBJECT);
        $this->rwObject('resume_6_Someone__Else_ffffffff.pdf');
        $this->store->put('private/secret.pdf', 'secret');
        $foreign = $this->rwApplication([], 'Assessment', 'resume_7_Other__Org_eeeeeeee.pdf', self::HS_T2);

        $query = '?' . http_build_query(['key' => 'public/hp_resume/resume_6_Someone__Else_ffffffff.pdf', 'path' => '../private/secret.pdf', 'file' => 'x', 'resume_path' => 'https://evil.example.test/x.pdf',
            'url' => 'https://evil.example.test/x.pdf', 'id' => $foreign, 'application_id' => $foreign, 'sub_institute_id' => self::HS_T2, 'organisation' => self::HS_T2, 'token' => 'x']);

        [$status, $answer] = $this->open($mine, $this->hr, $query);

        $this->assertSame(200, $status);
        $this->assertStringContainsString(self::OBJECT, $answer['data']['url']);
        foreach (['Someone', 'secret', 'evil', 'Other__Org'] as $leak) {
            $this->assertStringNotContainsString($leak, json_encode($answer));
        }

        // the organisation is the token's: HR of organisation 6 asking for organisation 7's application, with organisation 7 named in the request, is a 404
        [$status] = $this->open($foreign, $this->hr, $query);
        $this->assertSame(404, $status);
    }

    // ---- the 404s ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_another_organisations_application_a_deleted_one_and_a_number_that_is_nothing_are_one_404_with_one_body(): void
    {
        $foreign = $this->rwApplication([], 'Assessment', 'resume_7_Other__Org_eeeeeeee.pdf', self::HS_T2);
        $deleted = $this->rwApplication(['deleted_at' => self::HS_NOW], 'Assessment', 'resume_6_Gone__Away_dddddddd.pdf');

        $bodies = [];
        foreach ([$foreign, $deleted, 987654] as $id) {
            [$status, $answer, $response] = $this->open($id, $this->hr);

            $this->assertSame(404, $status, (string) $id);
            $this->assertSame(['status' => 0, 'message' => 'Application not found.', 'data' => null], $answer);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $bodies[] = $response->getContent();
        }

        $this->assertCount(1, array_unique($bodies), 'a 403 would say the row exists: all three say the same');
        $this->assertSame([], $this->lines(), 'a refusal is no line');
    }

    public function test_an_application_with_no_file_an_address_that_is_not_ours_a_missing_file_and_a_store_that_cannot_sign_are_a_404_with_a_plain_sentence(): void
    {
        $sentence = 'The resume could not be opened. It may not be on file.';
        $cases = [
            'no resume on file' => $this->rwApplication(['resume_path' => null], 'Assessment', null),
            'blank' => $this->rwApplication(['resume_path' => '   '], 'Assessment', null),
            'not one of ours' => $this->rwApplication(['resume_path' => 'https://elsewhere.example.test/files/cv.pdf'], 'Assessment', null),
            'a traversal' => $this->rwApplication(['resume_path' => 'https://store.example.test/public/hp_resume/../secret.pdf'], 'Assessment', null),
            'plain text' => $this->rwApplication(['resume_path' => 'see attachment'], 'Assessment', null),
            'not in the store' => $this->rwApplication(['resume_path' => RecordingResumeDisk::addressOf('public/hp_resume/resume_6_Missing__File_00000000.pdf')], 'Assessment', null),
        ];

        foreach ($cases as $name => $id) {
            [$status, $answer] = $this->open($id, $this->hr);

            $this->assertSame(404, $status, $name);
            $this->assertSame(['status' => 0, 'message' => $sentence, 'data' => null], $answer, $name);
        }

        $good = $this->rwApplication([], 'Assessment', self::OBJECT);
        $this->store->buildTemporaryUrlsUsing(fn () => throw new \RuntimeException('This driver does not support creating temporary URLs.'));
        [$status, $answer, $response] = $this->open($good, $this->hr);

        $this->assertSame(404, $status);
        $this->assertSame($sentence, $answer['message']);
        $this->assertStringNotContainsString('driver', $response->getContent(), 'the store\'s own words are not shown');
        $this->assertSame([], $this->lines(), 'no address was handed out, so no line');
    }

    // ---- the audit --------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_every_address_handed_out_is_one_typed_line_with_who_and_the_application_and_no_name_file_or_address(): void
    {
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on']);
        $application = $this->rwApplication(['first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'meera.shah@candidates.invalid'], 'Assessment', self::OBJECT);

        [, $first] = $this->open($application, $this->hr);
        [, $second] = $this->open($application, $this->recruiter);
        $this->open(987654, $this->hr);   // a refusal

        $lines = $this->lines();
        $this->assertCount(2, $lines, 'one line for every address handed out, none for the refusal');
        $this->assertSame([$this->hr, $this->recruiter], array_map(fn (object $line): int => (int) $line->actor_id, $lines));

        foreach ($lines as $line) {
            $this->assertSame(self::HS_T, (int) $line->sub_institute_id);
            $this->assertSame('job_application', $line->entity_type);
            $this->assertSame($application, (int) $line->entity_id);
        }

        $everything = json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        foreach (['Meera', 'Shah', 'meera.shah', self::OBJECT, 'store.example.test', 'expiration', $first['data']['url'], $second['data']['url']] as $secret) {
            $this->assertStringNotContainsString((string) $secret, (string) $everything, 'the line holds no name, file name or address: ' . $secret);
        }

        // the coverage floor stays silent for a GET: this is the only line (no `http.change`, no second line)
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count());
        $this->assertSame(2, DB::table('g2g_event')->count());
    }

    public function test_the_route_is_declared_and_the_catalogue_knows_the_type_and_the_sentence_says_that_it_was_opened_and_by_whom_not_whose(): void
    {
        $declared = RouteDeclarations::find('GET', 'api/talent/applications/{id}/resume-link', ApplicationResumeLinkController::class . '@show');

        $this->assertNotNull($declared, 'GET api/talent/applications/{id}/resume-link is declared');
        $this->assertSame('recruitment.candidate_resume_opened', $declared['type']);
        $this->assertSame([], RouteDeclarations::problems('GET api/talent/applications/{id}/resume-link', $declared));

        $definition = AuditCatalogue::definition('recruitment.candidate_resume_opened');
        $this->assertNotNull($definition);
        $this->assertSame('recruitment', $definition['module']);
        $this->assertFalse($definition['changes']);
        $this->assertStringContainsString('{actor}', $definition['summary']);
        $this->assertStringNotContainsString('{subject', $definition['summary'], 'the sentence never names the candidate');
        $this->assertFalse(AuditCatalogue::failsClosed('recruitment.candidate_resume_opened'), 'fails open, like every Talent type: a logging hiccup never takes a resume away');

        $source = (string) file_get_contents(base_path('app/Http/Controllers/Api/Talent/ApplicationResumeLinkController.php'));
        $this->assertStringContainsString('ResumeStore', $source);
        $this->assertStringNotContainsString('Storage::', $source, 'the controller signs nothing itself');
    }

    public function test_the_key_is_the_one_the_stores_rule_makes_so_the_interviewers_and_hrs_links_open_the_same_file(): void
    {
        $address = $this->rwObject(self::OBJECT);
        $application = $this->rwApplication(['resume_path' => $address], 'Assessment', null);

        [, $answer] = $this->open($application, $this->hr);

        $this->assertStringContainsString((string) ResumeStore::keyOf($address), $answer['data']['url']);
    }
}
