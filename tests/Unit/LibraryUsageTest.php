<?php

namespace Tests\Unit;

use App\Support\Competency\LibraryUsage;
use PHPUnit\Framework\TestCase;

/**
 * The sentence a refused library delete gives (QF27, gap GAP20). Pure: no database.
 *
 * The competencies are named (up to five) so the person knows where to go, and the sentence says what to do: take the item out of them first.
 */
class LibraryUsageTest extends TestCase
{
    public function test_one_competency_is_named_and_the_next_step_is_said(): void
    {
        $this->assertSame(
            'This knowledge item is used by 1 competency (Secure Software Engineering). Remove it from that competency first, then delete it.',
            LibraryUsage::message('knowledge item', 1, ['Secure Software Engineering'])
        );
    }

    public function test_a_few_competencies_are_all_named(): void
    {
        $this->assertSame(
            'This job role task is used by 3 competencies (A, B, C). Remove it from them first, then delete it.',
            LibraryUsage::message('job role task', 3, ['A', 'B', 'C'])
        );
    }

    public function test_many_competencies_name_five_and_count_the_rest(): void
    {
        $this->assertSame(
            'This skill is used by 7 competencies (A, B, C, D, E and 2 more). Remove it from them first, then delete it.',
            LibraryUsage::message('skill', 7, ['A', 'B', 'C', 'D', 'E'])
        );
    }

    public function test_exactly_the_names_given_are_never_padded_with_a_false_rest(): void
    {
        $this->assertStringNotContainsString('more', LibraryUsage::message('ability item', 5, ['A', 'B', 'C', 'D', 'E']));
    }

    public function test_the_nouns_read_naturally_and_unknown_kinds_fall_back_to_the_library_label(): void
    {
        $this->assertSame('knowledge item', LibraryUsage::noun('knowledge', 'Knowledge'));
        $this->assertSame('behaviour item', LibraryUsage::noun('behaviour', 'Behaviour'));
        $this->assertSame('job role task', LibraryUsage::noun('jobrole-task', 'Job role task'));
        $this->assertSame('skill', LibraryUsage::noun('skill', 'Skill'));
        $this->assertSame('shared entry', LibraryUsage::noun('invisible', 'Shared Entry'));
    }
}
