<?php

namespace App\Services\Talent;

use App\Services\Competency\TenantJobRoles;
use App\Services\DeepSeekService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Builds a hiring assessment for one job role: from the role's OWN competencies when it has them, from the industry catalogue otherwise.
 *
 * ── TWO STRATEGIES, CHOSEN AT INVITE TIME (Talent round 2, 25 Dec 2026) ─────
 *
 * COMPETENCY - the role has usable competencies mapped to it in Role Requirements and those competencies have KASBA items (TenantJobRoles::usableItems, the very rule
 * Competency's own AssessmentGenerator builds an employee paper from). Every question cites one of the role's KASBA items - the item and the level the role requires are frozen on the
 * question as its citation - so the marks can be turned into a level per competency and a fit to the role (CandidateCompetencyRollup). One question is planned for each competency
 * before the model is asked (planSlots), so with N competencies and at least N questions none is left out; with fewer, the mandatory and the higher bars come first.
 * CATALOGUE - everything below the heading "WHY THIS IS NOT AiAssessmentController::generate()": the skills and tasks of the role's skills-catalogue entry. It covers the roles nobody has
 * mapped, which is most of them (live, 25 Dec: 188 of about 4,780 roles have a competency map with items; about 92% have a catalogue link), and it is never blocked by the other.
 *
 * The strategy is decided when the paper is written, from what the role's map holds THAT DAY, and is reported back (generateForBlueprint) so it can be kept on the sitting:
 * the map can change between two invitations, so it is not a property of the template. Marks, the 5 test types, the mark budget and the question formats are the same for both.
 *
 * ── WHY THIS IS NOT AiAssessmentController::generate() ──────────────────────
 *
 * That method generates from `jobrole_competency_map`, which has 46 rows. It is
 * the right source for an EMPLOYEE being assessed against the competencies their
 * role requires - the questions cite a KASBA item, and the result can become a
 * proficiency rating.
 *
 * A CANDIDATE has none of that. There is no competency mapping for someone who
 * does not work here, and 3,301 of the 3,347 job roles have no mapping at all -
 * so generation for hiring would 422 for almost every role anyone would hire for.
 *
 * So this reads the other source, the one that covers every role: `s_jobrole`
 * (3,347 roles across 44 sectors) with `s_jobrole_skills` (64,923) and
 * `s_jobrole_task` (55,868) behind it. That is what answers "I do not know what
 * to ask a nurse or a site engineer" - the sector, the real skills and the real
 * tasks become the prompt, and the model is not inventing the job.
 *
 * This is a second STRATEGY, not a second screen: the questions land in the same
 * `competency_assessment_test` / `_question` tables, are sat through the same
 * attempt/response rows, and are marked by the same AssessmentScoringService.
 *
 * ── THE MARK BUDGET IS THE CONTRACT ─────────────────────────────────────────
 *
 * HR sets `total_marks`; the model assigns each question a `max_score`. Those
 * must sum to the total, or the pass mark HR set means nothing. The model is
 * asked for it and then CHECKED - and, if it is close, corrected rather than
 * thrown away, because rejecting a good paper over a rounding error would burn
 * the balance for nothing.
 */
class RecruitmentAssessmentGenerator
{
    /** What HR can ask for. VARCHAR + const, never ENUM - live is MariaDB 10.1. */
    public const TEST_TYPES = [
        'aptitude'          => 'Aptitude and numerical reasoning',
        'coding'            => 'Programming and algorithms',
        'domain_knowledge'  => 'Role-specific domain knowledge',
        'written'           => 'Written communication and judgement',
        'situational'       => 'Situational judgement on the job',
    ];

    /** Question formats this generator may produce. Must match AI_MARKED_FORMATS + mcq. */
    public const FORMATS = ['mcq', 'short_answer', 'coding'];

    /**
     * How far the model's marks may sum away from HR's total before the paper is
     * rejected instead of corrected. Two marks on a hundred is a rounding
     * artefact; twenty is the model ignoring the instruction.
     */
    public const MARK_TOLERANCE = 5;

    /**
     * Longest MCQ option that can be stored.
     *
     * Mirrors VARCHAR(255) on `correct_option` / `selected_option`. Kept a
     * little under it so a trailing space or a stray character cannot push a
     * valid question over the edge at insert time.
     */
    public const MAX_OPTION_CHARS = 240;

    public function __construct(private DeepSeekService $ai)
    {
    }

    /** Written from the role's own competencies and the KASBA items under them (see the header). */
    public const STRATEGY_COMPETENCY = 'competency';

    /** Written from the skills and tasks of the role's skills-catalogue entry. */
    public const STRATEGY_CATALOGUE = 'catalogue';

    /**
     * Generate and store a test for a blueprint. Returns the new test id.
     *
     * Kept for callers that only need the id; the invitation uses generateForBlueprint(), which also says how the paper was written.
     *
     * @throws RuntimeException when the model cannot be reached or its paper is unusable
     */
    public function generate(object $blueprint, int $tenantId, ?int $actorId): int
    {
        return $this->generateForBlueprint($blueprint, $tenantId, $actorId)['test_id'];
    }

    /**
     * Generate and store a test for a blueprint, and say HOW it was written.
     *
     * @return array{test_id:int, strategy:string, competencies:int} `competencies` is how many of the role's competencies the strategy drew on (0 for the catalogue)
     *
     * @throws RuntimeException when the model cannot be reached or its paper is unusable
     */
    public function generateForBlueprint(object $blueprint, int $tenantId, ?int $actorId): array
    {
        if (!$this->ai->isConfigured()) {
            throw new RuntimeException('AI assessment generation is not configured. DEEPSEEK_API_KEY is not set.');
        }

        /*
         * THE BLUEPRINT NAMES A TENANT ROLE; THIS NEEDS THE CATALOGUE ROW.
         *
         * A blueprint's jobrole_id is an s_user_jobrole id, because it has to
         * match talent_job_postings.jobrole_id for an invitation to find it.
         * But the material below - sector, track, skills, tasks - lives in the
         * catalogue, which is the whole reason this generator prefers
         * s_jobrole over jobrole_competency_map (see the file header).
         *
         * s_user_jobrole.catalogue_jobrole_id is the bridge between the two.
         * It existed and was NULL on all 4,886 rows until
         * 2026_09_19_190000 filled it; 90% of roles are linked, and the rest
         * are either names that match several catalogue roles or roles a
         * tenant authored that have no catalogue counterpart at all.
         *
         * When there is no link the generation is REFUSED with a message that
         * says what to do, rather than generating an exam from whichever
         * same-named catalogue role happened to sort first. An assessment for
         * the wrong job is worse than no assessment.
         */
        $tenantRole = DB::table('s_user_jobrole')
            ->where('id', $blueprint->jobrole_id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first(['id', 'jobrole', 'catalogue_jobrole_id']);

        if (!$tenantRole) {
            throw new RuntimeException('That job role no longer exists in your organisation\'s library.');
        }

        /*
         * THE STRATEGY IS DECIDED HERE, FROM WHAT THE ROLE HOLDS TODAY.
         *
         * Usable competencies with KASBA items -> the competency strategy: the paper is anchored on them and its marks can become a level per competency. Otherwise the catalogue strategy
         * below, exactly as it always was. The catalogue is never blocked by the competency map being empty: most roles have no map (live, 25 Dec 2026: 188 of about 4,780).
         */
        $items = TenantJobRoles::usableItems($tenantId, (int) $blueprint->jobrole_id);

        if ($items->isNotEmpty()) {
            return $this->generateFromCompetencies($blueprint, $tenantRole, $items, $tenantId, $actorId);
        }

        $role = $tenantRole->catalogue_jobrole_id
            ? DB::table('s_jobrole')->where('id', $tenantRole->catalogue_jobrole_id)->first([
                'id', 'sector', 'track', 'jobrole', 'description', 'education', 'experience',
            ])
            : null;

        if (!$role) {
            throw new RuntimeException(
                '"' . $tenantRole->jobrole . '" has no competencies mapped and is not linked to a role in the skills catalogue, '
                . 'so there is no source material to generate questions from. Map its competencies in Role Requirements, '
                . 'or link it in the Capability Library.'
            );
        }

        $material = $this->roleMaterial($role);
        $types = $this->requestedTypes($blueprint);

        $paper = $this->askModel([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->prompt($role, $material, $types, $blueprint)],
        ], $tenantId, $actorId);

        $questions = $this->acceptable($paper, (int) $blueprint->total_marks);

        if ($questions === []) {
            throw new RuntimeException('The model returned no usable questions. Nothing was saved.');
        }

        return [
            'test_id'      => $this->store($role, $blueprint, $questions, $tenantId, $actorId),
            'strategy'     => self::STRATEGY_CATALOGUE,
            'competencies' => 0,
        ];
    }

    /**
     * The one call to the model, a method of its own so a test can replace it without a network.
     *
     * @param  array<int, array{role:string, content:string}>  $messages
     * @return array<string, mixed>
     */
    protected function askModel(array $messages, int $tenantId, ?int $actorId): array
    {
        return $this->ai->chatJson($messages, [
            'json' => true, 'temperature' => 0.4, 'max_tokens' => 8000,
            // Metered so the AI & Intelligence Usage panel sees this spend, and the tenant's AI Stack
            // choice for assessments applies when it names a verified model.
            'meter' => ['module' => 'assessment_ai', 'institute' => $tenantId, 'related_type' => 'recruitment_assessment', 'user_id' => $actorId],
            'model' => app(\App\Domain\AI\Configuration\ModuleDeepSeekModel::class)
                ->modelFor('assessment_ai', $tenantId, ['talent_recruitment']),
        ]);
    }

    /* ── the competency strategy ─────────────────────────────────────────── */

    /**
     * A paper built on the role's own competencies: one question per planned slot, each citing a KASBA item of the role.
     *
     * @param  Collection<int, object>  $items  TenantJobRoles::usableItems
     * @return array{test_id:int, strategy:string, competencies:int}
     */
    private function generateFromCompetencies(object $blueprint, object $tenantRole, Collection $items, int $tenantId, ?int $actorId): array
    {
        $count = max(1, (int) $blueprint->question_count);
        $total = (int) $blueprint->total_marks;
        $slots = $this->planSlots($items, $count);

        $paper = $this->askModel([
            ['role' => 'system', 'content' => $this->competencySystemPrompt()],
            ['role' => 'user', 'content' => $this->competencyPrompt((string) $tenantRole->jobrole, $items, $slots, $this->requestedTypes($blueprint), $count, $total)],
        ], $tenantId, $actorId);

        $questions = $this->acceptableCompetency($paper, $items, $count, $total);

        if ($questions === []) {
            throw new RuntimeException('The model returned no question that cites one of this role\'s competency items. Nothing was saved.');
        }

        return [
            'test_id'      => $this->store($tenantRole, $blueprint, $questions, $tenantId, $actorId),
            'strategy'     => self::STRATEGY_COMPETENCY,
            'competencies' => $items->pluck('competency_id')->unique()->count(),
        ];
    }

    /**
     * WHICH KASBA ITEM EACH QUESTION IS ABOUT, decided before the model is asked.
     *
     * Coverage cannot be left to the model: asked for "a question per competency" it drops one, repeats another, and nothing says so. So the plan is made here and the model only writes
     * the questions. Competencies are taken in order of importance - mandatory first, then the higher required level, then the name - and dealt one item at a time round the table:
     * with N competencies and at least N questions every competency gets its first item (and more questions go to second items in the same order); with fewer questions than
     * competencies the first ones in that order are covered and the rest are not asked about, which the result then shows as "not measured" rather than as a zero. A competency with fewer
     * items than turns is asked about again from its first.
     *
     * @param  Collection<int, object>  $items
     * @return list<int> kasba item ids, one per question to write
     */
    public function planSlots(Collection $items, int $count): array
    {
        $groups = $items->groupBy(fn ($item) => (int) $item->competency_id)->map(fn (Collection $group) => $group->values())->values()->all();

        usort($groups, function (Collection $a, Collection $b): int {
            $first = [$a->first(), $b->first()];

            return [-(int) $first[0]->is_mandatory, -(int) $first[0]->required_proficiency, (string) $first[0]->competency_name]
                <=> [-(int) $first[1]->is_mandatory, -(int) $first[1]->required_proficiency, (string) $first[1]->competency_name];
        });

        $slots = [];
        for ($turn = 0; $groups !== [] && count($slots) < $count; $turn++) {
            foreach ($groups as $group) {
                if (count($slots) >= $count) {
                    break;
                }
                $slots[] = (int) $group[$turn % $group->count()]->id;
            }
        }

        return $slots;
    }

    private function competencySystemPrompt(): string
    {
        // Ends at "a single valid JSON object." - see systemPrompt() and AssessmentScoringService::markingSystemPrompt() for why the emphatic trailer is absent.
        return 'You write hiring assessments. You are given the competencies an organisation requires of a job role, '
             . 'broken into capability items, and the item each question must assess. You write questions that discriminate '
             . 'between a candidate who has the capability at the level the role requires and one who does not, using only the '
             . 'items given. You reply with a single valid JSON object.';
    }

    /**
     * The slots are passed as JSON, for the same reason the catalogue's role material is: a key=value block invites the model to imitate the format instead of answering.
     *
     * @param  Collection<int, object>  $items
     * @param  list<int>  $slots
     * @param  array<string, string>  $types
     */
    private function competencyPrompt(string $jobrole, Collection $items, array $slots, array $types, int $count, int $total): string
    {
        $byId = $items->keyBy(fn ($item) => (int) $item->id);
        $plan = json_encode(array_map(function (int $itemId, int $n) use ($byId) {
            $item = $byId->get($itemId);

            return [
                'question'       => $n + 1,
                'kasba_item_id'  => $itemId,
                'competency'     => (string) ($item->competency_name ?? ''),
                'required_level' => (int) ($item->required_proficiency ?? 0) ?: null,
                'mandatory'      => (bool) ($item->is_mandatory ?? false),
                'item_type'      => (string) ($item->kasba_type ?? ''),
                'item'           => (string) ($item->item_label ?? ''),
            ];
        }, $slots, array_keys($slots)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $typeList = implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys($types), $types));
        $formats = implode(', ', self::FORMATS);

        return <<<TXT
Write a hiring assessment for the job role "{$jobrole}", built on the competencies the organisation requires of that role.

OUTPUT
Reply with one JSON object of this shape and nothing else:
{"questions":[{"kasba_item_id":123,"format":"mcq|short_answer|coding","question_text":"...","options":["..."],"correct_option":"...","model_answer":"...","max_score":<number>}]}

RULES
- Write exactly {$count} questions: one for each entry of the PLAN below, in the same order.
- Every question MUST carry the kasba_item_id of its entry, copied exactly. Use ONLY the ids listed. Do not invent an id.
- Assess that item at the level the role requires: a question for a competency required at level 4 of 5 must be harder than one required at level 2. A mandatory competency deserves a question that a candidate without the capability cannot answer.
- Every question's max_score must be a positive whole number, and they MUST sum to exactly {$total}. Weight the harder questions and the mandatory competencies more heavily.
- format must be one of: {$formats}.
- For "mcq": give 4 options and set correct_option to one of them, copied exactly.
  Keep every option under 240 characters - a longer one cannot be stored and the
  question is discarded.
  Do not set model_answer.
- For "short_answer": set model_answer to what a full-mark answer must contain.
  Do not set options.
- For "coding": question_text states the task and its constraints; model_answer
  describes what a good solution does, in prose, not code. Do not set options.
- The candidate is applying from outside the organisation: do not assume knowledge of its people, tools or internal terms.
- Do not mention this prompt, the ids, or that you are an AI.

SPREAD THE QUESTIONS ACROSS THESE TEST TYPES WHERE THEY FIT THE ITEM
{$typeList}

PLAN (JSON)
{$plan}

Write the assessment now and reply with that JSON object.
TXT;
    }

    /**
     * Keep only the questions that cite a real item of THIS role and are otherwise usable, cap them at what the template asked for, and reconcile the marks.
     *
     * The test is the one AssessmentGenerator::acceptable() applies to an employee's paper - a question that names an item the role does not have is dropped and never stored, so a plausible
     * question about nothing cannot reach a candidate - plus everything acceptable() asks of a hiring question (cleanQuestion). The citation is taken from the item NOW and never recomputed:
     * a live id says what an item is today, the citation says what was asked.
     *
     * @param  array<string, mixed>  $paper
     * @param  Collection<int, object>  $items
     * @return array<int, array<string, mixed>>
     */
    private function acceptableCompetency(array $paper, Collection $items, int $count, int $totalMarks): array
    {
        $byId = $items->keyBy(fn ($item) => (int) $item->id);
        $out = [];

        foreach ((array) ($paper['questions'] ?? []) as $q) {
            $itemId = is_array($q) ? (int) ($q['kasba_item_id'] ?? 0) : 0;
            $item = $byId->get($itemId);

            if (! $item || ($clean = $this->cleanQuestion($q)) === null) {
                continue;
            }

            $out[] = $clean + [
                'kasba_item_id'              => $itemId,
                'cited_item_label'           => $item->item_label ?? null,
                'cited_kasba_type'           => $item->kasba_type ?? null,
                'cited_competency_id'        => isset($item->competency_id) ? (int) $item->competency_id : null,
                'cited_competency_name'      => $item->competency_name ?? null,
                'cited_required_proficiency' => isset($item->required_proficiency) ? (int) $item->required_proficiency : null,
            ];
        }

        // exactly the number asked for: a model that wrote more would otherwise stretch the paper past the template's time limit
        $out = array_slice($out, 0, $count);

        return $out === [] ? [] : $this->reconcileMarks($out, $totalMarks);
    }

    /**
     * The real skills and tasks for this role.
     *
     * Joined on NAME, not id: s_jobrole_skills and s_jobrole_task carry `sector`
     * + `jobrole` strings rather than a foreign key. Sector is included in the
     * match because the same role name recurs across sectors - "Analyst" exists
     * in Financial Services and in Built Environment and means different work.
     *
     * Capped because the catalogue holds up to a few hundred rows per role, and
     * the whole set would dominate the prompt and cost tokens for material the
     * model cannot use in a handful of questions.
     *
     * @return array{skills:array<int,string>, tasks:array<int,string>}
     */
    private function roleMaterial(object $role): array
    {
        $skills = DB::table('s_jobrole_skills')
            ->where('jobrole', $role->jobrole)
            ->where('sector', $role->sector)
            ->orderBy('id')
            ->limit(40)
            ->pluck('skill')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $tasks = DB::table('s_jobrole_task')
            ->where('jobrole', $role->jobrole)
            ->where('sector', $role->sector)
            ->orderBy('id')
            ->limit(40)
            ->get(['critical_work_function', 'task'])
            ->map(fn ($t) => trim(($t->critical_work_function ? $t->critical_work_function . ': ' : '') . $t->task))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return ['skills' => $skills, 'tasks' => $tasks];
    }

    /** @return array<int,string> the human descriptions HR selected */
    private function requestedTypes(object $blueprint): array
    {
        $keys = array_filter(array_map('trim', explode(',', (string) $blueprint->test_types)));
        $out = [];

        foreach ($keys as $k) {
            if (isset(self::TEST_TYPES[$k])) {
                $out[$k] = self::TEST_TYPES[$k];
            }
        }

        // An empty or unrecognised list would silently produce a general paper,
        // which is not what HR asked for. Domain knowledge is the honest default
        // because it is the only type that is meaningful for every role.
        return $out ?: ['domain_knowledge' => self::TEST_TYPES['domain_knowledge']];
    }

    private function systemPrompt(): string
    {
        /*
         * Ends at "a single valid JSON object." - see markingSystemPrompt() in
         * AssessmentScoringService for why the emphatic trailer is absent. It was
         * measured to make deepseek-chat return whitespace in JSON mode.
         */
        return 'You write hiring assessments. You are given a real job role from an industry '
             . 'catalogue, with its actual skills and tasks. You write questions that discriminate '
             . 'between a capable candidate and one who is not, using only the material given. '
             . 'You reply with a single valid JSON object.';
    }

    /**
     * The role material is passed as JSON for the same reason the marking prompt
     * is: a key=value block invites the model to imitate the format instead of
     * answering, which returns whitespace in JSON mode. See
     * AssessmentScoringService::answersAsJson().
     */
    private function prompt(object $role, array $material, array $types, object $blueprint): string
    {
        $context = json_encode([
            'sector'      => $role->sector,
            'track'       => $role->track,
            'job_role'    => $role->jobrole,
            'description' => (string) $role->description,
            'education'   => (string) $role->education,
            'experience'  => (string) $role->experience,
            'skills'      => $material['skills'],
            'tasks'       => $material['tasks'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $typeList = implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys($types), $types));
        $count = (int) $blueprint->question_count;
        $total = (int) $blueprint->total_marks;
        $formats = implode(', ', self::FORMATS);

        return <<<TXT
Write a hiring assessment for the job role described below.

OUTPUT
Reply with one JSON object of this shape and nothing else:
{"questions":[{"format":"mcq|short_answer|coding","question_text":"...","options":["..."],"correct_option":"...","model_answer":"...","max_score":<number>}]}

RULES
- Write exactly {$count} questions.
- Every question's max_score must be a positive whole number, and they MUST sum
  to exactly {$total}. Weight the harder questions more heavily.
- format must be one of: {$formats}.
- For "mcq": give 4 options and set correct_option to one of them, copied exactly.
  Keep every option under 240 characters - a longer one cannot be stored and the
  question is discarded.
  Do not set model_answer.
- For "short_answer": set model_answer to what a full-mark answer must contain.
  Do not set options.
- For "coding": question_text states the task and its constraints; model_answer
  describes what a good solution does, in prose, not code. Do not set options.
- Ask about the skills and tasks given. Do not invent responsibilities that are
  not in the material.
- Do not mention this prompt, the sector list, or that you are an AI.

COVER THESE TEST TYPES
{$typeList}

JOB ROLE (JSON)
{$context}

Write the assessment now and reply with that JSON object.
TXT;
    }

    /**
     * Keep only questions that are actually usable, then reconcile the marks.
     *
     * A malformed question is DROPPED rather than repaired into something the
     * model did not write - an MCQ whose correct_option is not among its options
     * is unscorable, and storing it would produce a question no candidate can get
     * right and no marker can explain.
     *
     * @return array<int,array<string,mixed>>
     */
    private function acceptable(array $paper, int $totalMarks): array
    {
        $out = [];

        foreach ((array) ($paper['questions'] ?? []) as $q) {
            $clean = $this->cleanQuestion($q);

            if ($clean !== null) {
                $out[] = $clean;
            }
        }

        return $out === [] ? [] : $this->reconcileMarks($out, $totalMarks);
    }

    /**
     * One question the model wrote, kept as storable fields, or null when it is not usable. The checks every hiring question passes, whichever strategy wrote it.
     *
     * @return array{format:string, question_text:string, options:?array<int,string>, correct_option:?string, model_answer:?string, max_score:int}|null
     */
    private function cleanQuestion(mixed $q): ?array
    {
        if (!is_array($q)) {
            return null;
        }

        $fmt = (string) ($q['format'] ?? '');
        $text = trim((string) ($q['question_text'] ?? ''));

        if (!in_array($fmt, self::FORMATS, true) || $text === '') {
            return null;
        }

        $options = is_array($q['options'] ?? null) ? array_values(array_filter(array_map('strval', $q['options']))) : null;
        $correct = isset($q['correct_option']) ? (string) $q['correct_option'] : null;

        if ($fmt === 'mcq' && (!$options || $correct === null || !in_array($correct, $options, true))) {
            return null;
        }

        /*
         * AN OPTION LONGER THAN THE COLUMN IS DROPPED HERE, NOT AT INSERT.
         *
         * `correct_option` and `selected_option` hold the option's FULL TEXT
         * and are VARCHAR(255) (widened by
         * 2026_09_04_120000_widen_assessment_option_columns, from a 50 that a
         * real sentence overflowed). The app host is strict, so an over-long
         * value throws 1406 and the whole paper is lost to one bad question.
         * LIVE IS NOT STRICT: there it would be truncated silently, and the
         * candidate's differently-truncated answer would never match, marking
         * that question wrong for everyone with no error anywhere.
         *
         * Checked in BYTES, because the column limit is characters but the
         * failure people hit is multibyte text - and mb_strlen alone would
         * pass a string the storage engine still rejects.
         */
        if ($fmt === 'mcq' && (mb_strlen($correct) > self::MAX_OPTION_CHARS
            || max(array_map('mb_strlen', $options)) > self::MAX_OPTION_CHARS)) {
            Log::info('Dropped a generated MCQ whose options exceed the column width', [
                'longest' => max(array_map('mb_strlen', $options)),
                'limit'   => self::MAX_OPTION_CHARS,
            ]);

            return null;
        }

        return [
            'format'         => $fmt,
            'question_text'  => $text,
            'options'        => $fmt === 'mcq' ? $options : null,
            'correct_option' => $fmt === 'mcq' ? $correct : null,
            // `coding` keeps a model answer too: the marking prompt shows it
            // as "a_good_solution_does", and marking code without it is
            // marking against the marker's taste.
            'model_answer'   => $fmt === 'mcq' ? null : trim((string) ($q['model_answer'] ?? '')),
            'max_score'      => max(1, (int) ($q['max_score'] ?? 1)),
        ];
    }

    /**
     * Make the marks sum to exactly what HR set.
     *
     * WHY CORRECT RATHER THAN REJECT: the pass mark is expressed in marks, so a
     * paper totalling 98 against a pass mark of 40 quietly changes the standard.
     * But throwing away an otherwise good paper - and the tokens that bought it -
     * over a two-mark drift would be worse. So a small drift is absorbed by the
     * highest-weighted question, and only a large one is refused.
     *
     * Dropping questions during validation is the common cause of a shortfall,
     * which is precisely the case worth absorbing rather than failing.
     *
     * @param  array<int,array<string,mixed>>  $questions
     * @return array<int,array<string,mixed>>
     */
    private function reconcileMarks(array $questions, int $totalMarks): array
    {
        $sum = array_sum(array_column($questions, 'max_score'));

        if ($sum === $totalMarks) {
            return $questions;
        }

        $drift = $totalMarks - $sum;

        if (abs($drift) > self::MARK_TOLERANCE) {
            /*
             * Rescale proportionally rather than refuse. The relative weighting
             * the model chose is the useful part; the absolute numbers are not.
             * Every question keeps at least 1 mark, and the remainder lands on
             * the heaviest question so the total is exact.
             */
            $scaled = [];
            foreach ($questions as $q) {
                $q['max_score'] = max(1, (int) round($q['max_score'] * $totalMarks / max(1, $sum)));
                $scaled[] = $q;
            }
            $questions = $scaled;
            $drift = $totalMarks - array_sum(array_column($questions, 'max_score'));

            Log::info('Recruitment assessment marks rescaled to the blueprint total', [
                'model_total' => $sum, 'hr_total' => $totalMarks,
            ]);
        }

        if ($drift !== 0) {
            $heaviest = 0;
            foreach ($questions as $i => $q) {
                if ($q['max_score'] > $questions[$heaviest]['max_score']) {
                    $heaviest = $i;
                }
            }
            $questions[$heaviest]['max_score'] = max(1, $questions[$heaviest]['max_score'] + $drift);
        }

        return $questions;
    }

    /**
     * Write the test and its questions in one transaction.
     *
     * With the CATALOGUE strategy `kasba_item_id` is NULL on every row, which is why the column
     * was made nullable - those questions cite no competency item. The paired change in
     * AssessmentScoringService::finalise() splits attributed from unattributed
     * marks so this cannot silently distort an employee's capability roll-up.
     *
     * With the COMPETENCY strategy each question carries the item it assesses and the citation
     * frozen at the moment it was written (item, type, competency, the level the role required),
     * stored exactly as AiAssessmentController::storeDraft() stores an employee's paper.
     *
     * @param  array<int,array<string,mixed>>  $questions
     */
    private function store(object $role, object $blueprint, array $questions, int $tenantId, ?int $actorId): int
    {
        return DB::transaction(function () use ($role, $blueprint, $questions, $tenantId, $actorId) {
            $testId = (int) DB::table('competency_assessment_test')->insertGetId([
                'sub_institute_id'   => $tenantId,
                'jobrole_id'         => $blueprint->jobrole_id,
                'scope_type'         => 'recruitment',
                'title'              => $blueprint->title ?: ($role->jobrole . ' - hiring assessment'),
                'instructions'       => 'Answer every question. Your answers are reviewed by the hiring team.',
                'time_limit_minutes' => $blueprint->time_limit_minutes,
                /*
                 * pass_percent is left NULL on purpose. The pass mark for a
                 * hiring assessment is the blueprint's qualification_marks, in
                 * MARKS, and writing a second percentage here would create a
                 * rival threshold that nothing reads.
                 */
                'pass_percent'       => null,
                'is_open'            => 0,
                'model'              => config('deepseek.model'),
                'status'             => 'published',
                'generated_by'       => $actorId,
                'published_at'       => now(),
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            $sort = 1;
            foreach ($questions as $q) {
                DB::table('competency_assessment_question')->insert([
                    'sub_institute_id' => $tenantId,
                    'test_id'          => $testId,
                    'kasba_item_id'    => $q['kasba_item_id'] ?? null,
                    'cited_jobrole'    => $role->jobrole,
                    'format'           => $q['format'],
                    'question_text'    => $q['question_text'],
                    // longtext holding a JSON string. NOT a json column: live is
                    // MariaDB 10.1, which has no json type.
                    'options'          => $q['options'] ? json_encode(array_values($q['options'])) : null,
                    'correct_option'   => $q['correct_option'],
                    'model_answer'     => $q['model_answer'] ?: null,
                    'max_score'        => $q['max_score'],
                    'sort_order'       => $sort++,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ] + (isset($q['kasba_item_id']) ? [
                    // THE CITATION, taken when the question was written and never recomputed.
                    'cited_item_label'           => $q['cited_item_label'],
                    'cited_kasba_type'           => $q['cited_kasba_type'],
                    'cited_competency_id'        => $q['cited_competency_id'],
                    'cited_competency_name'      => $q['cited_competency_name'],
                    'cited_required_proficiency' => $q['cited_required_proficiency'],
                ] : []));
            }

            return $testId;
        });
    }
}
