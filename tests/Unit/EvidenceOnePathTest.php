<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Track EV-A, regression test 12 (7 Dec 2026): ONE PATH. A source scan, so the next shortcut somebody adds fails here instead of in a person's record.
 *
 *   - only RatingWriter writes `competency_kasba_rating` (the audit's grep: no other insert or update in app/);
 *   - only EvidenceRules chooses the level an assessment or a task may write: QuizScoringService no longer turns a score into a competency-wide level itself;
 *   - only CourseCertificateIssuer writes `lms_certificates` for a first issue (the re-issue of an existing certificate is the one other writer and is named);
 *   - nothing mints a `G2G-` certificate number any more.
 */
class EvidenceOnePathTest extends TestCase
{
    private const WRITE_VERBS = ['->insert(', '->insertGetId(', '->insertOrIgnore(', '->update(', '->upsert(', '->updateOrInsert(', '->delete(', '->truncate(', '->increment(', '->decrement('];

    /** @return array<string, string> relative path => contents, every PHP file under app/ */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 2) . '/app';
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }

    /**
     * Every statement in the file that starts at DB::table('<table>') (or a raw INSERT / UPDATE / DELETE on it) and writes.
     *
     * @return list<string>
     */
    private function writesTo(string $table, string $source): array
    {
        $writes = [];

        if (preg_match_all('/(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?' . preg_quote($table, '/') . '\b/i', $source, $m)) {
            $writes = array_merge($writes, $m[0]);
        }

        $offset = 0;
        $needle = "table('" . $table;
        while (($at = strpos($source, $needle, $offset)) !== false) {
            $end = strpos($source, ';', $at);
            $statement = substr($source, $at, ($end === false ? strlen($source) : $end) - $at);
            foreach (self::WRITE_VERBS as $verb) {
                if (str_contains($statement, $verb)) {
                    $writes[] = trim(preg_replace('/\s+/', ' ', substr($statement, 0, 120)));
                    break;
                }
            }
            $offset = $at + strlen($needle);
        }

        return $writes;
    }

    public function test_only_the_rating_writer_writes_a_competency_rating(): void
    {
        $offenders = [];
        foreach ($this->appFiles() as $path => $source) {
            if ($path === 'Services/Competency/RatingWriter.php') {
                continue;
            }
            foreach ($this->writesTo('competency_kasba_rating', $source) as $statement) {
                $offenders[] = $path . ' :: ' . $statement;
            }
        }

        $this->assertSame([], $offenders, 'competency_kasba_rating must be written by RatingWriter only');
    }

    public function test_the_quiz_no_longer_chooses_a_level_from_the_score_and_the_rules_class_does(): void
    {
        $files = $this->appFiles();
        $quiz = $files['Services/Lms/QuizScoringService.php'];

        $this->assertStringContainsString('EvidenceRules::forAssessment(', $quiz);
        // the competency-wide level used to be `$rating = $this->assessments->ratingFor($percent)`; only the per-item breakdown still reads a band, and is capped by the decided level
        $this->assertSame(2, substr_count($quiz, '->ratingFor('), 'the score band is read in two places only: the per-item breakdown and the course effectiveness statistic');
        // each read now names the organisation, so the band is the organisation's own (Master Setup > Capability scale and scoring)
        $this->assertStringContainsString("'rating' => \$this->assessments->ratingFor(\$percent, \$tenant)", $quiz, 'the per-item breakdown');
        $this->assertStringContainsString('ratingFor($mean, (int) $subInstituteId)', $quiz, 'the course effectiveness statistic, which is not a level of any person');
        $this->assertStringContainsString("EvidenceRules::cap((int) \$rawTarget", $quiz, 'the evidence cap is applied to quiz bands');

        // nobody else calls the writer for a quiz or a task result: exactly two files do, each only through RatingWriter and only with the level EvidenceRules decided -
        // QuizScoringService for a passed assessment (EvidenceRules::forAssessment) and TaskEvidenceRecorder for verified tasks (EvidenceRules::forTask, Track EV-C)
        $callers = [];
        foreach ($files as $path => $source) {
            if (str_contains($source, "'source' => self::RATING_SOURCE") || str_contains($source, "'source' => 'lms_quiz'") || str_contains($source, "'source' => 'task_verified'")) {
                $callers[] = $path;
            }
        }
        sort($callers);
        $this->assertSame(['Services/Competency/TaskEvidenceRecorder.php', 'Services/Lms/QuizScoringService.php'], $callers);

        // the task side picks no level of its own: the rating it writes is the decision's level and the writer is the rating writer
        $tasks = $files['Services/Competency/TaskEvidenceRecorder.php'];
        $this->assertStringContainsString('EvidenceRules::forTask(', $tasks);
        $this->assertStringContainsString("'rating' => \$decision['level']", $tasks);
        $this->assertStringContainsString('->writeCompetency(', $tasks);
        $this->assertSame(0, count($this->writesTo('competency_kasba_rating', $tasks)), 'the recorder never writes the rating table itself');
    }

    public function test_certificates_have_one_door_and_the_g2g_number_is_gone(): void
    {
        $inserts = [];
        foreach ($this->appFiles() as $path => $source) {
            if ($path === 'Services/Lms/CourseCertificateIssuer.php') {
                continue;
            }
            foreach ($this->writesTo('lms_certificates', $source) as $statement) {
                if (str_contains($statement, '->insert')) {
                    $inserts[] = $path . ' :: ' . $statement;
                }
            }
            $this->assertStringNotContainsString("'G2G-%d-%d'", $source, $path . ' still derives a G2G- certificate number');
        }

        // the first issue of a certificate is nobody's but CourseCertificateIssuer's; the RE-ISSUE of an existing certificate (it supersedes the old row) is the one other insert, and it is named
        $this->assertCount(1, $inserts, implode("
", $inserts));
        $this->assertStringStartsWith("Http/Controllers/Api/LmsLearningController.php :: table('lms_certificates')->insertGetId", $inserts[0]);
    }
}
