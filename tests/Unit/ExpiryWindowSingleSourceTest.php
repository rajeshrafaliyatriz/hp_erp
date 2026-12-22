<?php

namespace Tests\Unit;

use App\Support\Competency\CertificationCompliance;
use PHPUnit\Framework\TestCase;

/**
 * ONE "expiring soon" window for credentials and certificates (QF14, 5 Dec 2026; gap GAP13; owner decision: 90 days).
 *
 * Five screens each had their own number for the same table: the credential register 60, the capability Dashboard 30, the HR Dashboard 30, the home widget 90 and the LMS
 * 90 - so one credential could be "expiring" on one screen and fine on the next. The owner chose 90 days everywhere (the reminders at 30 and 7 days are a separate matter).
 *
 * `CertificationCompliance::EXPIRING_WINDOW_DAYS` is the single source. The ladder test pins the boundary; the guard tests read the source of every screen that used to carry
 * its own number and fail if one stops using the constant, which is how this kind of drift comes back.
 */
class ExpiryWindowSingleSourceTest extends TestCase
{
    private function row(?int $daysFromToday, string $status = 'valid'): object
    {
        return (object) [
            'status' => $status,
            'expiry_date' => $daysFromToday === null ? null : date('Y-m-d', strtotime(($daysFromToday >= 0 ? '+' : '') . $daysFromToday . ' days')),
        ];
    }

    public function test_the_window_is_ninety_days(): void
    {
        $this->assertSame(90, CertificationCompliance::EXPIRING_WINDOW_DAYS);
    }

    public function test_the_ladder_turns_to_expiring_soon_exactly_at_the_window(): void
    {
        $this->assertSame('compliant', CertificationCompliance::state($this->row(91))['key']);
        $this->assertSame('expiring', CertificationCompliance::state($this->row(90))['key']);
        $this->assertSame('expiring', CertificationCompliance::state($this->row(61))['key'], 'the old 60-day rule would have called this fine');
        $this->assertSame('expiring', CertificationCompliance::state($this->row(0))['key']);
        $this->assertSame('non_compliant', CertificationCompliance::state($this->row(-1))['key']);
    }

    public function test_the_reason_names_the_window_it_used(): void
    {
        $this->assertSame('Expires within 90 days', CertificationCompliance::state($this->row(75))['reason']);
    }

    public function test_a_credential_that_never_expires_and_a_revoked_one_are_unaffected(): void
    {
        $this->assertSame('compliant', CertificationCompliance::state($this->row(null))['key']);
        $this->assertSame('non_compliant', CertificationCompliance::state($this->row(500, 'revoked'))['key']);
    }

    /**
     * 22 Dec 2026 (Master Setup > Credential reminders): the constant is now the DEFAULT of one door, `CertificationCompliance::expiringDays($tenant)` (the organisation's own number, else the
     * constant), and the LMS list asks the same organisation's number through `CredentialWindows::warningDays` (the installation's setting stays its fallback).
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function screensThatMustUseTheOneWindow(): array
    {
        return [
            'capability Dashboard (work queue)' => ['app/Services/Competency/CommandCenterService.php', 'CertificationCompliance::expiringDays('],
            'HR Dashboard (Action Center row)' => ['app/Services/Dashboard/HrDashboardService.php', 'CertificationCompliance::expiringDays('],
            'home widget' => ['app/Services/Dashboard/MeDashboardService.php', 'CertificationCompliance::expiringDays('],
            'LMS certificates list' => ['app/Http/Controllers/Api/LmsLearningController.php', 'CredentialWindows::class)->warningDays('],
        ];
    }

    /** @dataProvider screensThatMustUseTheOneWindow */
    #[\PHPUnit\Framework\Attributes\DataProvider('screensThatMustUseTheOneWindow')]
    public function test_every_screen_reads_the_one_window_instead_of_its_own_number(string $file, string $door): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

        $this->assertStringContainsString($door, $source, $file . ' must use the shared window');
    }

    public function test_the_old_per_screen_numbers_are_gone(): void
    {
        $root = dirname(__DIR__, 2) . '/';
        $read = fn (string $file): string => (string) file_get_contents($root . $file);

        $this->assertStringNotContainsString('Expiring Certifications (30 Days)', $read('app/Services/Competency/CommandCenterService.php'));
        $this->assertStringNotContainsString('$in30Days', $read('app/Services/Competency/CommandCenterService.php'));
        $this->assertStringNotContainsString("strtotime('+30 days')", $read('app/Services/Dashboard/HrDashboardService.php'));
        $this->assertStringNotContainsString("strtotime('+90 days')", $read('app/Services/Dashboard/MeDashboardService.php'));
        $this->assertStringNotContainsString("env('LMS_CERT_EXPIRY_WARNING_DAYS', 90)", $read('app/Http/Controllers/Api/LmsLearningController.php'));
    }

    public function test_the_dashboard_label_is_built_from_the_window_not_typed(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Competency/CommandCenterService.php');

        $this->assertMatchesRegularExpression("/'label' => 'Expiring Certifications \(' \. \\\$expiryDays \. ' Days\)'/", $source);
        $this->assertStringContainsString('$expiryDays = CertificationCompliance::expiringDays($sid);', $source, 'and that number is the shared window of the organisation, not a typed one');
    }
}
