<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * X1: ONE SCOPE. A source scan, so the next reader of `competency_kasba_rating` that forgets the rule fails here instead of counting somebody's test rating.
 *
 * "Reads the table" = the table name appears in a STRING of the code (comments are stripped first), as DB::table('competency_kasba_rating ...'), a join or a raw sub-select. Every such
 * file must use App\Support\Competency\UsableRatings at least as many times as it names the table, so a SECOND query added to a file that already has one is caught too. The few files
 * that name the table without reading it for a number are listed with the reason; the list is part of the rule and a new entry needs a reason.
 */
class TestRatingsOnePathTest extends TestCase
{
    /** file (under app/) => why it may name the table without UsableRatings */
    private const NOT_A_READER = [
        // the one writer: it writes the table, reads its own current row for the decision (mark-aware, tested in TestRatingsWriterTest), and names the table in the entity type of its event
        'Services/Competency/RatingWriter.php' => 'the one writer',
        // it has to SEE the marked rows too (the "already marked" count, the before-image and the undo); the only count it makes of what counts uses the scope itself
        'Console/Commands/MarkTestRatingsCommand.php' => 'the marking command',
        // the scope itself names the table (its TABLE constant)
        'Support/Competency/UsableRatings.php' => 'the one rule',
        // L1-B's legacy skill migration: bookkeeping that must see EVERY row on file, marked or not (which rows were already migrated; "an item that holds a rating is never deleted" - a marked rating is
        // still on file). They write only through RatingWriter, which treats a marked row as no rating. The lead confirms this with L1-B (HANDOFF, OPEN QUESTIONS 2).
        'Services/Competency/LegacySkillRatings.php' => 'migration bookkeeping, writes through RatingWriter',
        'Services/Competency/LegacySkillWrappers.php' => 'migration bookkeeping: an item holding any rating on file is not removed',
        'Services/Competency/LegacySkillReconciler.php' => 'migration reconciliation: checks the map rows against the rows on file',
        // names of events and graph labels, not reads of the table
        'Services/Events/Neo4jProjector.php' => 'projects the event competency_kasba_rating.changed',
        'Services/Graph/GraphSchema.php' => 'graph schema map',
        'Services/Graph/GraphVocabulary.php' => 'graph vocabulary text',
    ];

    /**
     * Readers that DO count ratings and are in a file another track owns: the change is a REQUEST in TF-test-ratings/HANDOFF.md. Each entry is a hole, documented here so the scan can stay
     * green until the owner applies it, and the entry must be DELETED then (the second test fails when the file already uses the scope).
     */
    private const PENDING_REQUEST = [
        'Http/Controllers/Api/SkillDevelopmentController.php' => "REQUEST 1 (L1-B): progressFromRatings() reads the rating table as 'r' without the scope",
    ];

    /** @return array<string, string> relative path => the code of the file with comments removed */
    private function appCode(): array
    {
        $root = dirname(__DIR__, 2) . '/app';
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token)) {
                    if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    $code .= $token[1];
                } else {
                    $code .= $token;
                }
            }
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $code;
        }

        return $files;
    }

    /** How many times the code names the table (an event name such as 'competency_kasba_rating.changed' is not a read). */
    private function mentions(string $code): int
    {
        return preg_match_all('/competency_kasba_rating(?!\.changed)/', $code);
    }

    public function test_every_file_that_reads_the_rating_table_uses_the_one_scope_as_often_as_it_names_the_table(): void
    {
        $offenders = [];
        $readers = [];

        foreach ($this->appCode() as $path => $code) {
            $mentions = $this->mentions($code);
            if ($mentions === 0 || isset(self::NOT_A_READER[$path]) || isset(self::PENDING_REQUEST[$path])) {
                continue;
            }
            $readers[] = $path;
            $uses = substr_count($code, 'UsableRatings::scope(') + substr_count($code, 'UsableRatings::andSql(');
            if ($uses < $mentions) {
                $offenders[] = sprintf('%s names the table %d time(s) and uses UsableRatings %d time(s)', $path, $mentions, $uses);
            }
        }

        $this->assertSame([], $offenders, "a reader of competency_kasba_rating must hide a rating marked as test data:\n" . implode("\n", $offenders));
        // the scan found the readers we know of (a scan that finds nothing proves nothing)
        foreach (['Services/Competency/ProficiencyService.php', 'Services/Competency/EngineEvidence.php', 'Http/Controllers/Api/Competency/MyCapabilityController.php', 'Domain/AI/Examples/Sources/TalentSources.php'] as $known) {
            $this->assertContains($known, $readers);
        }
    }

    public function test_the_list_of_files_that_may_name_the_table_without_reading_it_is_still_true(): void
    {
        $code = $this->appCode();
        foreach (array_keys(self::NOT_A_READER) as $path) {
            $this->assertArrayHasKey($path, $code, $path . ' is in the list but no longer exists: remove it');
            $this->assertGreaterThan(0, $this->mentions($code[$path]) + preg_match_all('/competency_kasba_rating\.changed/', $code[$path]), $path . ' no longer names the table: remove it from the list');
        }
    }

    public function test_a_pending_request_is_deleted_from_the_list_the_day_the_owner_applies_it(): void
    {
        $code = $this->appCode();
        foreach (array_keys(self::PENDING_REQUEST) as $path) {
            $this->assertArrayHasKey($path, $code, $path . ' is in the pending list but no longer exists: remove it');
            $this->assertLessThan(
                $this->mentions($code[$path]),
                substr_count($code[$path], 'UsableRatings::scope(') + substr_count($code[$path], 'UsableRatings::andSql('),
                $path . ' now uses the scope: delete its entry from PENDING_REQUEST so the main scan covers it'
            );
        }
    }

    public function test_only_the_rating_writer_writes_the_mark(): void
    {
        $offenders = [];
        foreach ($this->appCode() as $path => $code) {
            if ($path === 'Services/Competency/RatingWriter.php') {
                continue;
            }
            if (preg_match("/is_test_data['\"]\\s*=>\\s*1|test_marked_at['\"]\\s*=>/", $code)) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'the marker columns are written by RatingWriter::markAsTestData only');
    }
}
