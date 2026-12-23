<?php

namespace App\Services\Competency;

use App\Domain\AI\Configuration\ModuleDeepSeekModel;
use App\Services\DeepSeekService;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Generates a competency assessment for one job role as a DRAFT test, grounded in the role's own KASBA items.
 *
 * This is the service form of `AiAssessmentController::generate()` (same guard, same prompt, same validation of the AI's
 * questions, same draft rows, same citation beside every question), written so an agent can call it without an HTTP
 * request. The controller is deliberately left as it was; its private helpers are copied here unchanged so the two can
 * be compared line for line, and the controller can later delegate to this class.
 *
 * Skills and knowledge come only from G2G's own tables: `jobrole_competency_map`, `competency_kasba_item`, `competency`
 * (through UsableCompetencies). Nothing is invented: a question that does not cite a real item of the role is dropped.
 * Nothing is published; the test stays a draft until a person publishes it.
 */
class AssessmentGenerator
{
    public const FORMATS = ['mcq', 'short_answer', 'coding'];

    public function __construct(private readonly ?DeepSeekService $deepSeek = null)
    {
    }

    /**
     * @param  array<int,string>  $formats
     * @return array{status:string, test_id:?int, message:string, items_available:int, questions_saved:int, questions_requested:int, questions_dropped:int, model:?string}
     */
    public function generate(int $sid, int $actor, int $jobroleId, array $formats = self::FORMATS, int $perItem = 1, array $opts = []): array
    {
        $formats = array_values(array_intersect($formats ?: self::FORMATS, self::FORMATS)) ?: self::FORMATS;
        $perItem = max(1, min(5, $perItem));

        $jobrole = DB::table('s_user_jobrole')->where('id', $jobroleId)->where('sub_institute_id', $sid)->first(['id', 'jobrole']);
        if (! $jobrole) {
            return $this->result('failed', null, 'Job role not found.');
        }

        // THE GUARD, applied before the model is told anything.
        $items = $this->scopedItems($sid, $jobroleId, 'jobrole', null, null);
        if ($items->isEmpty()) {
            return $this->result('failed', null, 'This job role has no competencies mapped to it, so there is nothing to assess.');
        }

        try {
            $generated = $this->ask($sid, $actor, (string) $jobrole->jobrole, $items, $formats, $perItem);
        } catch (Throwable $e) {
            return $this->result('failed', null, 'The assessment service did not return a usable result: ' . $e->getMessage(), $items->count());
        }

        $rows = $this->acceptable($generated, $items, $formats, (string) $jobrole->jobrole);
        if (! $rows) {
            return $this->result('failed', null, 'No question in the generated result referenced a real capability item, so nothing was saved.', $items->count(), 0, $items->count() * $perItem);
        }

        $testId = $this->storeDraft($sid, $jobroleId, (string) $jobrole->jobrole, $actor, $opts, $rows, 'jobrole', null, null, $items, $this->modelName());

        return $this->result('completed', $testId, 'Test generated as a draft. Publish it to make it visible to employees in this job role.', $items->count(), count($rows), $items->count() * $perItem);
    }

    /** The AI call, a method of its own so a test can replace it without a network. @return array<string,mixed> */
    protected function ask(int $sid, int $actor, string $jobrole, $items, array $formats, int $perItem): array
    {
        $ai = $this->deepSeek ?? app(DeepSeekService::class);
        if (! $ai->isConfigured()) {
            throw new \RuntimeException('AI assessment generation is not configured (DEEPSEEK_API_KEY is not set).');
        }

        return $ai->chatJson([
            ['role' => 'system', 'content' => 'You write workplace capability assessments. You return only valid JSON.'],
            ['role' => 'user', 'content' => $this->prompt($jobrole, $items, $formats, $perItem)],
        ], [
            'meter' => ['module' => 'assessment_ai', 'institute' => $sid, 'related_type' => 'assessment_generation', 'user_id' => $actor],
            'model' => app(ModuleDeepSeekModel::class)->modelFor('assessment_ai', $sid, ['talent_recruitment', 'capability_library']),
        ]);
    }

    protected function modelName(): ?string
    {
        return ($this->deepSeek ?? app(DeepSeekService::class))->model();
    }

    /** @return array<string,mixed> */
    private function result(string $status, ?int $testId, string $message, int $items = 0, int $saved = 0, int $requested = 0): array
    {
        return [
            'status' => $status, 'test_id' => $testId, 'message' => $message, 'items_available' => $items,
            'questions_saved' => $saved, 'questions_requested' => $requested, 'questions_dropped' => max(0, $requested - $saved),
            'model' => $status === 'completed' ? $this->modelName() : null,
        ];
    }

    private function prompt(string $jobrole, $items, array $formats, int $perItem): string
    {
        // "a and b" reads fine; "a and b and c" does not. Now that there are
        // three formats, join the list properly.
        $formatList = count($formats) > 1
            ? implode(', ', array_slice($formats, 0, -1)) . ' and ' . end($formats)
            : (string) reset($formats);
        $lines = $items->map(fn ($i) =>
            "- id={$i->id} | type={$i->kasba_type} | item={$i->item_label} | competency=" . ($i->competency_name ?? 'unnamed')
        )->implode("\n");

        return <<<TXT
        You are writing a workplace capability assessment for the job role "{$jobrole}".

        Write {$perItem} question(s) for EACH capability item listed below.
        Permitted formats: {$formatList}.

        RULES
        - Every question MUST carry the kasba_item_id of the item it assesses.
        - Use ONLY the ids listed. Do not invent an id.
        - mcq questions need "options" (3-5 strings) and "correct_option" (the exact option text).
        - short_answer questions need "model_answer" and no options.
        - coding questions state the task in "question_text", name the language, and put a
          description of what a correct solution does in "model_answer". No options.
        - Give every question a "max_score" reflecting how much work it is: a recall
          question is worth least, a coding task most. Whole numbers.
        - Assess the item, not general knowledge.

        ITEMS
        {$lines}

        Return JSON: {"questions":[{"kasba_item_id":123,"format":"mcq","question_text":"...","options":["..."],"correct_option":"...","model_answer":null,"max_score":1}]}
        TXT;
    }

    private function scopedItems(int $sid, int $jobroleId, string $scopeType, ?int $competencyId, ?int $kasbaItemId)
    {
        return UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency_kasba_item as k', 'k.competency_id', '=', 'm.competency_id')
                ->leftJoin('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $sid)->where('k.sub_institute_id', $sid)
                ->where('m.jobrole_id', $jobroleId)
                ->when($scopeType === 'competency', fn ($q) => $q->where('m.competency_id', $competencyId))
                ->when($scopeType === 'kasba_item', fn ($q) => $q->where('k.id', $kasbaItemId)),
            $sid,
            'm.competency_id'
        )->get(['k.id', 'k.kasba_type', 'k.item_label', 'k.competency_id', 'c.name as competency_name', 'm.required_proficiency']);
    }

    /**
     * STORE A TEST AS A DRAFT, with its questions, in one transaction. Used by generate() (model = the AI model) and author() (model = human-authored).
     *
     * A DEFAULT TITLE THAT SAYS WHAT THE TEST IS. Every generated test used to be called "Capability assessment - {role}", so a role with four tests
     * had four identically named tests and nobody could tell which was which. The scope is the distinguishing fact, so the scope is in the name.
     *
     * @param  array<int,array<string,mixed>>  $rows  the output of acceptable()
     */
    private function storeDraft(int $sid, int $jobroleId, string $jobroleName, int $actor, array $opts, array $rows, string $scopeType, ?int $competencyId, ?int $kasbaItemId, $items, string $model): int
    {
        $testId = 0;

        DB::transaction(function () use (&$testId, $sid, $jobroleId, $jobroleName, $actor, $opts, $rows, $scopeType, $competencyId, $kasbaItemId, $items, $model) {
            $scopeLabel = match ($scopeType) {
                'competency' => $items->first()->competency_name ?? 'competency',
                'kasba_item' => $items->first()->item_label ?? 'item',
                default      => $jobroleName,
            };

            $testId = (int) DB::table('competency_assessment_test')->insertGetId([
                'sub_institute_id' => $sid,
                'jobrole_id'       => $jobroleId,
                'scope_type'       => $scopeType,
                'competency_id'    => $scopeType === 'competency' ? $competencyId : null,
                'kasba_item_id'    => $scopeType === 'kasba_item' ? $kasbaItemId : null,
                'title'            => ($opts['title'] ?? null) ?: ('Capability assessment — ' . $scopeLabel),
                'time_limit_minutes' => isset($opts['time_limit_minutes']) ? (int) $opts['time_limit_minutes'] : null,
                // NULL, not 50: a test with no threshold set reports a score and
                // makes no pass/fail claim, rather than inventing one.
                'pass_percent'     => isset($opts['pass_percent']) ? $opts['pass_percent'] : null,
                'is_open'          => ! empty($opts['is_open']) ? 1 : 0,
                'model'            => $model,
                'status'           => 'draft',
                'generated_by'     => $actor,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            foreach ($rows as $i => $r) {
                DB::table('competency_assessment_question')->insert([
                    'sub_institute_id' => $sid,
                    'test_id'          => $testId,
                    'kasba_item_id'    => $r['kasba_item_id'],
                    'cited_item_label'           => $r['cited_item_label'],
                    'cited_kasba_type'           => $r['cited_kasba_type'],
                    'cited_competency_id'        => $r['cited_competency_id'],
                    'cited_competency_name'      => $r['cited_competency_name'],
                    'cited_jobrole'              => $r['cited_jobrole'],
                    'cited_required_proficiency' => $r['cited_required_proficiency'],
                    'format'           => $r['format'],
                    'question_text'    => $r['question_text'],
                    'options'          => $r['options'] !== null ? json_encode($r['options']) : null,
                    'correct_option'   => $r['correct_option'],
                    'model_answer'     => $r['model_answer'],
                    // The model's weighting, not a flat 1. A coding task and a
                    // true/false are not worth the same mark, and a flat 1 made
                    // every question equal in the attempt total and in the
                    // per-item percent that proposes a rating.
                    'max_score'        => $r['max_score'] ?? 1,
                    'sort_order'       => $i,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        });

        return $testId;
    }

    /**
     * KEEP ONLY QUESTIONS THAT NAME A REAL ITEM IN THIS JOB ROLE.
     *
     * This is where a plausible answer is separated from a true one. An LLM that
     * invents an id produces a question that reads perfectly and assesses
     * nothing; it is dropped here and counted, never stored.
     */
    private function acceptable($generated, $items, array $formats, string $jobroleName): array
    {
        // KEYED, not just flipped: the item itself is needed to write the
        // CITATION beside the question. A live id says what it points at now;
        // the citation says what was asked.
        $byId = $items->keyBy(fn ($i) => (int) $i->id);
        $valid = $items->pluck('id')->map('intval')->flip();
        $out = [];

        foreach ((array) ($generated['questions'] ?? []) as $q) {
            $id = (int) ($q['kasba_item_id'] ?? 0);
            $fmt = (string) ($q['format'] ?? '');
            $text = trim((string) ($q['question_text'] ?? ''));

            if (!$valid->has($id) || !in_array($fmt, $formats, true) || $text === '') {
                continue;
            }

            $options = is_array($q['options'] ?? null) ? array_values($q['options']) : null;
            $correct = isset($q['correct_option']) ? (string) $q['correct_option'] : null;

            // An MCQ whose correct_option is not among its own options is not a
            // question, it is a broken one. Dropped rather than stored unscorable.
            if ($fmt === 'mcq' && (!$options || $correct === null || !in_array($correct, $options, true))) {
                continue;
            }

            /*
             * AN OPTION LONGER THAN THE COLUMN IS A QUESTION NOBODY CAN ANSWER.
             *
             * `selected_option` carries the option's full text and
             * scoreMultipleChoice() compares it EXACTLY against `correct_option`;
             * both columns are VARCHAR(255). Live is not in strict mode, so an
             * over-length option is truncated on the way in without an error, and
             * the learner's differently-truncated answer then never matches -
             * marking that question wrong for everybody, silently.
             *
             * RecruitmentAssessmentGenerator has guarded exactly this since it
             * was written and explains the reasoning at length; this generator
             * never did, so it could store questions its own submit endpoint
             * would refuse. Same constant, so the two cannot drift.
             */
            if ($fmt === 'mcq') {
                $longest = max(array_map('mb_strlen', array_merge($options, [$correct])));

                if ($longest > RecruitmentAssessmentGenerator::MAX_OPTION_CHARS) {
                    continue;
                }
            }

            $src = $byId->get($id);

            $out[] = [
                'kasba_item_id' => $id,
                // THE CITATION, taken at generation time and never recomputed.
                'cited_item_label'           => $src->item_label ?? null,
                'cited_kasba_type'           => $src->kasba_type ?? null,
                'cited_competency_id'        => isset($src->competency_id) ? (int) $src->competency_id : null,
                'cited_competency_name'      => $src->competency_name ?? null,
                'cited_jobrole'              => $jobroleName,
                'cited_required_proficiency' => $src->required_proficiency ?? null,
                'format'        => $fmt,
                'question_text' => $text,
                'options'       => $fmt === 'mcq' ? $options : null,
                'correct_option' => $fmt === 'mcq' ? $correct : null,
                /*
                 * `coding` keeps a model answer too - it is the description of
                 * what a good solution does, which is what the marking prompt
                 * shows the model as "WHAT A GOOD SOLUTION DOES".
                 *
                 * This used to name short_answer alone, so a coding question was
                 * stored with options, correct_option AND model_answer all null:
                 * unscorable by MCQ, unmarkable by the model for want of a
                 * reference, and nothing errored. It would simply have sat
                 * awaiting review forever.
                 */
                'model_answer'  => $fmt === 'mcq' ? null : (string) ($q['model_answer'] ?? ''),
                /*
                 * The model's own weighting for this question, so a coding task
                 * is not worth the same single mark as a true/false. Clamped to a
                 * sane band; the caller checks the total separately.
                 */
                'max_score'     => max(1, min(100, (int) ($q['max_score'] ?? 1))),
            ];
        }

        return $out;
    }
}
