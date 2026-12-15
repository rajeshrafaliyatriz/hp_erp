<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Definition\Summary;
use App\Support\RoleKey;
use PHPUnit\Framework\TestCase;

/**
 * The sentence that says who a step reaches, for a role: found in a real browser on 15 Dec 2026 ("give everyone who is a hr manager a task"). A role is said the way a person
 * would say it: "an HR manager", "a department head", "an administrator". Every role the product has must read correctly, so the test walks the whole list.
 */
class SummaryWordsTest extends TestCase
{
    public function test_a_role_is_said_the_way_a_person_says_it(): void
    {
        $expected = [
            'employee' => 'an employee',
            'reporting_manager' => 'a reporting manager',
            'department_head' => 'a department head',
            'hr_executive' => 'an HR executive',
            'hr_manager' => 'an HR manager',
            'administrator' => 'an administrator',
            'executive' => 'an executive',
            'auditor' => 'an auditor',
            'recruiter' => 'a recruiter',
        ];

        $this->assertEqualsCanonicalizing(RoleKey::ALL, array_keys($expected), 'every role of the product is covered by this list');
        foreach ($expected as $key => $words) {
            $this->assertSame('everyone who is ' . $words, Summary::who('role:' . $key), $key);
        }
    }

    public function test_a_role_nobody_has_is_said_without_inventing_words(): void
    {
        $this->assertSame('everyone who is in that role', Summary::who('role:made_up_role'));
    }
}
