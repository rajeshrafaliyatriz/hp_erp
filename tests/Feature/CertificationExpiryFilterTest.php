<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CertificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The credential register's "expiring soon" filter follows the ONE shared window (QF14, 5 Dec 2026; owner decision: 90 days).
 *
 * The register's Expiring Soon tab and tile sent `expiry_window=60`, a number typed in the browser, while the server's own compliance ladder used its constant - two places that
 * had to agree. The filter now also understands `soon`, meaning "the shared window", so no screen has to type a number; the explicit "Next 30 / 60 / 90 days" choices stay
 * as ordinary filters. `filteredQuery` is private and reads one table, so it is called through reflection.
 */
class CertificationExpiryFilterTest extends TestCase
{
    private const T = 6101;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name');
            $t->string('status')->default('valid');
            $t->date('expiry_date')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
    }

    private function add(string $name, ?int $daysFromToday, string $status = 'valid', int $tenant = self::T, bool $deleted = false): void
    {
        DB::table('s_competency_certifications')->insert([
            'sub_institute_id' => $tenant, 'name' => $name, 'status' => $status,
            'expiry_date' => $daysFromToday === null ? null : date('Y-m-d', strtotime(($daysFromToday >= 0 ? '+' : '') . $daysFromToday . ' days')),
            'deleted_at' => $deleted ? '2026-12-01 10:00:00' : null,
        ]);
    }

    /** @return list<string> the names the filter keeps, A-Z */
    private function names(array $query): array
    {
        $controller = new CertificationController();
        $method = new \ReflectionMethod($controller, 'filteredQuery');

        $names = $method->invoke($controller, Request::create('/x', 'GET', $query), self::T)->pluck('name')->all();
        sort($names);

        return $names;
    }

    private function seedRows(): void
    {
        $this->add('in 10 days', 10);
        $this->add('in 45 days', 45);
        $this->add('in 75 days', 75);
        $this->add('in 90 days', 90);
        $this->add('in 91 days', 91);
        $this->add('never expires', null);
        $this->add('expired yesterday', -1);
        $this->add('revoked in 20 days', 20, 'revoked');
        $this->add('flagged expired, date ahead', 20, 'expired');
        $this->add('deleted in 20 days', 20, 'valid', self::T, true);
        $this->add('other organisation in 20 days', 20, 'valid', 6102);
    }

    public function test_soon_means_the_shared_90_day_window(): void
    {
        $this->seedRows();

        $this->assertSame(['in 10 days', 'in 45 days', 'in 75 days', 'in 90 days'], $this->names(['expiry_window' => 'soon']));
    }

    public function test_soon_leaves_out_revoked_and_flagged_expired_deleted_other_organisation_and_open_ended(): void
    {
        $this->seedRows();

        $kept = $this->names(['expiry_window' => 'soon']);
        foreach (['revoked in 20 days', 'flagged expired, date ahead', 'deleted in 20 days', 'other organisation in 20 days', 'never expires', 'expired yesterday', 'in 91 days'] as $left) {
            $this->assertNotContains($left, $kept, $left);
        }
    }

    public function test_the_explicit_next_n_days_choices_still_work_as_ordinary_filters(): void
    {
        $this->seedRows();

        $this->assertSame(['in 10 days'], $this->names(['expiry_window' => '30']));
        $this->assertSame(['in 10 days', 'in 45 days'], $this->names(['expiry_window' => '60']));
        $this->assertSame(['in 10 days', 'in 45 days', 'in 75 days', 'in 90 days'], $this->names(['expiry_window' => '90']));
    }

    public function test_already_expired_and_no_filter_are_unchanged(): void
    {
        $this->seedRows();

        $this->assertSame(['expired yesterday', 'flagged expired, date ahead'], $this->names(['expiry_window' => 'expired']));
        $this->assertCount(9, $this->names([]), 'every live row of the organisation when no window is chosen');
    }

    public function test_soon_follows_the_constant_not_a_typed_number(): void
    {
        $this->seedRows();
        $constant = \App\Support\Competency\CertificationCompliance::EXPIRING_WINDOW_DAYS;

        $this->assertSame($this->names(['expiry_window' => (string) $constant]), $this->names(['expiry_window' => 'soon']));
    }
}
