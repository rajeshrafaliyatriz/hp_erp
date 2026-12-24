<?php

namespace Tests\Unit\Competency;

use App\Services\Competency\ProficiencyWords;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of the five WORDS of a capability level (Master Setup slice 2 of the Capability scale, D18 and D33), on the table the Levels screen keeps them in.
 *
 * The organisations: 10 (the one under test) and 11 (another one, whose words must never be read for 10). The table is the real one (`s_proficiency_levels`, its columns from the
 * migration, no foreign keys): the rows with no skill are the organisation's scale, the level number is the text in `proficiency_type`, the word is `type_description`.
 */
class ProficiencyWordsTest extends TestCase
{
    private const T = 10;

    private const OTHER = 11;

    /** The table exists on every host that has the Levels screen; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('type_description')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    /**
     * One row of the organisation's own scale (no skill): the level as text, "Level N", the word. Pass `deleted_at`, `skill_id` or another column in `$over`.
     *
     * @param  array<string, mixed>  $over
     */
    private function row(?int $tenant, int|string $level, ?string $word, array $over = []): int
    {
        return (int) DB::table('s_proficiency_levels')->insertGetId($over + [
            'skill_id' => null,
            'proficiency_level' => 'Level ' . $level,
            'proficiency_type' => (string) $level,
            'type_description' => $word,
            'sub_institute_id' => $tenant,
        ]);
    }

    /** The five rows an organisation has on dev: the five default words, then the hidden sixth. */
    private function theDefaultScale(int $tenant): void
    {
        foreach ([1 => 'Awareness', 2 => 'Working Knowledge', 3 => 'Applied Expertise', 4 => 'Advanced Practice', 5 => 'Strategic Leadership', 6 => 'Ecosystem Influence'] as $level => $word) {
            $this->row($tenant, $level, $word);
        }
    }

    // ── the default set ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_default_set_is_the_five_words_of_the_levels_screen_word_for_word(): void
    {
        // D33: until an organisation rewords a level, EVERY screen shows this one set. The front end holds the same five (`lib/competency/proficiency-scale.ts`) and pins them too.
        $this->assertSame([1 => 'Awareness', 2 => 'Working Knowledge', 3 => 'Applied Expertise', 4 => 'Advanced Practice', 5 => 'Strategic Leadership'], ProficiencyWords::DEFAULTS);
        $this->assertSame([1, 2, 3, 4, 5], ProficiencyWords::LEVELS);
        $this->assertSame(['words' => ProficiencyWords::DEFAULTS, 'own' => [], 'source' => 'default'], ProficiencyWords::defaults());
    }

    public function test_an_organisation_with_no_row_has_the_default_set_and_says_so(): void
    {
        $this->table();

        $answer = (new ProficiencyWords())->for(self::T);

        $this->assertSame(ProficiencyWords::DEFAULTS, $answer['words']);
        $this->assertSame([], $answer['own']);
        $this->assertSame('default', $answer['source']);
    }

    public function test_the_default_words_an_organisation_stored_are_its_own_words_all_the_same(): void
    {
        $this->table();
        $this->theDefaultScale(self::T);

        $answer = (new ProficiencyWords())->for(self::T);

        $this->assertSame(ProficiencyWords::DEFAULTS, $answer['words']);
        $this->assertSame([1, 2, 3, 4, 5], $answer['own'], 'the hidden sixth is not a level of the scale');
        $this->assertSame('organisation', $answer['source']);
    }

    // ── an organisation's own words ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_words_an_organisation_gave_its_five_levels_are_read(): void
    {
        $this->table();
        foreach ([1 => 'Novice', 2 => 'Apprentice', 3 => 'Practitioner', 4 => 'Senior', 5 => 'Principal'] as $level => $word) {
            $this->row(self::T, $level, $word);
        }
        $words = new ProficiencyWords();

        $this->assertSame([1 => 'Novice', 2 => 'Apprentice', 3 => 'Practitioner', 4 => 'Senior', 5 => 'Principal'], $words->words(self::T));
        $this->assertSame([1, 2, 3, 4, 5], $words->for(self::T)['own']);
        $this->assertSame('Principal', $words->word(self::T, 5));
    }

    public function test_reword_level_3_only_and_the_other_four_keep_the_default_word(): void
    {
        $this->table();
        $this->row(self::T, 3, 'Practitioner');

        $answer = (new ProficiencyWords())->for(self::T);

        $this->assertSame([1 => 'Awareness', 2 => 'Working Knowledge', 3 => 'Practitioner', 4 => 'Advanced Practice', 5 => 'Strategic Leadership'], $answer['words']);
        $this->assertSame([3], $answer['own']);
        $this->assertSame('organisation', $answer['source']);
    }

    public function test_the_answer_is_always_the_five_levels_in_order_whatever_rows_there_are(): void
    {
        $this->table();
        $this->row(self::T, 5, 'Principal');
        $this->row(self::T, 1, 'Novice');   // a row stored out of order
        $this->row(self::T, 6, 'Ecosystem Influence');
        $this->row(self::T, 'Autonomy', 'Not a level number');
        $this->row(self::T, 0, 'Level zero');

        $this->assertSame([1, 2, 3, 4, 5], array_keys((new ProficiencyWords())->words(self::T)), 'five keys, the sixth row and the rows that are not a level number are not levels of the scale');
        $this->assertSame([1 => 'Novice', 2 => 'Working Knowledge', 3 => 'Applied Expertise', 4 => 'Advanced Practice', 5 => 'Principal'], (new ProficiencyWords())->words(self::T));
    }

    public function test_a_removed_row_is_ignored_and_a_live_row_of_the_same_level_is_used(): void
    {
        $this->table();
        $this->row(self::T, 4, 'Gone', ['deleted_at' => '2026-12-01 10:00:00']);
        $this->assertSame('Advanced Practice', (new ProficiencyWords())->word(self::T, 4), 'only a removed row: the default word');

        $this->row(self::T, 4, 'Senior');
        $this->assertSame('Senior', (new ProficiencyWords())->word(self::T, 4), 'the live row is the word, the removed one never is');
    }

    /** @return array<string, array{0: ?string}> */
    public static function wordsThatAreNoWord(): array
    {
        return [
            'nothing stored' => [null],
            'empty' => [''],
            'spaces only' => ['     '],
            'a tab and a line break' => ["\t\n"],
            'a no-break space' => ["\u{00A0}\u{00A0}"],
            'bytes that are not text' => ["Strat\xFFegic"],
        ];
    }

    #[DataProvider('wordsThatAreNoWord')]
    public function test_an_empty_or_blank_word_has_the_default_word_of_that_level(?string $stored): void
    {
        $this->table();
        $this->row(self::T, 2, $stored);
        $this->row(self::T, 4, 'Senior');

        $answer = (new ProficiencyWords())->for(self::T);

        $this->assertSame('Working Knowledge', $answer['words'][2], 'never an empty word, never the blank');
        $this->assertSame('Senior', $answer['words'][4], 'and the next level is not affected');
        $this->assertSame([4], $answer['own'], 'a blank word is not the organisation\'s own word');
    }

    public function test_outer_spaces_are_tidied_when_the_word_is_read_and_what_is_stored_is_left_alone(): void
    {
        $this->table();
        $id = $this->row(self::T, 3, "  Practitioner \n");
        $this->row(self::T, 5, "\u{00A0}Principal\u{00A0}");

        $words = (new ProficiencyWords())->words(self::T);

        $this->assertSame('Practitioner', $words[3]);
        $this->assertSame('Principal', $words[5], 'a no-break space is a space too, as the Levels screen trims');
        $this->assertSame("  Practitioner \n", DB::table('s_proficiency_levels')->where('id', $id)->value('type_description'), 'nothing is written back');
    }

    public function test_spaces_inside_a_word_are_the_organisations_own(): void
    {
        $this->table();
        $this->row(self::T, 2, 'Working   Knowledge  Plus');

        $this->assertSame('Working   Knowledge  Plus', (new ProficiencyWords())->word(self::T, 2));
    }

    // ── whose rows ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_words_never_leak_in_either_direction(): void
    {
        $this->table();
        $this->row(self::OTHER, 5, 'Grand Master');
        $this->row(self::OTHER, 1, 'Newcomer');
        $this->row(self::T, 5, 'Principal');

        $words = new ProficiencyWords();

        $this->assertSame('Principal', $words->word(self::T, 5));
        $this->assertSame('Awareness', $words->word(self::T, 1), 'organisation 10 did not reword level 1, organisation 11 did');
        $this->assertSame('Grand Master', $words->word(self::OTHER, 5));
        $this->assertSame('Newcomer', $words->word(self::OTHER, 1));
        $this->assertSame(ProficiencyWords::DEFAULTS, $words->words(12), 'an organisation that has nothing');
    }

    public function test_the_platforms_rows_with_no_organisation_are_not_used_because_the_levels_screen_does_not_show_them(): void
    {
        $this->table();
        $this->row(null, 3, 'Platform wording');
        $this->row(null, 5, 'Platform top');

        $this->assertSame(ProficiencyWords::DEFAULTS, (new ProficiencyWords())->words(self::T));
    }

    public function test_a_row_that_belongs_to_a_skill_is_not_a_level_of_the_scale(): void
    {
        $this->table();
        // an organisation whose only rows are skill levels: the Levels screen falls back to "any row of the organisation" for it, and the words must NOT
        $this->row(self::T, 3, 'Autonomy', ['skill_id' => 41]);
        $this->row(self::T, 5, 'Influence', ['skill_id' => 41]);

        $this->assertSame(ProficiencyWords::DEFAULTS, (new ProficiencyWords())->words(self::T));

        // and beside a real scale a skill row does not take a level's place, whatever its id
        $this->row(self::T, 3, 'Practitioner');
        $this->row(self::T, 3, 'Skill word', ['skill_id' => 42]);
        $this->assertSame('Practitioner', (new ProficiencyWords())->word(self::T, 3));
    }

    public function test_when_a_level_has_two_rows_the_first_one_is_its_word_as_on_the_levels_screen(): void
    {
        $this->table();
        $this->row(self::T, 3, 'First');
        $this->row(self::T, 3, 'Second');
        // the Levels screen takes the first row of a level, even when that row has no word: the default shows, the second row is not tried
        $this->row(self::T, 4, '   ');
        $this->row(self::T, 4, 'Never shown');

        $words = (new ProficiencyWords())->words(self::T);

        $this->assertSame('First', $words[3]);
        $this->assertSame('Advanced Practice', $words[4]);
    }

    public function test_a_level_number_is_read_the_way_the_levels_screen_reads_it(): void
    {
        $this->table();
        $this->row(self::T, ' 2', 'Spaced number');
        $this->row(self::T, '3.0', 'Decimal number');
        $this->row(self::T, '4 ', 'Trailing space');

        $words = (new ProficiencyWords())->words(self::T);

        $this->assertSame(['Spaced number', 'Decimal number', 'Trailing space'], [$words[2], $words[3], $words[4]], 'the Studio takes (int) of the text, so does the reader');
    }

    // ── asking ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_word_and_a_number_that_is_not_one_of_the_five_levels(): void
    {
        $this->table();
        $this->row(self::T, 4, 'Senior');
        $words = new ProficiencyWords();

        $this->assertSame('Senior', $words->word(self::T, 4));
        $this->assertSame('Awareness', $words->word(self::T, 1));
        $this->assertSame('Level 6', $words->word(self::T, 6), 'there is no sixth level: its number is all there is');
        $this->assertSame('Level 0', $words->word(self::T, 0));
    }

    public function test_no_organisation_means_the_defaults_without_asking_the_database(): void
    {
        DB::enableQueryLog();
        $words = new ProficiencyWords();

        $this->assertSame(ProficiencyWords::DEFAULTS, $words->words(0));
        $this->assertSame(ProficiencyWords::DEFAULTS, $words->words(-3));
        $this->assertSame('default', $words->for(0)['source']);
        $this->assertSame([], DB::getQueryLog(), 'no table was asked, so none had to exist');
    }

    public function test_one_object_asks_once_per_organisation_and_forget_asks_again(): void
    {
        $this->table();
        $this->row(self::T, 5, 'Principal');
        $words = new ProficiencyWords();

        DB::enableQueryLog();
        $words->words(self::T);
        $words->word(self::T, 3);
        $words->for(self::T);
        $this->assertCount(1, DB::getQueryLog(), 'a loop that words a hundred rows asks the table once');

        $words->word(self::OTHER, 5);
        $this->assertCount(2, DB::getQueryLog(), 'another organisation is another question');

        // a change is not seen by the object that already asked ...
        DB::table('s_proficiency_levels')->where('sub_institute_id', self::T)->update(['type_description' => 'Chief']);
        $this->assertSame('Principal', $words->word(self::T, 5));
        // ... until it is told to forget, and a new object (every request makes one) never has the old answer
        $words->forget();
        $this->assertSame('Chief', $words->word(self::T, 5));
        $this->assertSame('Chief', (new ProficiencyWords())->word(self::T, 5));
    }

    public function test_a_host_without_the_table_gets_the_defaults_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $answer = (new ProficiencyWords())->for(self::T);

        $this->assertSame(ProficiencyWords::defaults(), $answer);
    }

    public function test_a_database_error_that_is_not_a_missing_table_is_not_hidden(): void
    {
        // the table is there and the database refuses the question (sqlite reads a column it does not have as a piece of text, so the refusal is made here): that is a real error,
        // not "nothing reworded", and it must reach the caller
        $this->table();
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 's_proficiency_levels')) {
                throw new QueryException('sqlite', $query, [], new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('database is locked');
        (new ProficiencyWords())->words(self::T);
    }

    // ── the small checker ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function tidyCases(): array
    {
        return [
            'plain' => ['Applied Expertise', 'Applied Expertise'],
            'outer spaces' => ["  Applied Expertise\t", 'Applied Expertise'],
            'a line break' => ["\nApplied Expertise\r\n", 'Applied Expertise'],
            'a no-break space' => ["\u{00A0}Applied Expertise\u{00A0}", 'Applied Expertise'],
            'inner spaces are kept' => ['Applied  Expertise', 'Applied  Expertise'],
            'letters that are not a to z' => ['  કુશળ  ', 'કુશળ'],
            'nothing' => [null, ''],
            'a number is not a word' => [3, ''],
            'a list' => [['x'], ''],
            'a bool' => [true, ''],
            'empty' => ['', ''],
            'only spaces' => ['   ', ''],
            'bytes that are not text' => ["Strat\xFFegic", ''],
        ];
    }

    #[DataProvider('tidyCases')]
    public function test_a_word_is_tidied_only_at_its_outer_edge_and_anything_that_is_no_text_is_no_word(mixed $given, string $expected): void
    {
        $this->assertSame($expected, ProficiencyWords::tidy($given));
    }
}
