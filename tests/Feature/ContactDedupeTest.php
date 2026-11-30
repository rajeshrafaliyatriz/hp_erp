<?php

namespace Tests\Feature;

use App\Domain\Signals\Opportunities\SignalContact;
use App\Domain\Signals\Opportunities\SignalContactStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Contact de-duplication: strong identity only (email, phone, LinkedIn profile); never a name alone. */
class ContactDedupeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_28_100000_create_g2g_signal_contacts_table.php'))->up();
    }

    private function save(array $c, int $tenant = 1, int $company = 10): int
    {
        return SignalContactStore::save($tenant, $company, null, [$c]);
    }

    private function rows(): int
    {
        return DB::table('g2g_signal_contacts')->count();
    }

    public function test_two_people_with_the_same_name_stay_separate(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'designation' => 'Principal', 'source_url' => 'https://a.test/1']);
        $this->save(['full_name' => 'Asha Rao', 'designation' => 'Accounts Head', 'source_url' => 'https://a.test/2']);
        $this->save(['full_name' => 'asha rao', 'designation' => 'Principal', 'source_url' => 'https://a.test/3']);   // same name+designation, other page: uncertain
        $this->assertSame(3, $this->rows());
    }

    public function test_same_name_with_different_emails_stay_separate(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha1@x.example']);
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha2@x.example']);
        $this->assertSame(2, $this->rows());
    }

    public function test_the_same_finding_seen_again_is_not_duplicated(): void
    {
        $c = ['full_name' => 'Asha Rao', 'designation' => 'Principal', 'source_url' => 'https://a.test/1'];
        $this->assertSame(1, $this->save($c));
        $this->assertSame(0, $this->save($c));
        $this->assertSame(1, $this->rows());
    }

    public function test_same_email_merges_and_fills_only_empty_fields(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha@x.example']);
        $this->assertSame(1, $this->save(['full_name' => 'A. Rao', 'email' => 'ASHA@x.example', 'designation' => 'Principal']));
        $this->assertSame(1, $this->rows());
        $r = DB::table('g2g_signal_contacts')->first();
        $this->assertSame('Asha Rao', $r->full_name, 'an existing value is never overwritten');
        $this->assertSame('Principal', $r->designation);
    }

    public function test_same_phone_merges(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'phone' => '+91 98220 11223']);
        $this->save(['full_name' => 'Someone Else', 'phone' => '9822011223', 'designation' => 'Director']);
        $this->save(['full_name' => 'Someone Else', 'phone' => '+919822011223', 'designation' => 'Director']);
        $this->assertSame(1, $this->rows());
    }

    public function test_same_linkedin_profile_merges_however_the_url_is_written(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'linkedin_url' => 'https://in.linkedin.com/in/asha-rao/']);
        $this->save(['full_name' => 'Asha R', 'linkedin_url' => 'https://www.linkedin.com/in/Asha-Rao?trk=x', 'designation' => 'Principal']);
        $this->assertSame(1, $this->rows());
        $this->save(['full_name' => 'Asha Rao', 'linkedin_url' => 'https://www.linkedin.com/in/asha-rao-2']);
        $this->assertSame(2, $this->rows(), 'a different profile is a different person even with the same name');
    }

    public function test_existing_rows_are_untouched_when_a_non_matching_contact_arrives_and_scope_is_kept(): void
    {
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha@x.example', 'designation' => 'Principal']);
        $before = (array) DB::table('g2g_signal_contacts')->first();
        $this->save(['full_name' => 'Asha Rao', 'designation' => 'Principal'], 1, 10);        // name + designation but no source: uncertain, separate
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha@x.example'], 2, 10);          // other tenant: never merged
        $this->save(['full_name' => 'Asha Rao', 'email' => 'asha@x.example'], 1, 11);          // other company: never merged
        $this->assertSame(4, $this->rows());
        $this->assertSame($before, (array) DB::table('g2g_signal_contacts')->orderBy('id')->first());
    }

    public function test_the_contact_block_returns_department_source_and_stored_verification(): void
    {
        $row = (object) ['company_name' => 'QBIZ HR', 'company_website' => null, 'company_location' => null, 'observed_event' => '', 'source_url' => 'https://news.test/a'];
        $stored = [
            ['full_name' => 'Asha Rao', 'designation' => 'Principal', 'department' => 'Administration', 'source' => 'manual', 'verification_status' => 'verified', 'email' => 'asha@x.example'],
            ['full_name' => 'Vikram Shah', 'designation' => 'Director'],
        ];
        $c = SignalContact::build($row, null, null, [], [], $stored)['contacts'];
        $this->assertSame(['Administration', 'manual', 'verified'], [$c[0]['department'], $c[0]['contact_source'], $c[0]['verification']]);
        $this->assertSame([null, null, 'unverified'], [$c[1]['department'], $c[1]['contact_source'], $c[1]['verification']], 'nothing is invented');
    }
}
