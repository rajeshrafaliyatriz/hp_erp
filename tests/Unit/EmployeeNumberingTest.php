<?php

namespace Tests\Unit;

use App\Services\HRMS\EmployeeNumbering;
use PHPUnit\Framework\TestCase;

/**
 * The next employee number (QF11, 5 Dec 2026; owner point 21; decision DEC10 = "the Employee Directory is the master").
 *
 * The rule is the one EmployeeDirectoryController used to keep privately (F-162), moved unchanged: it reads the scheme the organisation already uses - the most common prefix,
 * the widest zero padding in that group, one past its highest number. EMP001 -> EMP002. 7 -> 8. Nothing at all -> 1. These cases pin it, so moving it could not change it.
 *
 * Real shapes (live, 4 Dec): tenant 1 holds `EMP001, EMP001, 1, EMP001`; tenants 2, 3 and 7 hold nothing but `EMP001`; tenant 6 (dev = live) has one number, "2"; and 282 of 299
 * people have no number at all.
 */
class EmployeeNumberingTest extends TestCase
{
    public function test_an_organisation_with_no_numbers_starts_at_1(): void
    {
        $this->assertSame('1', EmployeeNumbering::next([]));
    }

    public function test_blanks_and_nulls_are_not_numbers(): void
    {
        $this->assertSame('1', EmployeeNumbering::next([null, '', '   ']));
    }

    public function test_a_prefixed_scheme_continues_with_its_padding(): void
    {
        $this->assertSame('EMP002', EmployeeNumbering::next(['EMP001']));
        $this->assertSame('EMP010', EmployeeNumbering::next(['EMP009']));
    }

    public function test_it_is_one_past_the_highest_not_the_count(): void
    {
        $this->assertSame('EMP011', EmployeeNumbering::next(['EMP001', 'EMP002', 'EMP010']));
    }

    public function test_bare_numbers_continue(): void
    {
        $this->assertSame('8', EmployeeNumbering::next(['7']));
        $this->assertSame('10', EmployeeNumbering::next(['1', '2', '9']));
    }

    public function test_tenant_6s_real_shape_one_person_numbered_2_gets_3(): void
    {
        $this->assertSame('3', EmployeeNumbering::next(['2']));
    }

    public function test_the_number_grows_past_its_padding_instead_of_wrapping(): void
    {
        $this->assertSame('EMP1000', EmployeeNumbering::next(['EMP999']));
    }

    public function test_the_widest_padding_in_the_group_is_kept(): void
    {
        $this->assertSame('EMP0003', EmployeeNumbering::next(['EMP1', 'EMP0002']));
    }

    public function test_the_most_common_prefix_wins_over_a_stray_one(): void
    {
        $this->assertSame('EMP004', EmployeeNumbering::next(['EMP001', 'EMP002', 'EMP003', 'A1']));
    }

    public function test_tenant_1s_real_shape_three_EMP001_and_one_bare_1_is_an_EMP_organisation(): void
    {
        $this->assertSame('EMP002', EmployeeNumbering::next(['EMP001', 'EMP001', '1', 'EMP001']));
    }

    public function test_values_that_do_not_end_in_digits_are_ignored(): void
    {
        $this->assertSame('EMP002', EmployeeNumbering::next(['ABC', 'EMP001']));
        $this->assertSame('1', EmployeeNumbering::next(['ABC', 'XYZ']));
    }

    public function test_spaces_around_a_stored_value_are_ignored(): void
    {
        $this->assertSame('EMP002', EmployeeNumbering::next([' EMP001 ']));
    }

    public function test_the_prefix_keeps_its_own_letter_case(): void
    {
        $this->assertSame('emp002', EmployeeNumbering::next(['emp001']));
    }

    public function test_a_tie_between_a_prefixed_scheme_and_bare_numbers_goes_to_the_prefixed_scheme(): void
    {
        // CHARACTERISATION of what the moved code does. The old comment above the sort says "the plain-number group breaks a tie"; the comparator actually puts the prefixed group first.
        $this->assertSame('EMP002', EmployeeNumbering::next(['EMP001', '1']));
    }

    public function test_two_prefixes_tied_keep_the_one_met_first(): void
    {
        $this->assertSame('EMP006', EmployeeNumbering::next(['EMP005', 'TMP100']));
    }

    public function test_it_accepts_any_iterable_not_only_arrays(): void
    {
        $this->assertSame('EMP003', EmployeeNumbering::next(new \ArrayIterator(['EMP001', 'EMP002'])));
        $this->assertSame('EMP003', EmployeeNumbering::next((function () { yield 'EMP001'; yield 'EMP002'; })()));
    }
}
