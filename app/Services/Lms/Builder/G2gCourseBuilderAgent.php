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

        $raw = $this->ask($this->messages($requirement, (string) $department->department, $jobrole, $goals, $modules, $lessons, $questions, $language), $inst, $scope->userId);
        $plan = $this->sanitize($raw, $departmentId, $jobrole === '' ? null : $jobrole, $modules, $lessons, $questions);
        if ($language !== '') {
            $plan['language'] = $language;   // the person's choice wins over what the AI says
        }
        $plan['department_name'] = (string) $department->department;
        $plan['learning_goals'] = $goals;

        return ['status' => 'plan', 'plan' => $plan, 'message' => 'Here is the course I would build. Nothing has been created yet.'];
    }

    /**
     * Writes the approved plan through the LMS endpoints. @param array<string,mixed> $plan @return array<string,mixed>
     */
    public function create(array $plan, AiRequestScope $scope, string $token): array
    {
        $inst = $scope->selectedInstituteId;
        $plan = $this->sanitize($plan, (int) ($plan['department_id'] ?? 0), $plan['jobrole'] ?? null, self::MAX_MODULES, self::MAX_LESSONS, self::MAX_QUESTIONS);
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
        $ai = app(DeepSeekService::class);
        if (! $ai->isConfigured()) {
            throw new RuntimeException('The AI is not configured (DEEPSEEK_API_KEY is not set).');
        }

        return $ai->chatJson($messages, [
            'meter' => ['module' => 'lms_content_ai', 'institute' => $inst, 'related_type' => 'course_builder_agent', 'user_id' => $userId],
            'model' => app(ModuleDeepSeekModel::class)->modelFor('lms_content_ai', $inst, ['lms_course_builder', 'lms_learning_catalog']),
        ]);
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
