<?php

namespace App\Services\Competency;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE READER of the five WORDS of a capability level: what an organisation calls level 1, 2, 3, 4 and 5 (Master Setup slice 2 of the Capability scale, the owner's answers D18 and D33).
 *
 * The scale is fixed at five levels and a level is a NUMBER everywhere it is stored (a rating, a requirement, a proposal), so a word is only ever what a screen or a sentence prints. The
 * words are the organisation's own, and they have ONE editor: Frameworks and requirements > Levels (`StudioController::updateLevel`), which keeps them in `s_proficiency_levels`, the rows
 * with no skill, the word in `type_description`. Master Setup does not copy them (a second place to rename a level would disagree with the first). Until an organisation rewords a level,
 * every screen shows ONE default set, `DEFAULTS`, and everything that prints a level asks HERE, so a test result, a sentence and the Levels screen can never use different words.
 *
 * WHAT IT READS, exactly what the Levels screen shows for an organisation: THIS organisation's rows with no skill that are not removed, a level read as the Studio reads it (`(int)` of
 * `proficiency_type`), and when a level has more than one row the FIRST one (the lowest id, as the screen takes the first it finds). A level with no row, a row with an empty or blank word,
 * or a word that is not valid text has the default word of that level, so the answer ALWAYS has the five levels 1 to 5 and never an empty word. A sixth row (the screen keeps it hidden) is
 * ignored. Another organisation's rows are never read, and neither are the platform's (a row with no organisation): the Levels screen does not show them either. The screen's own fall-back to
 * ANY row of the organisation when it has no scale of its own is NOT copied: a row that belongs to a skill is not the name of a level of the scale.
 *
 * A word is tidied only when it is read (outer spaces gone, as the screen does); what the Studio writes is not changed here. A host that has not made the table (a missing table is
 * recognised, any other database error is not hidden) gives the defaults, so a result screen is never refused because the Levels table is not there.
 *
 * ONE LOOKUP PER ORGANISATION PER OBJECT: a loop that words a hundred rows asks once (`app()` gives a new object each time, so nothing is stale across requests; do not keep one in a
 * service that lives longer than a request). `forget` empties the memo (a test that rewords a level and asks again).
 *
 * THE DEFAULT SET is the one the Levels screen and thirteen other screens have always shown (decision DEC4 = A, answered 4 Dec 2026, and D33, 23 Dec 2026). The front end holds the same
 * five words (`lib/competency/proficiency-scale.ts`, `DEFAULT_LEVEL_NAMES`); each repository has a test that pins its five strings, so the two cannot drift apart unnoticed.
 */
final class ProficiencyWords
{
    /** The five levels of the scale, lowest first. */
    public const LEVELS = [1, 2, 3, 4, 5];

    /** What every level is called until an organisation rewords it. Keep in step with `DEFAULT_LEVEL_NAMES` in the front end (`lib/competency/proficiency-scale.ts`). */
    public const DEFAULTS = [
        1 => 'Awareness',
        2 => 'Working Knowledge',
        3 => 'Applied Expertise',
        4 => 'Advanced Practice',
        5 => 'Strategic Leadership',
    ];

    /** The table that holds the organisation's words (the rows with no skill). */
    public const TABLE = 's_proficiency_levels';

    /** The `source` of an answer in which no level has a word of the organisation's own. */
    public const SOURCE_DEFAULT = 'default';

    /** The `source` of an answer in which at least one level has a word of the organisation's own. */
    public const SOURCE_ORGANISATION = 'organisation';

    /** @var array<int, array{words: array<int, string>, own: list<int>, source: string}> the answers already given, by organisation */
    private array $memo = [];

    /** @return array{words: array<int, string>, own: list<int>, source: string} what applies when no level has a word of its own: the default set */
    public static function defaults(): array
    {
        return ['words' => self::DEFAULTS, 'own' => [], 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * A word as it is read: outer spaces (and any other white space, a no-break space included) gone. Empty for anything that is not valid text, so it falls to the default word.
     */
    public static function tidy(mixed $word): string
    {
        if (! is_string($word) || ! mb_check_encoding($word, 'UTF-8')) {
            return '';
        }

        return trim((string) preg_replace('/^\s+|\s+$/u', '', $word));
    }

    /**
     * The words that apply to an organisation.
     *
     * `words` is always the five levels, 1 to 5, each a word that is not empty; `own` is the levels whose word is the organisation's own (the rest are the default word); `source` is
     * `organisation` when at least one is, `default` when none is. An organisation of 0 or less (no organisation) has the defaults, without asking the database.
     *
     * @return array{words: array<int, string>, own: list<int>, source: string}
     */
    public function for(int $tenant): array
    {
        if ($tenant <= 0) {
            return self::defaults();
        }

        return $this->memo[$tenant] ??= $this->read($tenant);
    }

    /** @return array<int, string> level (1 to 5) => the word, never empty */
    public function words(int $tenant): array
    {
        return $this->for($tenant)['words'];
    }

    /** The word of one level; for a number that is not one of the five levels, "Level N". */
    public function word(int $tenant, int $level): string
    {
        return $this->words($tenant)[$level] ?? ('Level ' . $level);
    }

    /** Forget every answer already given (the next question goes to the table again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /** @return array{words: array<int, string>, own: list<int>, source: string} */
    private function read(int $tenant): array
    {
        try {
            $rows = DB::table(self::TABLE)
                ->where('sub_institute_id', $tenant)
                ->whereNull('skill_id')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['proficiency_type', 'type_description']);
        } catch (QueryException $e) {
            // A host that has not made the table has no words of its own: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }

            return self::defaults();
        }

        // the first row of each level, in the order of the ids (the Levels screen takes the first row it finds for a level)
        $first = [];
        foreach ($rows as $row) {
            $level = (int) $row->proficiency_type;
            if (in_array($level, self::LEVELS, true) && ! array_key_exists($level, $first)) {
                $first[$level] = self::tidy($row->type_description);
            }
        }

        $words = [];
        $own = [];
        foreach (self::LEVELS as $level) {
            $word = $first[$level] ?? '';
            if ($word === '') {
                $words[$level] = self::DEFAULTS[$level];
            } else {
                $words[$level] = $word;
                $own[] = $level;
            }
        }

        return ['words' => $words, 'own' => $own, 'source' => $own === [] ? self::SOURCE_DEFAULT : self::SOURCE_ORGANISATION];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
