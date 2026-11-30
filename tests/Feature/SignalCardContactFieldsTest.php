<?php

namespace Tests\Feature;

use App\Domain\Signals\Opportunities\SignalContact;
use Tests\TestCase;

/** The contact block gains consent and discovery details for the canonical signal card: additive, never assumed, nothing merged by name. */
class SignalCardContactFieldsTest extends TestCase
{
    private function row(): object
    {
        return (object) ['company_name' => 'Sunrise School', 'company_website' => 'https://sunrise.example', 'source_url' => null];
    }

    public function test_each_stored_contact_carries_consent_and_discovery_details_as_stored(): void
    {
        $stored = [
            ['full_name' => 'A Sharma', 'designation' => 'Principal', 'email' => 'a@sunrise.example', 'department' => 'Admin', 'source' => 'found',
                'consent_status' => 'granted', 'email_opt_out' => 1, 'do_not_call' => 0, 'is_primary' => 1, 'researched_at' => '2026-11-02 08:12:00'],
            ['full_name' => 'A Sharma', 'designation' => 'IT Head', 'phone' => '9876543210'],
        ];
        $out = SignalContact::build($this->row(), null, null, [], [], $stored);

        $this->assertCount(2, $out['contacts'], 'two people with the same name stay two');
        $this->assertSame('granted', $out['contacts'][0]['consent_status']);
        $this->assertTrue($out['contacts'][0]['email_opt_out']);
        $this->assertFalse($out['contacts'][0]['do_not_call']);
        $this->assertTrue($out['contacts'][0]['is_primary']);
        $this->assertSame('2026-11-02 08:12:00', $out['contacts'][0]['researched_at']);
        $this->assertSame('Admin', $out['contacts'][0]['department']);
        // a contact whose columns are not recorded is null, never "consented"
        $this->assertNull($out['contacts'][1]['consent_status']);
        $this->assertNull($out['contacts'][1]['email_opt_out']);
        $this->assertSame('unverified', $out['contacts'][1]['verification']);
        // the earlier keys are all still there
        foreach (['name', 'designation', 'email', 'phone', 'linkedin', 'source_url', 'verification', 'department', 'contact_source', 'website', 'location'] as $key) {
            $this->assertArrayHasKey($key, $out['contacts'][0]);
        }
    }
}
