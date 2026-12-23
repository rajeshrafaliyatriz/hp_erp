<?php

namespace Tests\Feature\Help;

use App\Models\Help\HelpGuideEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * WHO MAY READ WHICH GUIDE (Docs/platform-services/help-guide/02-CONTRACT.md 4.3). The expected allow / deny table, written BEFORE the assertions below and the only thing they check.
 * Every cell holds for the LIST, for ONE guide (`GET /{entry}`) and for the PDF (`GET /{entry}/file`): the three answer through one rule (HelpGuideAccess::permits).
 *
 * THE FIXTURE (title => what it is; the organisation is that of the DOCUMENT)
 *   P1  platform guide, published, whole module Task Management                                    master document, scope platform
 *   P2  platform guide that REQUIRES the right to open Monthly Payroll Report                       master document, scope platform, required_link set
 *   P3  platform guide, DRAFT                                                                       master document
 *   P4  platform guide of Support (a module that only organisation 6 has)                           master document, module row visible to 6 only
 *   T1  tenant guide of ORG A, published, organisation-visible document                             org A document, scope tenant
 *   T2  tenant guide of ORG A whose document is PRIVATE to its owner (the author, not an HR role)   org A document, visibility private
 *   T3  tenant guide of ORG A, DRAFT                                                                org A document
 *   T4  tenant guide of ORG B, published                                                            org B document
 *   M1  entry says platform, but its document is ORG A's (a crafted or corrupted row)               org A document, scope platform
 *   M2  entry says tenant, but its document is the MASTER's                                         master document, scope tenant
 *   X1..X7 never shown to anybody: X1 document deleted, X2 document still processing, X3 document is not a PDF, X4 placement taken off, X5 module not in the menu,
 *          X6 module row hidden (status 0), X7 required screen that no menu row has
 *
 * THE PEOPLE: employeeA (Help view), managerA (reporting manager, Help view), payrollA (Help view + Monthly Payroll Report), authorA (employee role, Help view/add/edit, owns T2),
 * adminA (administrator, all four Help rights, NO payroll right), employeeB, adminB (org B), employeeM (org 6, Help view), adminM (org 6 administrator, all four Help rights),
 * noRowA (org A, no row on Help at all).
 *
 *   person      P1  P2  P3  P4  T1  T2  T3  T4  M1  M2  X1-X7   why
 *   employeeA   yes no  no  no  yes no  no  no  no  no  no      rule 5 hides P2, 6 hides P4, 4 hides T2 (private), 1 hides drafts, 2 hides T4 M1 M2
 *   managerA    yes no  no  no  yes no  no  no  no  no  no      a reporting manager is not an HR role: same as an employee
 *   payrollA    yes YES no  no  yes no  no  no  no  no  no      holding the payroll screen opens P2
 *   authorA     yes no  no  no  yes YES YES no  no  no  no      owns T2 (rule 4: the owner); edits, so sees their organisation's draft T3 (rule 1)
 *   adminA      yes no  no  no  yes YES YES no  no  no  no      HR roles read private documents (rule 4); NO administrator bypass on the required screen (rule 5): P2 stays hidden
 *   employeeB   yes no  no  no  no  no  no  yes no  no  no      org B reads the platform guides and its own, never org A's
 *   adminB      yes no  no  no  no  no  no  yes no  no  no
 *   employeeM   yes no  no  YES no  no  no  no  no  YES no      organisation 6 has Support (rule 6); M2 is a tenant entry on a document of the reader's own organisation
 *   adminM      yes no  YES YES no  no  no  no  no  YES no      edit: sees the master's own draft P3 (rule 1); P2 still needs the payroll screen
 *   noRowA      403 on every endpoint: the route gate (no right on the Help row), before any rule
 *   nobody      401 on every endpoint
 *
 * A guide that may not be read is 404 on its own address and on its file, never 403 (the existence of another organisation's guide is not confirmed).
 */
class HelpGuideAccessMatrixTest extends TestCase
{
    use BuildsHelpGuideWorld;

    /** @var array<string, int> title prefix => entry id */
    private array $entries = [];

    /** @var array<string, array{id: int, profile: int, org: int, h: array<string, string>}> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
        $this->people();
        $this->fixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    private function people(): void
    {
        $this->people = [
            'employeeA' => $this->person(self::ORG_A, 'employee', ['view']),
            'managerA' => $this->person(self::ORG_A, 'reporting_manager', ['view']),
            'payrollA' => $this->person(self::ORG_A, 'employee', ['view'], [self::PAYROLL]),
            'authorA' => $this->person(self::ORG_A, 'employee', ['view', 'add', 'edit'], [], null, 'Anil Author'),
            'adminA' => $this->person(self::ORG_A, 'administrator', ['view', 'add', 'edit', 'delete']),
            'employeeB' => $this->person(self::ORG_B, 'employee', ['view']),
            'adminB' => $this->person(self::ORG_B, 'administrator', ['view', 'add', 'edit', 'delete']),
            'employeeM' => $this->person(self::MASTER, 'employee', ['view']),
            'adminM' => $this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete']),
            'noRowA' => $this->person(self::ORG_A, 'employee', []),
        ];
    }

    private function fixture(): void
    {
        $e = fn (string $key, int $doc, array $over = []) => $this->entries[$key] = (int) $this->entry($doc, $over)->id;

        $e('P1', $this->guideDocument(self::MASTER, 'P1 platform start here'), ['content_type' => 'start_here']);
        $e('P2', $this->guideDocument(self::MASTER, 'P2 platform needs payroll'), ['module_link' => '/module/hrit-solutions', 'required_link' => self::PAYROLL]);
        $e('P3', $this->guideDocument(self::MASTER, 'P3 platform draft'), ['status' => 'draft']);
        $e('P4', $this->guideDocument(self::MASTER, 'P4 platform support'), ['module_link' => self::SUPPORT]);
        $e('T1', $this->guideDocument(self::ORG_A, 'T1 org A guide'));
        $e('T2', $this->guideDocument(self::ORG_A, 'T2 org A private', ['visibility' => 'private', 'owner_id' => $this->people['authorA']['id']]));
        $e('T3', $this->guideDocument(self::ORG_A, 'T3 org A draft'), ['status' => 'draft']);
        $e('T4', $this->guideDocument(self::ORG_B, 'T4 org B guide'));
        $e('M1', $this->guideDocument(self::ORG_A, 'M1 platform entry on an org A document'), ['scope' => 'platform']);
        $e('M2', $this->guideDocument(self::MASTER, 'M2 tenant entry on a master document'), ['scope' => 'tenant']);

        $e('X1', $this->guideDocument(self::MASTER, 'X1 deleted document', ['deleted_at' => now()]));
        $e('X2', $this->guideDocument(self::MASTER, 'X2 still processing', ['processing_status' => 'processing']));
        $e('X3', $this->guideDocument(self::MASTER, 'X3 not a pdf', ['mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']));
        $e('X4', $this->guideDocument(self::MASTER, 'X4 placement taken off'));
        HelpGuideEntry::find($this->entries['X4'])->delete();
        $e('X5', $this->guideDocument(self::MASTER, 'X5 module not in the menu'), ['module_link' => '/module/nope']);
        $e('X6', $this->guideDocument(self::MASTER, 'X6 hidden module'), ['module_link' => '/module/old']);
        $e('X7', $this->guideDocument(self::MASTER, 'X7 required screen with no row'), ['required_link' => '/module/a-screen-nobody-made']);
    }

    /** @return array<string, array{string, list<string>}> person => the prefixes of the guides they may read, from the table at the top */
    public static function expected(): array
    {
        return [
            'employeeA' => ['employeeA', ['P1', 'T1']],
            'managerA' => ['managerA', ['P1', 'T1']],
            'payrollA' => ['payrollA', ['P1', 'P2', 'T1']],
            'authorA' => ['authorA', ['P1', 'T1', 'T2', 'T3']],
            'adminA' => ['adminA', ['P1', 'T1', 'T2', 'T3']],
            'employeeB' => ['employeeB', ['P1', 'T4']],
            'adminB' => ['adminB', ['P1', 'T4']],
            'employeeM' => ['employeeM', ['P1', 'P4', 'M2']],
            'adminM' => ['adminM', ['P1', 'P3', 'P4', 'M2']],
        ];
    }

    /** @param  list<string>  $allowed */
    #[DataProvider('expected')]
    public function test_the_list_the_guide_and_its_file_follow_the_table(string $who, array $allowed): void
    {
        $as = $this->people[$who];

        $list = $this->help('GET', '', $as)->assertOk()->json('data.entries');
        $seen = array_map(fn (string $title) => strtok($title, ' '), $this->titles($list));
        sort($seen);
        sort($allowed);
        $this->assertSame($allowed, $seen, "{$who}: the list");

        foreach ($this->entries as $prefix => $entryId) {
            $may = in_array($prefix, $allowed, true);

            $show = $this->help('GET', "/{$entryId}", $as);
            $file = $this->help('GET', "/{$entryId}/file", $as);

            if ($may) {
                $show->assertOk()->assertJsonPath('data.id', $entryId);
                $file->assertOk();
                $this->assertSame(self::PDF_BYTES, $file->streamedContent(), "{$who}/{$prefix}: the bytes of the PDF");
            } else {
                $show->assertNotFound();
                $file->assertNotFound();
                $this->assertStringNotContainsString('%PDF', (string) $file->getContent(), "{$who}/{$prefix}: no bytes in a refusal");
            }
        }
    }

    public function test_a_person_with_no_right_on_the_help_row_is_refused_by_the_route_and_a_signed_out_caller_is_not_let_in(): void
    {
        $someone = $this->entries['P1'];
        $noRow = $this->people['noRowA'];

        foreach ([['GET', ''], ['GET', "/{$someone}"], ['GET', "/{$someone}/file"], ['POST', '/events'], ['GET', '/insights'], ['POST', '/entries'], ['PUT', "/entries/{$someone}"], ['DELETE', "/entries/{$someone}"]] as [$method, $path]) {
            $this->help($method, $path, $noRow)->assertStatus(403);
            $this->flushHeaders();   // the test client keeps the last person's token until told to forget it
            $this->json($method, '/api/platform/help-guides' . $path)->assertStatus(401);
        }
    }

    public function test_the_organisation_is_the_tokens_never_the_requests(): void
    {
        $employeeA = $this->people['employeeA'];

        $named = $this->withHeaders($employeeA['h'] + ['X-AI-Institute-Id' => (string) self::ORG_B])->json('GET', '/api/platform/help-guides', ['sub_institute_id' => self::ORG_B, 'module_link' => self::TASKS])->assertOk();

        $this->assertSame(['P1 platform start here', 'T1 org A guide'], collect($this->titles($named->json('data.entries')))->sort()->values()->all(), 'naming organisation B changes nothing');
    }

    public function test_deleting_the_document_in_the_library_makes_the_guide_stop_resolving_everywhere(): void
    {
        $as = $this->people['employeeA'];
        $entry = $this->entries['T1'];
        $document = (int) DB::table('help_guide_entries')->where('id', $entry)->value('document_id');

        $this->help('GET', "/{$entry}", $as)->assertOk();

        DB::table('document_library')->where('id', $document)->update(['deleted_at' => now()]);

        $this->help('GET', "/{$entry}", $as)->assertNotFound();
        $this->help('GET', "/{$entry}/file", $as)->assertNotFound();
        $this->assertNotContains('T1 org A guide', $this->titles($this->help('GET', '', $as)->json('data.entries')));
    }

    public function test_an_update_of_the_document_shows_in_the_guide(): void
    {
        $as = $this->people['employeeA'];
        $entry = $this->entries['T1'];
        $document = (int) DB::table('help_guide_entries')->where('id', $entry)->value('document_id');

        $before = $this->help('GET', "/{$entry}", $as)->json('data');
        $this->assertSame(1, $before['version']);

        $bytes = self::PDF_BYTES . 'the second version';
        $path = 'private/document_library/new_' . uniqid() . '.pdf';
        Storage::disk((string) config('documents.disk'))->put($path, $bytes);
        DB::table('document_library')->where('id', $document)->update(['current_version' => 2, 'size' => strlen($bytes), 'storage_path' => $path, 'title' => 'T1 org A guide, renamed', 'updated_at' => now()->addMinute()]);

        $after = $this->help('GET', "/{$entry}", $as)->json('data');
        $this->assertSame([2, strlen($bytes), 'T1 org A guide, renamed'], [$after['version'], $after['size'], $after['title']]);
        $this->assertSame($bytes, $this->help('GET', "/{$entry}/file", $as)->streamedContent(), 'the file is the new one');
        $this->assertNotSame($before['updated_at'], $after['updated_at']);
    }

    public function test_the_file_is_a_pdf_shown_inline_and_a_missing_file_is_not_found(): void
    {
        $as = $this->people['employeeA'];
        $entry = $this->entries['T1'];

        $file = $this->help('GET', "/{$entry}/file", $as)->assertOk();
        $this->assertSame('application/pdf', $file->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', (string) $file->headers->get('Content-Disposition'));
        $this->assertStringContainsString('T1 org A guide.pdf', (string) $file->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));

        $path = (string) DB::table('document_library')->where('id', DB::table('help_guide_entries')->where('id', $entry)->value('document_id'))->value('storage_path');
        Storage::disk((string) config('documents.disk'))->delete($path);

        $this->help('GET', "/{$entry}/file", $as)->assertNotFound();
        $this->help('GET', "/{$entry}", $as)->assertOk();   // the guide is still listed; only its bytes are gone
    }

    public function test_the_list_says_what_the_person_may_do_and_each_guide_whether_they_may_edit_it(): void
    {
        $list = $this->help('GET', '', $this->people['adminA'])->assertOk()->json('data');
        $this->assertSame(['view' => true, 'add' => true, 'edit' => true, 'delete' => true], $list['can']);
        $this->assertSame([true, true, false], [$list['can_add'], $list['can_edit'], $list['is_master']]);
        $byTitle = collect($list['entries'])->keyBy('title');
        $this->assertTrue($byTitle['T1 org A guide']['can_edit'], 'a guide of the person\'s own organisation');
        $this->assertFalse($byTitle['P1 platform start here']['can_edit'], 'a platform guide is edited in the master organisation, not here');

        $reader = $this->help('GET', '', $this->people['employeeA'])->assertOk()->json('data');
        $this->assertSame(['view' => true, 'add' => false, 'edit' => false, 'delete' => false], $reader['can']);
        $this->assertSame([false, false, false], [$reader['can_add'], $reader['can_edit'], $reader['is_master']]);
        $this->assertSame([false], array_values(array_unique(array_column($reader['entries'], 'can_edit'))));
    }
}
