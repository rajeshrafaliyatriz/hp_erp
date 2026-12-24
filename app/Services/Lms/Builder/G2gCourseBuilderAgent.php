<?php

namespace App\Services\Lms\Builder;

use App\Domain\AI\Configuration\ModuleDeepSeekModel;
use App\Services\Ai\AiRequestScope;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The Course Builder, done by an agent: the person says what course they want; the agent fills the same five steps a person
 * fills in the wizard, in the same order, through the LMS's OWN endpoints (so every rule, role check and tenant check the
 * wizard goes through applies here too).
 *
 *   1 Basic information        POST lms/courses              (a DRAFT; status 0)
 *   2 Content and modules      POST lms/learning/chapters, POST lms/learning/content
 *   3 Assessments              POST lms/assessments, POST lms/assessments/{id}/questions
 *   4 Certification            part of step 1's settings (issue_certificate, validity)
 *   5 Publish settings         visibility + enrolment rule in step 1's settings; PUBLISHING stays with the person
 *
 * Two calls, so the person approves before anything is written:
 *   plan()    asks the AI for the course (one AI call, nothing written) and returns it for review;
 *   create()  writes exactly that plan (no AI call), re-checked on the way in, and stops at the first step that fails.
 *
 * Grounded, not invented: the department must be a real department of this organisation, and when a job role is given
 * its real competencies are handed to the AI as the course's learning goals.
 */
final class G2gCourseBuilderAgent
{
    public const MAX_MODULES = 6;
    public const MAX_LESSONS = 6;
    public const MAX_QUESTIONS = 10;

    /**
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $llm  the AI call (a test replaces it)
     * @param (callable(string,string,array<string,mixed>,string):array<string,mixed>)|null $call  (method, uri, payload, bearer token) => decoded JSON; a test replaces it
     */
    public function __construct(private readonly mixed $llm = null, private readonly mixed $call = null)
    {
    }

    /**
     * @param  array<string,mixed>  $in  requirement, department_id?, jobrole?, modules?, lessons?, questions?
     * @return array<string,mixed>  status plan | need_info
     */
    public function plan(array $in, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $requirement = trim(strip_tags((string) ($in['requirement'] ?? '')));
        if (mb_strlen($requirement) < 10) {
            throw new InvalidArgumentException('Describe the course you want (at least 10 characters).');
        }

        $departmentId = (int) ($in['department_id'] ?? 0);
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $inst)->whereNull('deleted_at')->orderBy('department')->get(['id', 'department']);
        if ($departmentId === 0) {
            return [
                'status' => 'need_info', 'message' => 'Which department is this course for?',
                'questions' => [['field' => 'department_id', 'question' => 'Which department is this course for?', 'options' => $departments->map(static fn ($d) => ['id' => (int) $d->id, 'label' => (string) $d->department])->all()]],
            ];
        }
        $department = $departments->firstWhere('id', $departmentId);
        if ($department === null) {
            throw new InvalidArgumentException('That department does not belong to this organisation.');
        }

        $jobrole = trim(strip_tags((string) ($in['jobrole'] ?? '')));
        $goals = $jobrole === '' ? [] : $this->competenciesOf($inst, $jobrole);

        // Like the wizard's Language select: the person chooses the course's language; blank means "the language of the request".
        $language = trim(strip_tags((string) ($in['language'] ?? '')));
        $allowed = (array) config('lms.languages', []);
        if ($language !== '' && $allowed !== [] && ! in_array($language, $allowed, true)) {
            throw new InvalidArgumentException('That language is not one the Course Builder offers.');
        }

        $modules = max(1, min(self::MAX_MODULES, (int) ($in['modules'] ?? 3)));
        $lessons = max(1, min(self::MAX_LESSONS, (int) ($in['lessons'] ?? 3)));
        $questions = max(0, min(self::MAX_QUESTIONS, (int) ($in['questions'] ?? 5)));

        $candidates = $this->candidateCompetencies($inst, $jobrole);
        @set_time_limit(180);   // several small AI calls; the dev server's 60s default is too short
        [$raw, $team] = $this->runTeam($requirement, (string) $department->department, $jobrole, $goals, $modules, $lessons, $questions, $language, $inst, $scope->userId, $candidates);
        $plan = $this->sanitize($raw, $departmentId, $jobrole === '' ? null : $jobrole, $modules, $lessons, $questions);
        if ($language !== '') {
            $plan['language'] = $language;   // the person's choice wins over what the AI says
        }
        $plan['department_name'] = (string) $department->department;
        $plan['learning_goals'] = $goals;
        // The LMS refuses two courses with one name in a department; say so now and pick a free name rather than fail at Create.
        $plan['notice'] = null;
        try {
            $taken = DB::table('sub_std_map')->where('sub_institute_id', $inst)->where('standard_id', $departmentId)->pluck('display_name')->map(static fn ($n) => mb_strtolower(trim((string) $n)))->all();
        } catch (\Throwable) {
            $taken = [];
        }
        if (in_array(mb_strtolower($plan['title']), $taken, true)) {
            $base = $plan['title'];
            for ($n = 2; $n < 50 && in_array(mb_strtolower($plan['title']), $taken, true); $n++) {
                $plan['title'] = mb_substr($base, 0, 180) . " ({$n})";
            }
            $plan['notice'] = "A course named \"{$base}\" already exists in this department, so this one is named \"{$plan['title']}\". You can rename it in the Course Builder.";
        }
        $plan['team'] = $team;
        // Only competencies that really exist in this organisation can be mapped; whatever else the AI named is dropped.
        $byId = [];
        foreach ($candidates as $c) {
            $byId[$c['id']] = $c['name'];
        }
        $picked = [];
        foreach (array_slice((array) ($raw['competency_ids'] ?? []), 0, 3) as $i => $cid) {
            $cid = (int) $cid;
            if (isset($byId[$cid]) && ! isset($picked[$cid])) {
                $picked[$cid] = ['id' => $cid, 'name' => $byId[$cid], 'proficiency_level' => 3, 'is_primary' => $i === 0];
            }
        }
        $plan['competencies'] = array_values($picked);

        return ['status' => 'plan', 'plan' => $plan, 'message' => 'Here is the course I would build. Nothing has been created yet.'];
    }

    /**
     * Writes the approved plan through the LMS endpoints. @param array<string,mixed> $plan @return array<string,mixed>
     */
    public function create(array $plan, AiRequestScope $scope, string $token): array
    {
        $inst = $scope->selectedInstituteId;
        $competencies = (array) ($plan['competencies'] ?? []);
        $plan = $this->sanitize($plan, (int) ($plan['department_id'] ?? 0), $plan['jobrole'] ?? null, self::MAX_MODULES, self::MAX_LESSONS, self::MAX_QUESTIONS);
        // The LMS's own competency-map endpoint re-checks that every id belongs to this organisation; here they are only made plain.
        $plan['competencies'] = array_slice(array_map(static fn ($c) => ['id' => (int) ($c['id'] ?? 0), 'name' => mb_substr(trim(strip_tags((string) ($c['name'] ?? ''))), 0, 191), 'proficiency_level' => (int) ($c['proficiency_level'] ?? 3), 'is_primary' => (bool) ($c['is_primary'] ?? false)], array_filter($competencies, 'is_array')), 0, 3);
        if (! DB::table('hrms_departments')->where('id', $plan['department_id'])->where('sub_institute_id', $inst)->whereNull('deleted_at')->exists()) {
            throw new InvalidArgumentException('That department does not belong to this organisation.');
        }

        $steps = [];
        $fail = function (string $step, string $why) use (&$steps, &$courseId) {
            $steps[] = ['step' => $step, 'ok' => false, 'detail' => $why];

            return ['status' => 'partial', 'course_id' => $courseId ?? null, 'steps' => $steps,
                'message' => 'Stopped at "' . $step . '": ' . $why . ($courseId ? ' The course so far is saved as a draft; open it in the Course Builder to continue.' : ' Nothing was created.')];
        };
        $courseId = null;

        // Step 1 (+4 certification, +5 publish settings): the draft course.
        $r = $this->send('POST', 'lms/courses', [
            'display_name' => $plan['title'], 'standard_id' => $plan['department_id'], 'subject_code' => $plan['code'], 'subject_category' => $plan['category'],
            'subject_type' => $plan['type'], 'jobrole' => $plan['jobrole'], 'status' => 0,
            'certificate_validity_months' => $plan['certification']['validity_months'],
            'settings' => [
                'description' => $plan['summary'], 'duration_minutes' => $plan['duration_minutes'], 'language' => $plan['language'],
                'is_mandatory' => false, 'discussion_enabled' => false, 'visibility' => 'restricted', 'enrollment_rule' => 'open',
                'restrict_departments' => [$plan['department_id']], 'restrict_roles' => $plan['jobrole'] ? [$plan['jobrole']] : null,
                'issue_certificate' => $plan['certification']['issue'], 'passing_score' => $plan['quiz']['pass_percent'] ?? null,
            ],
        ], $token);
        $courseId = (int) ($r['course_id'] ?? ($r['data']['id'] ?? 0));
        if (($r['status'] ?? false) !== true || $courseId <= 0) {
            $courseId = null;

            return $fail('Basic information', (string) ($r['message'] ?? 'the course could not be created'));
        }
        $steps[] = ['step' => 'Basic information', 'ok' => true, 'detail' => "Draft course #{$courseId} created", 'id' => $courseId];
        $map = array_values(array_filter((array) ($plan['competencies'] ?? []), static fn ($c) => (int) ($c['id'] ?? 0) > 0));
        if ($map !== []) {
            $m = $this->send('POST', 'competency/course-map', [
                'course_id' => $courseId,
                'items' => array_map(static fn ($c) => ['competency_id' => (int) $c['id'], 'proficiency_level' => max(1, min(5, (int) ($c['proficiency_level'] ?? 3))), 'is_primary' => (bool) ($c['is_primary'] ?? false)], $map),
            ], $token);
            if (($m['status'] ?? false) != true) {
                return $fail('Capability mapping', (string) ($m['message'] ?? 'the course could not be mapped to its competencies'));
            }
            $steps[] = ['step' => 'Capability mapping', 'ok' => true, 'detail' => 'Mapped to ' . implode(', ', array_map(static fn ($c) => (string) $c['name'], $map))];
        }
        $steps[] = ['step' => 'Certification', 'ok' => true, 'detail' => $plan['certification']['issue'] ? 'Certificate on' . ($plan['certification']['validity_months'] ? ", valid {$plan['certification']['validity_months']} months" : '') : 'Certificate off'];
        $steps[] = ['step' => 'Publish settings', 'ok' => true, 'detail' => 'Visible to this department only, open enrolment, left as a draft for you to publish'];

        // Step 2: modules (chapters) and their lessons.
        $lessonCount = 0;
        foreach ($plan['modules'] as $i => $m) {
            $c = $this->send('POST', 'lms/learning/chapters', ['subject_id' => $courseId, 'chapter_name' => $m['title'], 'chapter_desc' => $m['description'], 'sort_order' => $i + 1], $token);
            $chapterId = (int) ($c['data']['id'] ?? 0);
            if (($c['status'] ?? false) !== true || $chapterId <= 0) {
                return $fail('Content and modules', 'module "' . $m['title'] . '": ' . (string) ($c['message'] ?? 'could not be created'));
            }
            foreach ($m['lessons'] as $j => $l) {
                $x = $this->send('POST', 'lms/learning/content', [
                    'chapter_id' => $chapterId, 'title' => $l['title'], 'description' => $l['body'], 'file_type' => 'link', 'content_category' => 'Reading', 'sort_order' => $j + 1,
                ], $token);
                if (($x['status'] ?? false) !== true) {
                    return $fail('Content and modules', 'lesson "' . $l['title'] . '": ' . (string) ($x['message'] ?? 'could not be created'));
                }
                // The lesson plays in the interactive lesson player (slides, checklist, resources), which is served from this API and
                // needs the lesson's id, so its link is saved on the lesson once the lesson exists.
                $contentId = (int) ($x['data']['id'] ?? 0);
                if ($contentId > 0) {
                    $u = $this->send('PUT', "lms/learning/content/{$contentId}", [
                        'title' => $l['title'], 'description' => $l['body'], 'file_type' => 'link', 'url' => $this->playerUrl($contentId),
                        'content_category' => 'Reading', 'sort_order' => $j + 1,
                    ], $token);
                    if (($u['status'] ?? false) !== true) {
                        return $fail('Content and modules', 'lesson "' . $l['title'] . '" was created but its player link could not be saved: ' . (string) ($u['message'] ?? ''));
                    }
                }
                $lessonCount++;
            }
        }
        $steps[] = ['step' => 'Content and modules', 'ok' => true, 'detail' => count($plan['modules']) . " module(s), {$lessonCount} lesson(s)"];

        // Step 3: the quiz.
        if ($plan['quiz'] !== null) {
            $p = $this->send('POST', 'lms/assessments', ['course_id' => $courseId, 'paper_name' => $plan['quiz']['name'], 'paper_desc' => 'Created by the AI course agent', 'attempt_allowed' => 3, 'show_feedback' => true, 'exam_type' => 'quiz'], $token);
            $paperId = (int) ($p['data']['id'] ?? 0);
            if (($p['status'] ?? false) !== true || $paperId <= 0) {
                return $fail('Assessments', (string) ($p['message'] ?? 'the quiz could not be created'));
            }
            $saved = 0;
            foreach ($plan['quiz']['questions'] as $q) {
                $x = $this->send('POST', "lms/assessments/{$paperId}/questions", ['question_title' => $q['question'], 'points' => $q['points'], 'options' => $q['options']], $token);
                if (($x['status'] ?? false) !== true) {
                    return $fail('Assessments', 'question "' . mb_substr($q['question'], 0, 60) . '": ' . (string) ($x['message'] ?? 'could not be saved'));
                }
                $saved++;
            }
            $steps[] = ['step' => 'Assessments', 'ok' => true, 'detail' => "Quiz with {$saved} question(s)", 'id' => $paperId];
        } else {
            $steps[] = ['step' => 'Assessments', 'ok' => true, 'detail' => 'No quiz requested'];
        }

        return ['status' => 'created', 'course_id' => $courseId, 'steps' => $steps, 'message' => 'The course is ready as a draft. Review it in the Course Builder and publish it when you are happy.'];
    }

    // -- the plan ------------------------------------------------------------------------------------------------------

    /**
     * Makes any plan (the AI's, or one sent back by the browser) safe: plain text, bounded sizes, real structure. A quiz
     * question needs at least two options and at least one correct one, or it is dropped.
     *
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    public function sanitize(array $p, int $departmentId, ?string $jobrole, int $maxModules, int $maxLessons, int $maxQuestions): array
    {
        $t = static fn ($v, int $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v)) ?? ''), 0, $n);
        $body = static fn ($v, int $n) => mb_substr(trim(strip_tags((string) $v)), 0, $n);

        $modules = [];
        foreach (array_slice((array) ($p['modules'] ?? []), 0, $maxModules) as $m) {
            $lessons = [];
            foreach (array_slice((array) ($m['lessons'] ?? []), 0, $maxLessons) as $l) {
                $title = $t($l['title'] ?? '', 191);
                if ($title !== '') {
                    $lessons[] = ['title' => $title, 'body' => $body($l['body'] ?? '', 4000)];
                }
            }
            $title = $t($m['title'] ?? '', 191);
            if ($title !== '' && $lessons !== []) {
                $modules[] = ['title' => $title, 'description' => $body($m['description'] ?? '', 500), 'lessons' => $lessons];
            }
        }
        if ($modules === []) {
            throw new RuntimeException('The AI did not return a usable course (no module with a lesson). Nothing was created. Try again with a clearer requirement.');
        }

        $quiz = null;
        $qs = [];
        foreach (array_slice((array) ($p['quiz']['questions'] ?? []), 0, $maxQuestions) as $q) {
            $opts = [];
            foreach (array_slice((array) ($q['options'] ?? []), 0, 6) as $o) {
                $a = $t($o['answer'] ?? '', 300);
                if ($a !== '') {
                    $opts[] = ['answer' => $a, 'correct' => (bool) ($o['correct'] ?? false)];
                }
            }
            $question = $t($q['question'] ?? '', 500);
            if ($question !== '' && count($opts) >= 2 && count(array_filter($opts, static fn ($o) => $o['correct'])) >= 1) {
                $qs[] = ['question' => $question, 'points' => max(1, min(10, (int) ($q['points'] ?? 1))), 'options' => $opts];
            }
        }
        if ($qs !== []) {
            $quiz = ['name' => $t($p['quiz']['name'] ?? 'Course quiz', 191) ?: 'Course quiz', 'pass_percent' => max(0, min(100, (int) ($p['quiz']['pass_percent'] ?? 70))), 'questions' => $qs];
        }

        $title = $t($p['title'] ?? '', 191);
        if ($title === '') {
            throw new RuntimeException('The course has no title.');
        }

        return [
            'title' => $title, 'code' => $t($p['code'] ?? '', 100) ?: null, 'summary' => $body($p['summary'] ?? '', 2000),
            'category' => $t($p['category'] ?? '', 191) ?: null, 'type' => $t($p['type'] ?? 'Self-paced course', 100) ?: 'Self-paced course',
            'language' => $t($p['language'] ?? 'English', 50) ?: 'English', 'duration_minutes' => max(0, min(100000, (int) ($p['duration_minutes'] ?? 0))),
            'department_id' => $departmentId, 'jobrole' => $jobrole,
            'modules' => $modules, 'quiz' => $quiz,
            'certification' => ['issue' => (bool) ($p['certification']['issue'] ?? true), 'validity_months' => ($v = (int) ($p['certification']['validity_months'] ?? 0)) > 0 ? min(600, $v) : null],
        ];
    }

    /**
     * The competencies this course may be mapped to: the job role's own first, then the organisation's other active ones (max 60).
     *
     * @return array<int,array{id:int,name:string}>
     */
    private function candidateCompetencies(int $inst, string $jobrole): array
    {
        try {
            $out = [];
            if ($jobrole !== '') {
                $rows = DB::table('jobrole_competency_map as jcm')
                    ->join('competency as c', 'c.id', '=', 'jcm.competency_id')
                    ->join('s_user_jobrole as jr', 'jr.id', '=', 'jcm.jobrole_id')
                    ->where('jcm.sub_institute_id', $inst)->where('c.sub_institute_id', $inst)->whereNull('c.deleted_at')->where('jr.jobrole', $jobrole)
                    ->orderByDesc('jcm.is_mandatory')->limit(30)->get(['c.id', 'c.name']);
                foreach ($rows as $r) {
                    $out[(int) $r->id] = ['id' => (int) $r->id, 'name' => (string) $r->name];
                }
            }
            $rows = DB::table('competency')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotIn('status', ['archived', 'retired', 'inactive', 'deprecated'])->orderBy('name')->limit(60)->get(['id', 'name']);
            foreach ($rows as $r) {
                $out[(int) $r->id] ??= ['id' => (int) $r->id, 'name' => (string) $r->name];
            }

            return array_slice(array_values($out), 0, 60);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<int,string> the real competencies of a job role in this organisation */
    private function competenciesOf(int $inst, string $jobrole): array
    {
        try {
            return DB::table('jobrole_competency_map as jcm')
                ->join('competency as c', 'c.id', '=', 'jcm.competency_id')
                ->join('s_user_jobrole as jr', 'jr.id', '=', 'jcm.jobrole_id')
                ->where('jcm.sub_institute_id', $inst)->where('jr.jobrole', $jobrole)
                ->orderByDesc('jcm.is_mandatory')->limit(12)->pluck('c.name')->map(static fn ($n) => (string) $n)->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The coordinator. It splits the requirement between small agents that each do one job and hands each one's output to the next:
     *   Outline agent -> Lesson writer agent (once per module) -> Quiz writer agent (only if a quiz is wanted).
     * Each agent is looked up in the shared engine's registry first (reused = true); the answer is the same either way, and what every
     * agent did is returned so the person can see who worked on their course. Settings (certification, publishing) need no AI.
     *
     * @param array<int,string> $goals
     * @return array{0:array<string,mixed>,1:array<int,array<string,mixed>>} [raw course for sanitize(), team report]
     */
    private function runTeam(string $requirement, string $department, string $jobrole, array $goals, int $modules, int $lessons, int $questions, string $language, int $inst, int $userId, array $candidates = []): array
    {
        $team = [];
        $run = function (string $key, string $name, string $job, callable $work) use (&$team, $inst) {
            $started = microtime(true);
            try {
                [$out, $detail] = $work();
            } catch (\Throwable $e) {
                throw new RuntimeException($name . ' could not finish its part: ' . $e->getMessage(), 0, $e);
            }
            $team[] = ['key' => $key, 'name' => $name, 'job' => $job, 'status' => 'done', 'reused' => $this->inRegistry($key, $inst), 'ms' => (int) round((microtime(true) - $started) * 1000), 'detail' => $detail];

            return $out;
        };

        $outline = $run('g2g:course_outline', 'Course Outline Agent', 'Designs the structure: modules, lessons, certification', function () use ($requirement, $department, $jobrole, $goals, $modules, $lessons, $questions, $language, $inst, $userId, $candidates) {
            $o = $this->ask($this->outlineMessages($requirement, $department, $jobrole, $goals, $modules, $lessons, $questions, $language, $candidates), $inst, $userId);
            $n = count((array) ($o['modules'] ?? []));

            return [$o, "{$n} module(s) outlined, mapped to " . count(array_filter((array) ($o['competency_ids'] ?? []))) . ' competency(ies)'];
        });

        $written = 0;
        $mods = array_slice(array_values((array) ($outline['modules'] ?? [])), 0, self::MAX_MODULES);
        foreach ($mods as $mi => $m) {
            $ls = array_slice(array_values((array) ($m['lessons'] ?? [])), 0, self::MAX_LESSONS);
            if ($ls === []) {
                continue;
            }
            $bodies = $run('g2g:course_lesson_writer', 'Course Lesson Writer Agent', 'Writes the lessons of module ' . ($mi + 1) . ': ' . mb_substr((string) ($m['title'] ?? ''), 0, 60), function () use ($m, $ls, $outline, $language, $inst, $userId) {
                $r = $this->ask($this->writerMessages((string) ($outline['title'] ?? ''), $m, $ls, $language), $inst, $userId);

                return [array_values((array) ($r['lessons'] ?? [])), count($ls) . ' lesson(s) written'];
            });
            foreach ($ls as $li => $l) {
                $body = trim((string) ($bodies[$li]['body'] ?? ''));
                $ls[$li] = ['title' => (string) ($l['title'] ?? ''), 'body' => $body !== '' ? $body : trim((string) ($l['body'] ?? $l['objective'] ?? ''))];
                $written += $body !== '' ? 1 : 0;
            }
            $mods[$mi]['lessons'] = $ls;
        }
        $outline['modules'] = $mods;

        $outline['quiz'] = null;
        if ($questions > 0) {
            $outline['quiz'] = $run('g2g:course_quiz_writer', 'Course Quiz Writer Agent', 'Writes quiz questions that test the lessons', function () use ($outline, $mods, $questions, $language, $inst, $userId) {
                $r = $this->ask($this->quizMessages((string) ($outline['title'] ?? ''), $mods, $questions, $language), $inst, $userId);
                $q = (array) ($r['quiz'] ?? $r);

                return [$q, count((array) ($q['questions'] ?? [])) . ' question(s) written'];
            });
        }

        $team[] = ['key' => 'settings', 'name' => 'Settings step', 'job' => 'Certification and publish settings (no AI needed)', 'status' => 'done', 'reused' => false, 'ms' => 0, 'detail' => 'Visible to the chosen department, open enrolment, saved as a draft'];

        return [$outline, $team];
    }

    /** The signed link of the interactive lesson player for one lesson (see InteractiveLessonController). */
    private function playerUrl(int $contentId): string
    {
        return \Illuminate\Support\Facades\URL::signedRoute('lms.interactive.lesson', ['id' => $contentId]);
    }

    private function inRegistry(string $key, int $inst): bool
    {
        try {
            return app(\App\Domain\AI\Orchestration\CentralAgentRegistry::class)->find($key, $inst) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function langRule(string $language): string
    {
        return $language !== ''
            ? "The request may be in any language, but write everything in {$language}. "
            : 'The request may be in any language. Write everything in the language the request is written in. ';
    }

    /** @param array<int,string> $goals @return array<int,array{role:string,content:string}> */
    private function outlineMessages(string $requirement, string $department, string $jobrole, array $goals, int $modules, int $lessons, int $questions, string $language, array $candidates = []): array
    {
        $system = 'You are the outline designer of a workplace training course. Return only JSON: '
            . '{"title":"","code":"","summary":"","category":"","type":"Self-paced course","language":"English","duration_minutes":0,"competency_ids":[],'
            . '"modules":[{"title":"","description":"","lessons":[{"title":"","objective":""}]}],'
            . '"certification":{"issue":true,"validity_months":0}}. '
            . "Exactly {$modules} modules with {$lessons} lessons each; an objective is one sentence saying what the learner can do afterwards. "
            . ($candidates !== [] ? '"competency_ids" lists the ids (1 to 3, most relevant first) of the competencies from the given list that this course develops; use only ids from that list, or [] when none fits. ' : '')
            . ($language !== '' ? $this->langRule($language) . "Set \"language\" to \"{$language}\". " : $this->langRule('') . 'Put that language\'s English name in "language". ')
            . 'Do not invent company facts, names, policies or numbers; the general professional subject only.';
        $user = "Course requested: {$requirement}\nDepartment: {$department}\n" . ($jobrole !== '' ? "Job role: {$jobrole}\n" : '')
            . ($goals !== [] ? "This organisation's competencies for that role (make the course develop them): " . implode('; ', $goals) . "\n" : '')
            . ($candidates !== [] ? 'Competency list (id: name): ' . implode('; ', array_map(static fn ($c) => $c['id'] . ': ' . $c['name'], $candidates)) . "\n" : '')
            . ($questions > 0 ? "A quiz of {$questions} questions will follow.\n" : '');

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    }

    /** @param array<string,mixed> $module @param array<int,array<string,mixed>> $lessons @return array<int,array{role:string,content:string}> */
    private function writerMessages(string $course, array $module, array $lessons, string $language): array
    {
        $system = 'You are the lesson writer of a workplace training course. Return only JSON: {"lessons":[{"title":"","body":""}]} with exactly one entry per lesson given, in the same order. '
            . 'Each body is 150-220 words of real teaching content in plain text, in this shape: a 2-3 sentence introduction; a line "Key points:" followed by 4-5 lines starting with "- "; a line "Example:" with one short, realistic, generic example; a line "Summary:" with 2 sentences. '
            . $this->langRule($language) . 'The three labels "Key points:", "Example:" and "Summary:" are always written exactly like that, in English, even when the lesson is in another language; everything else follows the language rule. Do not invent company facts, names, policies or numbers.';
        $user = json_encode(['course' => $course, 'module' => (string) ($module['title'] ?? ''), 'lessons' => array_map(static fn ($l) => ['title' => (string) ($l['title'] ?? ''), 'objective' => (string) ($l['objective'] ?? $l['body'] ?? '')], $lessons)], JSON_UNESCAPED_UNICODE);

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => (string) $user]];
    }

    /** @param array<int,array<string,mixed>> $modules @return array<int,array{role:string,content:string}> */
    private function quizMessages(string $course, array $modules, int $questions, string $language): array
    {
        $system = 'You write the quiz of a workplace training course. Return only JSON: {"quiz":{"name":"","pass_percent":70,"questions":[{"question":"","points":1,"options":[{"answer":"","correct":false}]}]}}. '
            . "Exactly {$questions} multiple-choice questions, each with 4 options and exactly one correct option, testing only what the lessons below teach. " . $this->langRule($language);
        $lessons = [];
        foreach ($modules as $m) {
            foreach ((array) ($m['lessons'] ?? []) as $l) {
                $lessons[] = ['title' => (string) ($l['title'] ?? ''), 'text' => mb_substr((string) ($l['body'] ?? ''), 0, 700)];
            }
        }

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => (string) json_encode(['course' => $course, 'lessons' => $lessons], JSON_UNESCAPED_UNICODE)]];
    }

    /** @param array<int,string> $goals @return array<int,array{role:string,content:string}> */
    private function messages(string $requirement, string $department, string $jobrole, array $goals, int $modules, int $lessons, int $questions, string $language = ''): array
    {
        $system = 'You design a workplace training course for a learning platform. Return only JSON: '
            . '{"title":"","code":"","summary":"","category":"","type":"Self-paced course","language":"English","duration_minutes":0,'
            . '"modules":[{"title":"","description":"","lessons":[{"title":"","body":""}]}],'
            . '"quiz":{"name":"","pass_percent":70,"questions":[{"question":"","points":1,"options":[{"answer":"","correct":false}]}]},'
            . '"certification":{"issue":true,"validity_months":0}}. '
            . "Exactly {$modules} modules with {$lessons} lessons each; each lesson body is 80-150 words of real teaching content, plain text. "
            . ($questions > 0 ? "Exactly {$questions} multiple-choice quiz questions with 4 options and exactly one correct option, testing what the lessons teach. " : 'No quiz: use "quiz":null. ')
            . ($language !== ''
                ? "The request may be in any language, but write the whole course (title, summary, modules, lessons, quiz) in {$language}, and set \"language\" to \"{$language}\". "
                : 'The request may be in any language. Write the whole course (title, summary, modules, lessons, quiz) in the language the request is written in, and put that language\'s English name in "language". ')
            . 'Do not invent company facts, names, policies or numbers; teach the general professional subject only.';
        $user = "Course requested: {$requirement}\nDepartment: {$department}\n" . ($jobrole !== '' ? "Job role: {$jobrole}\n" : '')
            . ($goals !== [] ? "This organisation's competencies for that role (make the course develop them): " . implode('; ', $goals) . "\n" : '');

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    }

    /** @param array<int,array{role:string,content:string}> $messages @return array<string,mixed> */
    private function ask(array $messages, int $inst, int $userId): array
    {
        if ($this->llm !== null) {
            return (array) ($this->llm)($messages, $inst, $userId);
        }
        return app(\App\Domain\AI\ModuleAutomation\G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'lms_content_ai', 'related_type' => 'course_builder_agent', 'deepseek_tables' => ['lms_course_builder', 'lms_learning_catalog']]);
    }

    /** One call to the LMS's own endpoint, carrying the caller's own token, exactly as the wizard does. @param array<string,mixed> $payload @return array<string,mixed> */
    private function send(string $method, string $uri, array $payload, string $token): array
    {
        if ($this->call !== null) {
            return (array) ($this->call)($method, $uri, $payload, $token);
        }
        $request = Request::create('/api/' . $uri, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload));
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->setJson(new \Symfony\Component\HttpFoundation\InputBag($payload));

        // Controllers read the container's current request, so it is swapped for the call and put back afterwards, the way the HTTP kernel sets it.
        $original = app('request');
        app()->instance('request', $request);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        try {
            $response = app('router')->dispatch($request);
        } finally {
            app()->instance('request', $original);
            \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        }
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : ['status' => false, 'message' => 'The LMS gave an unreadable answer (HTTP ' . $response->getStatusCode() . ').'];
    }
}
