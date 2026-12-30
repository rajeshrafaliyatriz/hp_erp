<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Improvement\ActiveRules;
use App\Domain\AI\Improvement\RunLog;
use App\Services\Ai\Improvement\CourseIntentTarget;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\CourseSources\CourseSource;
use App\Services\Lms\Builder\CourseSources\CourseSources;
use App\Services\Lms\Builder\G2gCompetencyAutopilot;

/**
 * "Make my courses from my data": a requirement such as "generate a course for every skill of the Sales department" is not a
 * report to read, it is course-making work that has to run item by item, on a schedule, by agents.
 *
 * What this does, and the order it does it in:
 *   1. a cheap check on the words (any language) decides whether the requirement is about courses at all - if not, the model is
 *      never asked and the normal engine carries on;
 *   2. the model is handed ONLY real things (the modules that can feed courses, and the real departments / categories of this
 *      organisation) and says which module the person means and how to narrow it;
 *   3. every name it returns is looked up in those real lists; a name that does not exist is never guessed or dropped (dropping
 *      would widen the work to courses nobody asked for) - the person is asked to pick instead;
 *   4. the answer is a plan with real counts and the agents that will do the work, and nothing starts until an administrator says yes.
 *
 * Writing nothing here: switching on (approve) stores the requirement in the autopilot's own file; the courses are made, as
 * drafts, by the autopilot cycle through the Course Builder team.
 */
final class G2gCourseIntent
{
    /** The agents that do the work, in the order they work. They already exist in the registry; they are used, not rebuilt. */
    /** More records than this with no department named: ask whether all of them are meant. */
    private const SCOPE_ASK_OVER = 30;
    private const SCOPE_QUESTION = 'You did not name a department.';

    /** @param array<int,array{question:string,answer:string}> $answers */
    private function scopeAsked(array $answers): bool
    {
        foreach ($answers as $a) {
            if (str_starts_with((string) ($a['question'] ?? ''), self::SCOPE_QUESTION)) {
                return true;
            }
        }

        return false;
    }

    private const TEAM = ['g2g:course_builder', 'g2g:course_outline', 'g2g:course_lesson_writer', 'g2g:course_quiz_writer'];

    /**
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $llm  the AI call (a test replaces it)
     * @param (callable(CourseSource):G2gCompetencyAutopilot)|null $autopilot  builds the autopilot of a source (a test replaces it)
     */
    public function __construct(private readonly CentralAgentRegistry $registry, private readonly mixed $llm = null, private readonly mixed $autopilot = null)
    {
    }

    /** True when the words are about making courses, in English, Hindi or Gujarati. Only then is the model asked at all. */
    public static function looksLikeCourseWork(string $text): bool
    {
        return preg_match('/course|curricul|training|learning path|lesson|કોર્સ|ટ્રેનિંગ|ટ્રેઇનિંગ|તાલીમ|કોર્ષ|कोर्स|प्रशिक्षण|ट्रेनिंग|पाठ्यक्रम/iu', $text) === 1;
    }

    /** @return array<string,mixed>|null a plan input when the text quotes the exact name of one job role of this organisation */
    private function quotedJobRole(string $text, int $inst, ?CourseSource $jobRoles): ?array
    {
        if (preg_match('/job\s*role|\brole\b/i', $text) !== 1 || preg_match_all('/["\x{201C}\x{2018}]([^"\x{201D}\x{2019}]{3,200})["\x{201D}\x{2019}]/u', $text, $m) < 1) {
            return null;
        }
        $roles = ($jobRoles ?? new \App\Services\Lms\Builder\CourseSources\JobRoleSource())->filterOptions($inst)['jobrole']['options'] ?? [];
        foreach ($m[1] as $quoted) {
            $hits = array_values(array_filter($roles, static fn ($o) => mb_strtolower(trim((string) $o['label'])) === mb_strtolower(trim($quoted))));
            if ($hits !== []) {
                return ['source' => 'jobrole', 'filters' => ['jobrole' => (string) $hits[0]['label']], 'language' => '', 'reason' => 'named job role'];
            }
        }

        return null;
    }

    /**
     * @param array<int,array{question:string,answer:string}> $answers
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $llm  overrides the AI call (a test)
     * @return array<string,mixed>|null  null = not course-making work; otherwise kind need_info (questions) or plan
     */
    public function decide(string $requirement, array $answers, AiRequestScope $scope, ?callable $llm = null): ?array
    {
        $text = $requirement;
        foreach ($answers as $a) {
            $text .= ' ' . (string) ($a['answer'] ?? '');
        }
        if (! self::looksLikeCourseWork($text)) {
            return null;
        }
        $inst = $scope->selectedInstituteId;
        $sources = CourseSources::all();
        // A job role named in quotes that exists exactly is understood without the model: the model call is the slow part.
        $ai = $this->quotedJobRole($text, $inst, $sources['jobrole'] ?? null);
        if ($ai === null) {
            $catalog = [];
            foreach ($sources as $key => $src) {
                $lines = [];
                foreach ($src->filterOptions($inst) as $fk => $f) {
                    $lines[] = "    filter \"{$fk}\" ({$f['label']}), allowed values: " . ($f['options'] === [] ? '(none)' : implode(' | ', array_slice(array_map(static fn ($o) => (string) $o['label'], $f['options']), 0, 250)) . (count($f['options']) > 250 ? ' | ... (' . count($f['options']) . ' in all; if the request names one that is not shown, write its name exactly as the request does)' : ''));
                }
                $catalog[] = "- {$key}: {$src->describe()}" . ($lines === [] ? '' : "\n" . implode("\n", $lines));
            }
            $answered = '';
            foreach ($answers as $a) {
                $answered .= 'Q: ' . trim((string) ($a['question'] ?? '')) . "\nA: " . trim((string) ($a['answer'] ?? '')) . "\n";
            }
            $messages = [
                ['role' => 'system', 'content' => ActiveRules::apply((string) config('ai.improvement.directory'), 'people_competency', $inst, CourseIntentTarget::KEY, self::basePrompt())],
                ['role' => 'user', 'content' => "Modules:\n" . implode("\n", $catalog) . "\n\nRequest: " . mb_substr($requirement, 0, 1200) . ($answered !== '' ? "\nEarlier questions and answers:\n{$answered}" : '')],
            ];
            $ai = $this->ask($messages, $inst, $scope->userId, $llm);
            if ($llm === null && $this->llm === null) {
                RunLog::record((string) config('ai.improvement.directory'), 'people_competency', $inst, CourseIntentTarget::KEY, (string) $messages[1]['content'], $ai);
            }
        }
        $key = strtolower(trim((string) ($ai['source'] ?? '')));
        if (! isset($sources[$key])) {
            return null;
        }
        $src = $sources[$key];

        // Every filter the model named must be a real value of this organisation; one that is not is asked about, never skipped.
        $options = $src->filterOptions($inst);
        $filters = [];
        $questions = [];
        foreach ((array) ($ai['filters'] ?? []) as $fk => $value) {
            $value = trim((string) (is_array($value) ? '' : $value));
            if ($value === '') {
                continue;
            }
            if (! isset($options[$fk])) {
                continue;   // not a filter this module has: it cannot narrow anything, and it will not be shown as if it did
            }
            $id = $this->resolve($options[$fk]['options'], $value);
            if ($id === null) {
                $questions[] = ['question' => "I could not find {$options[$fk]['label']} \"{$value}\" in your {$src->label()}. Which one do you mean?", 'why' => 'So I only make courses for what you asked.',
                    'options' => array_slice($options[$fk]['options'], 0, 80), 'field' => $fk];
                continue;
            }
            $filters[$fk] = $id;
        }
        // What the person picked when asked ("Which department?") is applied exactly as picked; the model is never trusted to carry it over.
        foreach ($answers as $a) {
            $picked = trim((string) ($a['answer'] ?? ''));
            foreach ($options as $fk => $f) {
                foreach ($f['options'] as $o) {
                    if ($picked !== '' && ((string) $o['id'] === $picked || mb_strtolower((string) $o['label']) === mb_strtolower($picked))) {
                        $filters[$fk] = (string) $o['id'];
                        $questions = array_values(array_filter($questions, static fn ($q) => ($q['field'] ?? '') !== $fk));
                    }
                }
            }
        }
        if ($questions !== []) {
            return ['kind' => 'need_info', 'questions' => $questions, 'source' => $key];
        }

        // Nothing narrowed it down and it is a lot of records: ask once whether that is really what is meant. Only asked when it matters
        // (a module that waits for a requirement, a department list to choose from, more than SCOPE_ASK_OVER records), and never twice.
        if ($filters === [] && $src->key() !== 'competency' && isset($options['department']) && $options['department']['options'] !== [] && ! $this->scopeAsked($answers)) {
            $count = $this->plan($src, trim($requirement), [], '', $scope)['total'];
            if ($count > self::SCOPE_ASK_OVER) {
                return ['kind' => 'need_info', 'source' => $key, 'questions' => [[
                    'question' => self::SCOPE_QUESTION . " {$count} {$src->label()} would each get a course. All of them, or only one department?",
                    'why' => 'So only the courses you really want are made. You can add another department later.', 'field' => 'department',
                    'options' => array_merge([['id' => '__all__', 'label' => "All departments ({$count})"]], array_slice($options['department']['options'], 0, 250)),
                ]]];
            }
        }
        $language = $this->language((string) ($ai['language'] ?? ''));

        return ['kind' => 'plan', 'plan' => $this->plan($src, trim($requirement), $filters, $language, $scope)];
    }

    /**
     * What switching this on would do, from the real data: how many items it covers, how many already have a course, which come
     * first, who does the work, and whether the same requirement is already being worked on.
     *
     * @param array<string,string> $filters
     * @return array<string,mixed>
     */
    public function plan(CourseSource $src, string $requirement, array $filters, string $language, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $pilot = $this->pilot($src);
        $p = $pilot->preview($inst, $filters);
        $options = $src->filterOptions($inst);
        $labels = [];
        foreach ($filters as $k => $v) {
            $label = (string) $v;
            foreach ((array) ($options[$k]['options'] ?? []) as $o) {
                if ((string) $o['id'] === (string) $v) {
                    $label = (string) $o['label'];
                }
            }
            $labels[] = ['name' => (string) ($options[$k]['label'] ?? $k), 'value' => $label];
        }
        $s = $pilot->settings($inst);
        $same = false;
        foreach ((array) $s['jobs'] as $j) {
            if (($j['filters'] ?? []) == $filters) {
                $same = true;
            }
        }

        return [
            'source' => $src->key(), 'source_label' => $src->label(), 'noun' => $src->noun(), 'requirement' => mb_substr($requirement, 0, 600), 'filters' => $filters, 'filter_labels' => $labels,
            'language' => $language, 'total' => $p['total'], 'done' => $p['done'], 'todo' => $p['todo'], 'sample' => $p['sample'],
            'already_asked' => $same, 'enabled' => (bool) $s['enabled'], 'agents' => $this->agents($src, $scope),
            'pace' => 'One course is prepared every 5 minutes, one ' . $src->noun() . ' after another. The AI model\'s daily allowance can slow this down; a course that fails is tried again later, then left for a person. Every course stays a draft until you publish it.',
        ];
    }

    /**
     * The agents that will do the work and whether each already exists in the shared engine. Nothing is created here: the course
     * team is part of the engine; an agent that is missing is reported as missing, never pretended.
     *
     * @return array<int,array{key:string,name:string,origin:string,job:string}>
     */
    public function agents(CourseSource $src, AiRequestScope $scope): array
    {
        $out = [];
        // find() rebuilds every agent each time it is called: list them once and look the five up in that.
        $byKey = [];
        foreach ($this->registry->all($scope->selectedInstituteId) as $d) {
            $byKey[$d->key] = $d;
        }
        foreach (array_merge(['g2g:course_autopilot:' . $src->key()], self::TEAM) as $key) {
            $d = $byKey[$key] ?? null;
            $out[] = ['key' => $key, 'name' => $d?->name ?? $key, 'origin' => $d !== null ? 'existing' : 'missing', 'job' => $d?->purpose ?? 'Not registered in the engine.'];
        }

        return $out;
    }

    /**
     * The administrator said yes: store the requirement, switch the autopilot on, and (optionally) start the first cycle now.
     * The autopilot re-checks every filter itself, so a made-up value cannot get in through here either.
     *
     * @param array<string,mixed> $spec source, requirement, filters, language
     * @return array<string,mixed>
     */
    public function approve(array $spec, AiRequestScope $scope, bool $runNow): array
    {
        $src = CourseSources::get((string) ($spec['source'] ?? ''));
        $pilot = $this->pilot($src);
        $status = $pilot->configure(['enabled' => true, 'job' => [
            'requirement' => (string) ($spec['requirement'] ?? ''), 'filters' => (array) ($spec['filters'] ?? []), 'language' => (string) ($spec['language'] ?? ''),
        ]], $scope);
        $started = $runNow ? $pilot->start($scope->selectedInstituteId, $scope) : null;

        return ['status' => $status, 'started' => $started];
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function pilot(CourseSource $src): G2gCompetencyAutopilot
    {
        return $this->autopilot !== null ? ($this->autopilot)($src) : new G2gCompetencyAutopilot(null, null, $src);
    }

    /** @param array<int,array{id:string,label:string}> $options */
    private function resolve(array $options, string $value): ?string
    {
        $v = mb_strtolower(trim($value));
        foreach ($options as $o) {
            if (mb_strtolower((string) $o['label']) === $v || (string) $o['id'] === $value) {
                return (string) $o['id'];
            }
        }
        $near = array_values(array_filter($options, static fn ($o) => str_contains(mb_strtolower((string) $o['label']), $v) || str_contains($v, mb_strtolower((string) $o['label']))));

        return count($near) === 1 ? (string) $near[0]['id'] : null;   // two near matches is a question, not a guess
    }

    private function language(string $asked): string
    {
        $asked = trim($asked);
        foreach ((array) config('lms.languages', []) as $l) {
            if (mb_strtolower((string) $l) === mb_strtolower($asked)) {
                return (string) $l;
            }
        }

        return '';
    }

    /** @param array<int,array{role:string,content:string}> $messages @return array<string,mixed> */
    private function ask(array $messages, int $inst, int $userId, ?callable $override): array
    {
        $llm = $override ?? $this->llm;

        // A model failure is left to the engine, which turns it into a plain sentence; the requirement is never quietly handled some other way.
        return $llm !== null
            ? (array) $llm($messages, $inst, $userId)
            : app(G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'course_intent', 'deepseek_tables' => []]);
    }

    /** The instructions before any approved improvement rules. */
    public static function basePrompt(): string
    {
        return 'You decide whether a request asks for COURSES TO BE MADE AUTOMATICALLY from the records of one module (one course for every competency, every skill, all the skills of a department, ...). '
                    . 'Return only JSON: {"source":"<key or empty>","filters":{"<filter>":"<allowed value>"},"language":"","reason":""}. '
                    . 'Set "source" ONLY to a key from the list, and only when the request is about making courses from that module\'s own records (all of them, each of them, or a group of them). '
                    . 'A request for ONE course on one topic ("create a course on Excel") is NOT this: leave "source" empty. A request to build the course(s) for one named job role, or to do the tasks of a job role, IS this: source "jobrole" with the filter "jobrole" set to that role\'s name. A question, a report or a count is NOT this: leave it empty. '
                    . 'Put a filter only when the request narrows the work (for example one department or one category), and copy its value EXACTLY from that filter\'s allowed values; never invent a value. '
                    . '"language" only when the request names the language the courses must be in (for example Hindi or Gujarati). The request may be in any language.';
    }
}
