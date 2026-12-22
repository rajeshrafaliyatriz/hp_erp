<?php

namespace App\Services\Competency;

/**
 * THE THREE RULES that decide where an old role-skill row (`s_user_skill_jobrole`) lands (L1, step M5; 7 Dec 2026). Pure: it is given the rows of ONE organisation and touches no database, so it cannot
 * look at another organisation's skills or roles. Every comparison ignores capitals and outer spaces, as the columns' collation (utf8mb4_unicode_ci) does.
 *
 * WHY A LADDER. The old rows carry NO skill id (all 87,804 are NULL, measured on dev and live): the skill has to be found. Rung 1, the EXACT CODE; rung 2, the code FAMILY of an SSG skill (the old row
 * names "ACC-AUD-3001-1.1", the organisation holds the level-4 skill "ACC-AUD-4001-1.1": the level digit is removed from both); rung 3, the exact TITLE. A rung counts ONLY when it names exactly one
 * skill: two candidates are ambiguous and are never guessed, but the next rung may still decide. Nothing found is "not in the library" (consent rule: no auto-adoption of a catalogue skill).
 *
 * THE ROLE. The role id wins (94 % of the rows have one). A role that was retired is HELD, never swapped for a live role of the same name (that would attach a requirement to a different job). With no id, a
 * name that belongs to exactly one live role of the organisation is used: the rule of `jobroles:backfill-ids`.
 *
 * THE LEVEL. 1-5 as they are. The old scale went to 6: 6 becomes 5 and the original is kept. Words (Basic, Intermediate, Advanced), blanks and anything else are HELD (owner decision 4: never guessed).
 */
final class LegacySkillResolver
{
    /** An SSG skill code: three capitals, three capitals, four digits (the first is the level), a version. */
    private const SSG = '/^([A-Z]{3}-[A-Z]{3}-)[0-9]([0-9]{3}-[0-9]+\.[0-9]+)$/';

    /** @var array<string, list<int>> */
    private array $byCode = [];

    /** @var array<string, list<int>> */
    private array $byFamily = [];

    /** @var array<string, list<int>> */
    private array $byTitle = [];

    /** @var array<int, bool> role id => retired */
    private array $roles = [];

    /** @var array<string, list<int>> */
    private array $liveRoleByName = [];

    /**
     * @param  iterable<object|array>  $skills  the ALIVE skills of ONE organisation: id, title, skill_code
     * @param  iterable<object|array>  $roles  ALL roles of that organisation: id, jobrole, deleted_at
     */
    public function __construct(iterable $skills, iterable $roles)
    {
        foreach ($skills as $skill) {
            $skill = (array) $skill;
            $id = (int) $skill['id'];
            $code = self::fold($skill['skill_code'] ?? null);
            $title = self::fold($skill['title'] ?? null);
            if ($code !== '') {
                $this->byCode[$code][] = $id;
            }
            $family = self::family($skill['skill_code'] ?? null);
            if ($family !== null) {
                $this->byFamily[$family][] = $id;
            }
            if ($title !== '') {
                $this->byTitle[$title][] = $id;
            }
        }

        foreach ($roles as $role) {
            $role = (array) $role;
            $id = (int) $role['id'];
            $retired = isset($role['deleted_at']) && $role['deleted_at'] !== '';
            $this->roles[$id] = $retired;
            $name = self::fold($role['jobrole'] ?? null);
            if (! $retired && $name !== '') {
                $this->liveRoleByName[$name][] = $id;
            }
        }
    }

    /** The comparison form of a code, title or name: outer spaces off, lower case. */
    public static function fold(mixed $text): string
    {
        return mb_strtolower(trim((string) $text));
    }

    /** The code with its level digit replaced, for an SSG code only ("ACC-AUD-4001-1.1" -> "ACC-AUD-#001-1.1"); null for any other code. */
    public static function family(?string $code): ?string
    {
        if (preg_match(self::SSG, strtoupper(trim((string) $code)), $m) !== 1) {
            return null;
        }

        return $m[1] . '#' . $m[2];
    }

    /**
     * @return array{id: ?int, via: ?string, reason: ?string}
     */
    public function skill(?string $code, ?string $title): array
    {
        $codeKey = self::fold($code);
        $titleKey = self::fold($title);
        $family = self::family($code);
        $ambiguous = false;

        foreach ([
            ['code', $codeKey !== '' ? ($this->byCode[$codeKey] ?? []) : []],
            ['family', $family !== null ? ($this->byFamily[$family] ?? []) : []],
            ['title', $titleKey !== '' ? ($this->byTitle[$titleKey] ?? []) : []],
        ] as [$via, $ids]) {
            if (count($ids) === 1) {
                return ['id' => $ids[0], 'via' => $via, 'reason' => null];
            }
            if (count($ids) > 1) {
                $ambiguous = true;
            }
        }

        return ['id' => null, 'via' => null, 'reason' => $ambiguous ? LegacySkillMap::HELD_SKILL_AMBIGUOUS : LegacySkillMap::HELD_SKILL_NOT_IN_LIBRARY];
    }

    /**
     * @return array{id: ?int, via: ?string, reason: ?string}
     */
    public function role(?int $id, ?string $name): array
    {
        $id = (int) $id;
        if ($id > 0) {
            if (! array_key_exists($id, $this->roles)) {
                return ['id' => null, 'via' => null, 'reason' => LegacySkillMap::HELD_ROLE_UNRESOLVED];
            }
            if ($this->roles[$id]) {
                return ['id' => null, 'via' => null, 'reason' => LegacySkillMap::HELD_ROLE_DELETED];
            }

            return ['id' => $id, 'via' => 'id', 'reason' => null];
        }

        $ids = $this->liveRoleByName[self::fold($name)] ?? [];
        if (self::fold($name) !== '' && count($ids) === 1) {
            return ['id' => $ids[0], 'via' => 'name', 'reason' => null];
        }

        return ['id' => null, 'via' => null, 'reason' => LegacySkillMap::HELD_ROLE_UNRESOLVED];
    }

    /**
     * @return array{level: ?int, legacy_level: ?string, reason: ?string}
     */
    public static function level(mixed $raw): array
    {
        $text = trim((string) $raw);
        if (preg_match('/^[1-5]$/', $text) === 1) {
            return ['level' => (int) $text, 'legacy_level' => null, 'reason' => null];
        }
        if ($text === '6') {
            return ['level' => 5, 'legacy_level' => '6', 'reason' => null];
        }

        return ['level' => null, 'legacy_level' => $text === '' ? null : mb_substr($text, 0, 20), 'reason' => LegacySkillMap::HELD_LEVEL_TEXT];
    }
}
