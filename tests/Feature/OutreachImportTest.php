<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\TestCase;

/**
 * Import a customer list into the Outreach tab: a file's rows become companies and the people at them, by the same rules as adding them by hand. A preview stores nothing and
 * sees duplicates inside the file; the real import stores; nothing is sent. In-memory sqlite.
 */
class OutreachImportTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;

    private const URL = '/api/signals/outreach/import';

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Mail::fake();
        $this->admin = $this->signalsAdmin();
    }

    /** @return list<array<string, string>> */
    private function rows(): array
    {
        return [
            ['company' => 'Riverdale School', 'website' => 'https://riverdale.example.org', 'city' => 'Surat', 'name' => 'Meera Patel', 'designation' => 'Principal', 'email' => 'meera@riverdale.example.org', 'phone' => '9876543210'],
            ['company' => 'Riverdale School', 'name' => 'Arjun Shah', 'email' => 'arjun@riverdale.example.org'],
            ['company' => 'Lakeside Academy'],
            ['company' => 'Hilltop College', 'name' => 'Nina Rao', 'email' => 'not-an-email'],
            ['company' => '', 'name' => 'No Company'],
            [],
        ];
    }

    public function test_a_preview_reports_what_would_happen_and_stores_nothing(): void
    {
        $res = $this->postJson(self::URL, ['rows' => $this->rows()], $this->admin['h'])->assertOk();

        $this->assertTrue($res->json('dry_run'));
        $s = $res->json('data.summary');
        $this->assertSame(6, $s['rows']);
        $this->assertSame(3, $s['companies_created']);   // Riverdale, Lakeside, Hilltop (its person fails, the company went through)
        $this->assertSame(1, $s['companies_existing']);  // row 2 re-uses Riverdale, which row 1 made inside the same preview
        $this->assertSame(2, $s['people_created']);      // Meera, Arjun
        $this->assertSame(2, $s['failed']);              // bad email, missing company
        $this->assertSame(1, $s['skipped']);             // the empty row
        $this->assertSame(0, DB::table('g2g_companies')->where('sub_institute_id', self::T)->count());
        $this->assertSame(0, DB::table('g2g_signal_contacts')->where('sub_institute_id', self::T)->count());
    }

    public function test_the_real_import_stores_companies_and_people_as_unverified_manual_rows(): void
    {
        $res = $this->postJson(self::URL, ['rows' => $this->rows(), 'dry_run' => false], $this->admin['h'])->assertOk();

        $this->assertFalse($res->json('dry_run'));
        $this->assertSame(['Hilltop College', 'Lakeside Academy', 'Riverdale School'], DB::table('g2g_companies')->where('sub_institute_id', self::T)->orderBy('name')->pluck('name')->all());
        $people = DB::table('g2g_signal_contacts')->where('sub_institute_id', self::T)->orderBy('full_name')->get();
        $this->assertSame(['Arjun Shah', 'Meera Patel'], $people->pluck('full_name')->all());
        foreach ($people as $p) {
            $this->assertSame('unverified', $p->verification_status);
            $this->assertSame('manual', $p->source);
            $this->assertSame('unknown', $p->consent_status);
        }
        Mail::assertNothingSent();
    }

    public function test_uploading_the_same_file_again_adds_nothing_twice(): void
    {
        $this->postJson(self::URL, ['rows' => $this->rows(), 'dry_run' => false], $this->admin['h'])->assertOk();
        $again = $this->postJson(self::URL, ['rows' => $this->rows(), 'dry_run' => false], $this->admin['h'])->assertOk();

        $s = $again->json('data.summary');
        $this->assertSame(0, $s['companies_created']);
        $this->assertSame(0, $s['people_created']);
        $this->assertSame(2, $s['people_duplicate']);
        $this->assertSame(3, DB::table('g2g_companies')->where('sub_institute_id', self::T)->count());
        $this->assertSame(2, DB::table('g2g_signal_contacts')->where('sub_institute_id', self::T)->count());
    }

    public function test_schools_sharing_a_name_in_different_places_are_each_added_once(): void
    {
        $rows = [
            ['company' => 'Kendriya Vidyalaya', 'state' => 'GUJARAT', 'city' => 'ANAND', 'website' => 'https://vvnagar.kvs.example.org'],
            ['company' => 'Kendriya Vidyalaya', 'state' => 'GUJARAT', 'city' => 'VADODARA', 'website' => 'https://no4.kvs.example.org'],
            ['company' => 'Kendriya Vidyalaya', 'state' => 'GUJARAT', 'city' => 'VADODARA', 'website' => 'https://afs.kvs.example.org'],
            ['company' => 'Kendriya Vidyalaya', 'state' => 'MAHARASHTRA', 'city' => 'PUNE'],
            ['company' => 'kendriya vidyalaya', 'state' => 'Gujarat', 'city' => 'Anand', 'website' => 'www.vvnagar.kvs.example.org/home'],
        ];
        $first = $this->postJson(self::URL, ['rows' => $rows, 'dry_run' => false], $this->admin['h'])->assertOk();
        $this->assertSame(4, $first->json('data.summary.companies_created'));
        $this->assertSame(1, $first->json('data.summary.companies_existing'));

        $again = $this->postJson(self::URL, ['rows' => $rows, 'dry_run' => false], $this->admin['h'])->assertOk();
        $this->assertSame(0, $again->json('data.summary.companies_created'));
        $this->assertSame(4, DB::table('g2g_companies')->where('sub_institute_id', self::T)->count());
    }

    public function test_branches_that_differ_only_by_address_are_each_added_once(): void
    {
        $branch = ['company' => 'Apollo School', 'state' => 'Gujarat', 'city' => 'Ahmedabad', 'website' => 'apollo.example.org'];
        $rows = [$branch + ['address' => 'Tragad Road'], $branch + ['address' => 'Vasna, Ahmedabad'], $branch + ['address' => 'vasna  ahmedabad']];
        foreach ([2, 0] as $new) {
            $res = $this->postJson(self::URL, ['rows' => $rows, 'dry_run' => false], $this->admin['h'])->assertOk();
            $this->assertSame($new, $res->json('data.summary.companies_created'));
        }
    }

    public function test_a_company_of_another_organisation_is_never_reused_or_touched(): void
    {
        DB::table('g2g_companies')->insert(['sub_institute_id' => 2, 'name' => 'Riverdale School', 'normalized_name' => 'riverdale school', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson(self::URL, ['rows' => [['company' => 'Riverdale School', 'name' => 'Meera Patel', 'email' => 'meera@riverdale.example.org']], 'dry_run' => false], $this->admin['h'])->assertOk();

        $mine = DB::table('g2g_companies')->where('sub_institute_id', self::T)->where('name', 'Riverdale School')->first();
        $this->assertNotNull($mine);
        $this->assertSame(0, DB::table('g2g_signal_contacts')->where('sub_institute_id', 2)->count());
        $this->assertSame(1, DB::table('g2g_signal_contacts')->where('sub_institute_id', self::T)->where('company_id', $mine->id)->count());
    }

    public function test_a_failed_row_says_why_and_the_good_rows_still_go_through(): void
    {
        $res = $this->postJson(self::URL, ['rows' => $this->rows()], $this->admin['h'])->assertOk();
        $rows = collect($res->json('data.rows'))->keyBy('row');

        $this->assertSame('failed', $rows[4]['status']);
        $this->assertSame('email', $rows[4]['field']);
        $this->assertSame('failed', $rows[5]['status']);
        $this->assertSame('skipped', $rows[6]['status']);
        $this->assertSame('added', $rows[1]['status']);
    }

    public function test_the_file_is_checked_and_capped_and_only_the_signals_tier_may_import(): void
    {
        $this->postJson(self::URL, ['rows' => []], $this->admin['h'])->assertStatus(422);
        $this->postJson(self::URL, [], $this->admin['h'])->assertStatus(422);
        $this->postJson(self::URL, ['rows' => array_fill(0, 1001, ['company' => 'X'])], $this->admin['h'])->assertStatus(422);
        $this->postJson(self::URL, ['rows' => [['company' => 'X']]])->assertStatus(401);

        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => self::T]);
        RoleKey::flushCache();
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'e' . uniqid(), 'first_name' => 'Ravi', 'last_name' => 'Shah', 'sub_institute_id' => self::T, 'user_profile_id' => $profile, 'status' => 1]);
        $employee = ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
        $this->postJson(self::URL, ['rows' => [['company' => 'X']]], $employee)->assertStatus(403);
    }
}
