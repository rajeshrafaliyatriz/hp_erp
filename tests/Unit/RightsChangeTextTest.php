<?php

namespace Tests\Unit;

use App\Support\RightsChangeText;
use PHPUnit\Framework\TestCase;

/**
 * The audit screen's detail for a rights change, in words (RP-004). The stored payload is untouched; only what the endpoint hands the screen is a sentence, and anything
 * this does not recognise comes back exactly as stored.
 */
class RightsChangeTextTest extends TestCase
{
    private function stored(array $payload): string
    {
        return json_encode($payload);
    }

    public function test_a_matrix_save_names_the_role_and_what_was_granted_and_removed(): void
    {
        $text = RightsChangeText::describe($this->stored([
            'kind' => 'matrix_saved', 'profile_id' => 123, 'profile_name' => 'HR', 'actor_name' => 'Asha Shah',
            'granted_count' => 2, 'revoked_count' => 1, 'modified_count' => 0,
            'granted' => ['Role & Permissions', 'User Management'], 'revoked' => ['Employee Directory'],
        ]));

        $this->assertSame('Saved the permissions of "HR": granted 2 screens (Role & Permissions, User Management); removed 1 screen (Employee Directory).', $text);
    }

    public function test_a_long_list_is_cut_after_five_names_and_the_count_stays_exact(): void
    {
        $names = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        $text = RightsChangeText::describe($this->stored(['kind' => 'matrix_saved', 'profile_name' => 'Ops', 'granted_count' => 7, 'revoked_count' => 0, 'granted' => $names, 'revoked' => []]));

        $this->assertSame('Saved the permissions of "Ops": granted 7 screens (A, B, C, D, E and 2 more).', $text);
    }

    public function test_a_save_that_changed_only_actions_or_nothing_says_so(): void
    {
        $this->assertSame(
            'Saved the permissions of "HR": changed what it may do on 3 screens.',
            RightsChangeText::describe($this->stored(['kind' => 'matrix_saved', 'profile_name' => 'HR', 'granted_count' => 0, 'revoked_count' => 0, 'modified_count' => 3])),
        );
        $this->assertSame(
            'Saved the permissions of "HR": no change.',
            RightsChangeText::describe($this->stored(['kind' => 'matrix_saved', 'profile_name' => 'HR', 'granted_count' => 0, 'revoked_count' => 0])),
        );
    }

    public function test_the_role_events_read_as_sentences(): void
    {
        $this->assertSame('Created the role "Sales Lead".', RightsChangeText::describe($this->stored(['kind' => 'role_created', 'profile_name' => 'Sales Lead'])));
        $this->assertSame('Renamed the role "Interns" to "Trainees".', RightsChangeText::describe($this->stored(['kind' => 'role_updated', 'profile_name' => 'Trainees', 'old_name' => 'Interns', 'new_name' => 'Trainees'])));
        $this->assertSame('Changed the description of the role "Interns".', RightsChangeText::describe($this->stored(['kind' => 'role_updated', 'profile_name' => 'Interns'])));
        $this->assertSame('Deleted the role "Interns".', RightsChangeText::describe($this->stored(['kind' => 'role_deleted', 'profile_name' => 'Interns'])));
    }

    public function test_anything_it_does_not_recognise_comes_back_exactly_as_stored(): void
    {
        $unknownKind = $this->stored(['kind' => 'something_new', 'profile_name' => 'HR']);

        $this->assertSame($unknownKind, RightsChangeText::describe($unknownKind));
        $this->assertSame('not json at all', RightsChangeText::describe('not json at all'));
        $this->assertSame('{"no":"kind"}', RightsChangeText::describe('{"no":"kind"}'));
        $this->assertNull(RightsChangeText::describe(null));
    }
}
