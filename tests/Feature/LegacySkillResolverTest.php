<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillResolver;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A: the three RULES that decide where an old role-skill row (`s_user_skill_jobrole`) lands, with no database (7 Dec 2026).
 *
 * Measured first (SELECT on dev and live, identical): the old rows carry NO skill id (all 87,804) and 94 % a role id; the skill is found by CODE, by the code FAMILY of an SSG skill (the level digit of
 * "ACC-AUD-4001-1.1" removed) or by TITLE; levels are 1-6 plus the words Basic / Intermediate / Advanced and 14 blanks. What is pinned here, and why:
 *  - the skill ladder: exact code, then family (only for SSG-shaped codes), then exact title; a rung counts only when it names EXACTLY ONE skill; two candidates are "ambiguous" and never guessed;
 *  - the role rule: the role id wins; a retired role is held (not re-attached to a same-named live role); no id means a unique live name, as JobrolesBackfillIds does;
 *  - the level rule: 1-5 as they are, 6 becomes 5 and the original is kept, words and blanks are held (owner decision 4), never guessed.
 */
class LegacySkillResolverTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function skills(): array
    {
        return [
            ['id' => 1, 'title' => 'Auditing and Assurance Standards', 'skill_code' => 'ACC-AUD-4001-1.1'],
            ['id' => 2, 'title' => 'Audit Frameworks', 'skill_code' => 'ACC-AUD-3002-1.1'],
            ['id' => 3, 'title' => 'Active Listening', 'skill_code' => '2.A.1.b'],
            ['id' => 4, 'title' => 'Alpha', 'skill_code' => 'JUN160'],
            ['id' => 5, 'title' => 'Beta', 'skill_code' => 'JUN160'],
            ['id' => 6, 'title' => 'Same Title', 'skill_code' => null],
            ['id' => 7, 'title' => ' same title ', 'skill_code' => ''],
            ['id' => 8, 'title' => 'Unique Title', 'skill_code' => 'X1'],
        ];
    }

    private function resolver(): LegacySkillResolver
    {
        return new LegacySkillResolver($this->skills(), [
            ['id' => 10, 'jobrole' => 'Nurse', 'deleted_at' => null],
            ['id' => 11, 'jobrole' => 'nurse ', 'deleted_at' => null],
            ['id' => 12, 'jobrole' => 'Doctor', 'deleted_at' => null],
            ['id' => 13, 'jobrole' => 'Doctor', 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 14, 'jobrole' => 'Retired', 'deleted_at' => '2026-01-01 00:00:00'],
        ]);
    }

    public function test_the_skill_ladder_takes_the_exact_code_first_then_the_code_family_then_the_title(): void
    {
        $r = $this->resolver();

        $this->assertSame(['id' => 3, 'via' => 'code', 'reason' => null], $r->skill('2.A.1.b', 'Something else'), 'an O*NET code is found by the code, whatever the title says');
        $this->assertSame(['id' => 1, 'via' => 'code', 'reason' => null], $r->skill(' acc-aud-4001-1.1 ', null), 'capitals and outer spaces do not matter (the column collation ignores them too)');
        $this->assertSame(1, $r->skill('ACC-AUD-4001-1.1', 'Audit Frameworks')['id'], 'the code beats the title');

        // the old row names the level-3 variant ACC-AUD-3001, the organisation holds the level-4 skill ACC-AUD-4001: same family
        $this->assertSame(['id' => 1, 'via' => 'family', 'reason' => null], $r->skill('ACC-AUD-3001-1.1', 'A title nobody has'));
        // a code that is not SSG-shaped has no family
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'skill_not_in_library'], $r->skill('2.A.1.z', 'A title nobody has'));

        $this->assertSame(['id' => 8, 'via' => 'title', 'reason' => null], $r->skill(null, '  UNIQUE title '));
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'skill_not_in_library'], $r->skill('', ''), 'nothing to look for');
    }

    public function test_a_rung_that_names_two_skills_is_never_guessed_and_the_next_rung_may_still_decide(): void
    {
        $r = $this->resolver();

        // two skills carry the code JUN160: the code cannot decide, the title can
        $this->assertSame(['id' => 4, 'via' => 'title', 'reason' => null], $r->skill('JUN160', 'Alpha'));
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'skill_ambiguous'], $r->skill('JUN160', 'Nobody'), 'two candidates and nothing to choose: held, not guessed');
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'skill_ambiguous'], $r->skill(null, 'same title'), 'two skills with the same title');

        // two skills of one family (levels 4 and 5): the family cannot decide
        $both = new LegacySkillResolver([
            ['id' => 1, 'title' => 'Level four', 'skill_code' => 'ACC-AUD-4001-1.1'],
            ['id' => 2, 'title' => 'Level five', 'skill_code' => 'ACC-AUD-5001-1.1'],
        ], []);
        $this->assertSame('skill_ambiguous', $both->skill('ACC-AUD-3001-1.1', 'Nothing')['reason']);
        $this->assertSame(['id' => 2, 'via' => 'title', 'reason' => null], $both->skill('ACC-AUD-3001-1.1', 'level FIVE'));
    }

    public function test_the_role_rule_trusts_the_id_holds_a_retired_role_and_uses_a_unique_live_name_only_without_an_id(): void
    {
        $r = $this->resolver();

        $this->assertSame(['id' => 12, 'via' => 'id', 'reason' => null], $r->role(12, 'a different name'));
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'role_deleted'], $r->role(14, 'Retired'));
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'role_deleted'], $r->role(13, 'Doctor'), 'a retired role is not swapped for the live role of the same name');
        $this->assertSame(['id' => null, 'via' => null, 'reason' => 'role_unresolved'], $r->role(99, 'Doctor'), 'an id that is not a role of this organisation');

        $this->assertSame(['id' => 12, 'via' => 'name', 'reason' => null], $r->role(null, '  doctor '), 'one LIVE role has that name (the retired one does not count)');
        $this->assertSame(12, $r->role(0, 'DOCTOR')['id'], 'a zero id is no id');
        $this->assertSame('role_unresolved', $r->role(null, 'Nurse')['reason'], 'two live roles called Nurse');
        $this->assertSame('role_unresolved', $r->role(null, 'Nobody')['reason']);
        $this->assertSame('role_unresolved', $r->role(null, '  ')['reason']);
    }

    public function test_the_level_rule_keeps_one_to_five_turns_six_into_five_and_holds_words_and_blanks(): void
    {
        foreach (['1' => 1, '2' => 2, ' 3 ' => 3, '4' => 4, '5' => 5, 3 => 3] as $raw => $level) {
            $this->assertSame(['level' => $level, 'legacy_level' => null, 'reason' => null], LegacySkillResolver::level($raw), 'level ' . $raw);
        }
        $this->assertSame(['level' => 5, 'legacy_level' => '6', 'reason' => null], LegacySkillResolver::level('6'), 'the old scale went to 6: 5 is the new top, the original is kept');
        $this->assertSame(['level' => 5, 'legacy_level' => '6', 'reason' => null], LegacySkillResolver::level(6));

        foreach (['Basic', 'Intermediate', 'Advanced', '0', '7', '3.5'] as $word) {
            $this->assertSame(['level' => null, 'legacy_level' => $word, 'reason' => 'level_text'], LegacySkillResolver::level($word), $word . ' is held, never guessed');
        }
        $this->assertSame(['level' => null, 'legacy_level' => null, 'reason' => 'level_text'], LegacySkillResolver::level(null));
        $this->assertSame(['level' => null, 'legacy_level' => null, 'reason' => 'level_text'], LegacySkillResolver::level('  '));
        $this->assertSame(20, strlen((string) LegacySkillResolver::level(str_repeat('x', 40))['legacy_level']), 'the map column holds 20 characters: the original is cut to fit, the row is still held');
    }

    public function test_the_code_family_removes_the_level_digit_of_an_ssg_code_only(): void
    {
        $this->assertSame('ACC-AUD-#001-1.1', LegacySkillResolver::family('ACC-AUD-4001-1.1'));
        $this->assertSame('ACC-AUD-#001-1.1', LegacySkillResolver::family(' acc-aud-3001-1.1 '));
        $this->assertSame('ACC-AUD-#012-2.10', LegacySkillResolver::family('ACC-AUD-5012-2.10'));
        $this->assertNull(LegacySkillResolver::family('2.A.1.b'), 'an O*NET element id has no family');
        $this->assertNull(LegacySkillResolver::family('JUN160'));
        $this->assertNull(LegacySkillResolver::family(null));
    }
}
