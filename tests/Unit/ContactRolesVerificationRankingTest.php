<?php

namespace Tests\Unit;

use App\Domain\Signals\Opportunities\ContactRanker;
use App\Domain\Signals\Opportunities\ContactRoles;
use App\Domain\Signals\Opportunities\ContactVerifier;
use App\Domain\Signals\Opportunities\KnownContacts;
use App\Domain\Signals\Opportunities\OwnPageReader;
use PHPUnit\Framework\TestCase;

/** Pure rules of the contact agent: which roles to look for, how a contact is verified, who ranks first, what counts as enough, how a page is parsed. No database, no network. */
class ContactRolesVerificationRankingTest extends TestCase
{
    // ── roles from the signal ────────────────────────────────────────────────

    public function test_the_stakeholder_named_in_the_signal_comes_first(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', 'Trustee', ['text' => 'fee collection problems']);
        $this->assertSame('Trustee', $r[0]);
        $this->assertSame(1, count(array_keys($r, 'Trustee', true)), 'no duplicate');
    }

    public function test_a_fee_or_erp_signal_looks_for_principal_trustee_administrator_and_accounts(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', null, ['trigger_type' => 'expansion', 'text' => 'Needs a fee collection and ERP system']);
        $this->assertSame(['Principal', 'Trustee', 'Chairman', 'Administrator', 'Accounts Officer', 'Finance Head'], array_slice($r, 0, 6));
    }

    public function test_attendance_and_lms_look_for_the_academic_head_and_dean(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', null, ['text' => 'attendance tracking and an LMS for classes']);
        $this->assertSame(['Principal', 'Academic Head', 'Dean'], array_slice($r, 0, 3));
    }

    public function test_it_infrastructure_looks_for_the_it_head_first(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', null, ['text' => 'Network and Wi-Fi infrastructure upgrade']);
        $this->assertSame(['IT Head', 'System Administrator', 'Principal'], array_slice($r, 0, 3));
    }

    public function test_hr_and_payroll_look_for_the_hr_head_and_a_company_head_is_a_managing_director_not_a_principal(): void
    {
        $r = ContactRoles::forSignal('company', 'Acme Pvt Ltd', null, ['trigger_type' => 'hiring', 'text' => 'Large recruitment drive and payroll changes']);
        $this->assertSame('HR Head', $r[0]);
        $this->assertNotContains('Principal', $r);
        $this->assertContains('Managing Director', $r);
    }

    public function test_a_tender_looks_for_procurement_and_purchase(): void
    {
        $r = ContactRoles::forSignal('government', 'City Municipal Corporation', null, ['category' => 'tender', 'text' => 'RFP for school management software procurement']);
        $this->assertSame(['Procurement Head', 'Purchase Manager'], array_slice($r, 0, 2));
    }

    public function test_the_word_it_in_ordinary_text_does_not_choose_an_it_role(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', null, ['text' => 'The school said it will open a campus. It is growing.']);
        $this->assertNotContains('IT Head', $r);
        $this->assertSame(ContactResearcherRoles::defaults('school', 'Sunrise Public School'), array_slice($r, 0, 3), 'no theme: the by-type defaults are kept');
    }

    public function test_the_defaults_and_configured_extras_are_kept_and_the_list_is_bounded(): void
    {
        $r = ContactRoles::forSignal('school', 'Sunrise Public School', null, ['text' => 'fee ERP attendance network tender payroll'], ['Registrar'], 5);
        $this->assertCount(5, $r);
        $r2 = ContactRoles::forSignal('school', 'Sunrise Public School', null, [], ['Registrar']);
        $this->assertSame(['Principal', 'Director', 'Founder', 'Registrar'], $r2);
        $this->assertSame(count($r2), count(array_unique(array_map('strtolower', $r2))));
    }

    // ── verification tiers ───────────────────────────────────────────────────

    public function test_an_email_printed_on_the_organisations_own_site_at_its_own_domain_is_verified(): void
    {
        $this->assertSame('verified', ContactVerifier::email('asha.rao@sunriseschool.in', 'https://www.sunriseschool.in/leadership', 'sunriseschool.in'));
        $this->assertSame('verified', ContactVerifier::email('principal@sunriseschool.in', 'https://sunriseschool.in/contact', 'sunriseschool.in'), 'principal@ is a role mailbox, not generic');
    }

    public function test_an_email_at_the_own_domain_found_elsewhere_is_verified_only_if_the_page_is_about_the_organisation(): void
    {
        $this->assertSame('unverified', ContactVerifier::email('asha@sunriseschool.in', 'https://random-directory.example/x', 'sunriseschool.in'));
        $this->assertSame('verified', ContactVerifier::email('asha@sunriseschool.in', 'https://random-directory.example/x', 'sunriseschool.in', true));
    }

    public function test_generic_mailboxes_are_flagged_generic_not_verified(): void
    {
        foreach (['info', 'admin', 'office', 'contact', 'support', 'hello'] as $local) {
            $this->assertSame('generic', ContactVerifier::email("{$local}@sunriseschool.in", 'https://sunriseschool.in/contact', 'sunriseschool.in'), $local);
        }
        $this->assertFalse(ContactVerifier::isGenericMailbox('principal@sunriseschool.in'));
        $this->assertFalse(ContactVerifier::isGenericMailbox('hr@sunriseschool.in'));
    }

    public function test_free_mail_is_personal_domain_and_never_verified_even_on_the_own_site(): void
    {
        foreach (['gmail.com', 'yahoo.co.in', 'outlook.com', 'hotmail.com', 'rediffmail.com'] as $d) {
            $this->assertSame('personal_domain', ContactVerifier::email("asha@{$d}", 'https://sunriseschool.in/contact', 'sunriseschool.in'), $d);
        }
        $this->assertSame('unverified', ContactVerifier::email('asha@mail.sunriseschool.in.example.org', 'https://x.example/', 'sunriseschool.in'), 'mail.<other domain> is not free mail');
        $this->assertSame('verified', ContactVerifier::email('asha@mail.sunriseschool.in', 'https://sunriseschool.in/c', 'sunriseschool.in'), 'a sub-domain of its own domain');
    }

    public function test_an_email_at_another_domain_is_unverified_even_on_the_own_site(): void
    {
        $this->assertSame('unverified', ContactVerifier::email('asha@othercompany.com', 'https://sunriseschool.in/contact', 'sunriseschool.in'));
    }

    public function test_a_phone_is_verified_only_when_printed_on_the_own_site(): void
    {
        $this->assertSame('verified', ContactVerifier::phone('+919822011223', 'https://www.sunriseschool.in/contact', 'sunriseschool.in'));
        $this->assertSame('unverified', ContactVerifier::phone('+919822011223', 'https://directory.example/s', 'sunriseschool.in'));
        $this->assertSame('unverified', ContactVerifier::phone('12345', 'https://www.sunriseschool.in/contact', 'sunriseschool.in'), 'not a phone');
    }

    public function test_a_linkedin_or_name_only_contact_is_never_verified(): void
    {
        $this->assertSame('unverified', ContactVerifier::forContact(['full_name' => 'Asha Rao', 'designation' => 'Principal', 'linkedin_url' => 'https://www.linkedin.com/in/asha', 'source_url' => 'https://www.linkedin.com/in/asha'], 'sunriseschool.in', true));
    }

    public function test_the_contact_status_follows_its_email_and_a_generic_label_is_not_overridden_by_a_phone(): void
    {
        $generic = ['email' => 'info@sunriseschool.in', 'email_source_url' => 'https://sunriseschool.in/c', 'phone' => '+919822011223', 'phone_source_url' => 'https://sunriseschool.in/c'];
        $this->assertSame('generic', ContactVerifier::forContact($generic, 'sunriseschool.in'));
        $phoneOnly = ['phone' => '+919822011223', 'phone_source_url' => 'https://sunriseschool.in/c'];
        $this->assertSame('verified', ContactVerifier::forContact($phoneOnly, 'sunriseschool.in'));
        $this->assertContains(ContactVerifier::forContact([], null), ContactVerifier::ALL);
    }

    // ── ranking and primary ──────────────────────────────────────────────────

    public function test_the_best_contact_is_the_role_that_fits_with_the_most_complete_and_authoritative_details(): void
    {
        $principal = ['id' => 1, 'full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'asha@sunriseschool.in', 'source_url' => 'https://sunriseschool.in/leadership', 'verification_status' => 'verified'];
        $linkedinOnly = ['id' => 2, 'full_name' => 'Vikram Shah', 'designation' => 'Principal', 'linkedin_url' => 'https://www.linkedin.com/in/v', 'source_url' => 'https://www.linkedin.com/in/v'];
        $orgLine = ['id' => 3, 'designation' => 'Organisation contact (published)', 'email' => 'info@sunriseschool.in', 'phone' => '+919822011223', 'source_url' => 'https://sunriseschool.in/c', 'verification_status' => 'generic'];
        $this->assertSame(1, ContactRanker::best([$orgLine, $linkedinOnly, $principal], ['Principal'], 'sunriseschool.in')['id']);
        $this->assertSame(3, ContactRanker::best([$orgLine])['id'], 'with nobody else the organisation line is the primary');
    }

    public function test_a_blocked_person_and_a_company_profile_page_are_never_primary(): void
    {
        $optedOut = ['id' => 1, 'full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'a@x.in', 'consent_status' => 'opted_out'];
        $profile = ['id' => 2, 'designation' => 'Company LinkedIn page', 'linkedin_url' => 'https://www.linkedin.com/company/x', 'website' => 'https://x'];
        $this->assertNull(ContactRanker::best([$optedOut, $profile]));
    }

    // ── enough ───────────────────────────────────────────────────────────────

    public function test_a_reachable_decision_maker_and_the_organisation_line_is_enough(): void
    {
        $a = KnownContacts::assess([
            ['full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'asha@sunriseschool.in'],
            ['email' => 'info@sunriseschool.in'],
        ]);
        $this->assertTrue($a['enough']);
    }

    public function test_a_decision_maker_with_only_a_generic_mailbox_is_not_direct_and_a_line_alone_is_not_enough(): void
    {
        $this->assertFalse(KnownContacts::assess([['full_name' => 'Asha Rao', 'designation' => 'Principal', 'email' => 'info@sunriseschool.in'], ['email' => 'office@sunriseschool.in']])['enough']);
        $this->assertFalse(KnownContacts::assess([['email' => 'info@sunriseschool.in', 'phone' => '+919822011223']])['enough']);
        $this->assertFalse(KnownContacts::assess([['full_name' => 'Asha Rao', 'designation' => 'Principal', 'linkedin_url' => 'https://www.linkedin.com/in/a']])['enough'], 'a LinkedIn profile alone is not reachable');
    }

    public function test_the_configured_number_of_reachable_people_is_enough_without_an_organisation_line(): void
    {
        $three = [
            ['full_name' => 'A One', 'designation' => 'Clerk', 'phone' => '+919822011223'], ['full_name' => 'B Two', 'designation' => 'Clerk', 'email' => 'b@x.in'],
            ['full_name' => 'C Three', 'designation' => 'Clerk', 'email' => 'c@x.in'],
        ];
        $this->assertTrue(KnownContacts::assess($three, 3)['enough']);
        $this->assertFalse(KnownContacts::assess($three, 4)['enough']);
    }

    // ── own page parsing ─────────────────────────────────────────────────────

    public function test_a_page_is_parsed_into_people_with_their_own_details_and_the_general_line(): void
    {
        $html = '<html><body><nav><a href="/">Home</a></nav>
            <div class="leader"><h3>Dr. Asha Rao</h3><p>Principal</p><p>principal@sunriseschool.in</p><p>Mobile: 98220 11223</p></div>
            <div class="leader"><h3>Vikram Shah</h3><p>Director</p></div>
            <footer><p>Call us: <a href="tel:+919825044556">+91 98250 44556</a></p><a href="mailto:info@sunriseschool.in?subject=Hi">Email us</a>
            Design by <a href="mailto:hello@webagency.example">Agency</a> Fax: 98111 22334</footer></body></html>';
        $r = OwnPageReader::parse($html, 'https://sunriseschool.in/leadership', 'sunriseschool.in');

        $this->assertCount(2, $r['people']);
        $asha = $r['people'][0];
        $this->assertSame('Asha Rao', $asha['full_name']);
        $this->assertSame('Principal', $asha['designation']);
        $this->assertSame('principal@sunriseschool.in', $asha['email']);
        $this->assertSame('+919822011223', $asha['phone']);
        $this->assertSame('https://sunriseschool.in/leadership', $asha['email_source_url']);
        $vikram = $r['people'][1];
        $this->assertSame('Vikram Shah', $vikram['full_name']);
        $this->assertArrayNotHasKey('email', $vikram, 'no email is attached to a person it was not printed for, and none is guessed');
        $this->assertArrayNotHasKey('phone', $vikram);

        $this->assertSame(['info@sunriseschool.in'], array_keys($r['emails']), 'the agency address and the person address are not the organisation line');
        $this->assertSame(['+919825044556'], array_keys($r['phones']), 'a fax number is not a phone line');
    }

    public function test_a_generic_mailbox_next_to_a_person_is_not_given_to_them(): void
    {
        $r = OwnPageReader::parse('<p>Dr. Asha Rao</p><p>Principal</p><p>info@sunriseschool.in</p>', 'https://sunriseschool.in/team', 'sunriseschool.in');
        $this->assertArrayNotHasKey('email', $r['people'][0]);
        $this->assertSame(['info@sunriseschool.in'], array_keys($r['emails']));
    }

    public function test_menu_items_and_headings_are_not_taken_for_people(): void
    {
        $r = OwnPageReader::parse('<ul><li>Our Team</li><li>Contact Us</li><li>Head Office</li><li>Principal Message</li></ul><p>Sunrise Heights</p>', 'https://sunriseschool.in/', 'sunriseschool.in');
        $this->assertSame([], $r['people']);
    }

    public function test_links_are_discovered_same_domain_only_and_best_first(): void
    {
        $html = '<a href="/gallery">Gallery</a><a href="/about-us">About</a><a href="https://other.example/contact">Contact</a><a href="/contact-us#top">Contact</a>
            <a href="mailto:x@y.in">mail</a><a href="/files/brochure.pdf">Contact brochure</a><a href="/management">Management</a><a href="https://sub.sunriseschool.in/team">Team</a>';
        $links = OwnPageReader::discoverLinks($html, 'https://sunriseschool.in/', 'sunriseschool.in');
        $this->assertSame('https://sunriseschool.in/contact-us', $links[0]);
        $this->assertContains('https://sunriseschool.in/management', $links);
        $this->assertContains('https://sunriseschool.in/about-us', $links);
        $this->assertContains('https://sub.sunriseschool.in/team', $links);
        $this->assertNotContains('https://other.example/contact', $links);
        $this->assertNotContains('https://sunriseschool.in/gallery', $links);
        foreach ($links as $l) {
            $this->assertStringNotContainsString('.pdf', $l);
        }
    }
}

/** The by-type defaults, asked of the existing function so this test does not restate them. */
final class ContactResearcherRoles
{
    /** @return list<string> */
    public static function defaults(string $type, string $name): array
    {
        return array_slice(\App\Domain\Signals\Opportunities\ContactResearcher::rolesFor($type, $name, null, []), 0, 3);
    }
}
