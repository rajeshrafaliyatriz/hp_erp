<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * One front door for the shared engine: a person states what they need, in any words, for any module; the engine finds out
 * whether an agent already does it (and uses it), asks for what is missing, or builds a new read-only agent from the module's
 * REAL tables, tries it on the organisation's real data, and asks permission before it is switched on.
 *
 * Every answer is a run report that says what happened in plain words: the steps, which agents were used (existing or new),
 * which model was asked and how many times, and, when it could not be done, exactly why and what is needed.
 *
 * It writes nothing in a module by itself. The only things it can store are an automation proposal (a file) and, after the
 * person's explicit approval, switching that automation on.
 */
final class G2gEngine
{
    /** Screens that need more than a sentence (a form), so the engine takes the person there with the requirement filled in. */
    private const SCREENS = [
        'g2g:course_builder' => ['/ai/course-agent', 'Open the course agent'],
        'g2g:content_generation' => ['/ai/content-engine', 'Open the content engine'],
        'g2g:assessment_generation' => ['/ai/assessment-engine', 'Open the assessment engine'],
        'g2g:qa_tester' => ['/ai/engine', 'Ask the engine to test the application'],
    ];

    /**
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $llm  module detection (a test replaces it)
     */
    public function __construct(
        private readonly G2gModuleCatalogue $catalogue,
        private readonly G2gRequirementRouter $router,
        private readonly G2gAutomationService $service,
        private readonly G2gAutomationStore $store,
        private readonly CentralAgentRegistry $registry,
        private readonly mixed $llm = null,
        private readonly ?G2gCourseIntent $courses = null,
        private readonly ?G2gQaTester $qa = null,
        private readonly ?G2gChangeService $changes = null,
        private readonly ?G2gTaskAgent $tasks = null,
        private readonly ?G2gIntent $intent = null,
        private readonly ?G2gUnderstanding $understanding = null,
    ) {
    }

    /**
     * @param  array<int,array{question:string,answer:string}>  $answers  answers to earlier questions of THIS request
     * @return array<string,mixed>  the run report
     */
    public function run(string $requirement, ?string $module, array $answers, AiRequestScope $scope, bool $forceBuild = false, ?string $useAgent = null, bool $skipChoice = false): array
    {
        @set_time_limit(240);   // studying a module and the AI calls can take over a minute; the dev server's 60s default would cut it off
        $started = microtime(true);
        G2gAgentAi::resetTrace();
        $inst = $scope->selectedInstituteId;
        $steps = [];
        $requirement = trim($requirement);
        $module = strtolower(trim((string) $module));

        try {
            if ($requirement === '' && $module === '') {
                throw new InvalidArgumentException('Tell me what you need (at least 10 characters).');
            }

            // What does the person MEAN? The model reads the whole requirement; the wording rules below decide only when it cannot say.
            $route = $this->intent?->of($requirement, $inst, $scope->userId);
            $is = static fn (string $name, bool $byWords): bool => $route === null ? $byWords : $route === $name;

            // Is this "test the application and report bugs"? That is the QA tester's job, not a count of a table.
            if ($this->qa !== null && $is('qa_test', G2gQaTester::isRequirement($requirement))) {
                return $this->qaReport($started, $requirement, $module, $scope);
            }

            // 0. Is this "make my courses from my data" (competencies, skills, ...)? That is work for the course autopilot, not a report.
            if ($is('courses', in_array($module, ['', 'competency', 'skills', 'skill', 'lms', 'jobrole'], true)) && $this->courses !== null) {
                $course = $this->courses->decide($requirement, $answers, $scope, $this->llm);
                if ($course !== null) {
                    return $this->courseReport($started, $course, $scope);
                }
            }

            // "Check completed tasks and approve them": its own agent, because it decides on employees' work through the app's approval rules.
            if ($is('task_review', G2gTaskReviewer::wantsReview($requirement))) {
                return $this->reviewReport($started, $requirement, $scope);
            }

            // "Link the daily tasks to job role responsibilities": that is its own agent, not an agent made from one job role.
            if ($is('task_mapping', G2gTaskRoleMapper::wantsMapping($requirement))) {
                return $this->mappingReport($started, $requirement, $scope);
            }

            // "Make an agent from a job role": list the roles that already have the data and the tools, and let the person pick one.
            if ($is('role_agent', G2gJobRoleGrounding::wantsRoleAgent($requirement))) {
                $list = app(G2gRoleAgentBuilder::class)->candidates($scope, $requirement);
                $steps[] = $this->step('Find the job roles', $list['total'] . ' job role(s)' . ($list['department'] ? ' in ' . $list['department'] : '') . ' checked for data (description, tasks, skills) and tools.', true);
                $steps[] = $this->step('Check what is ready', $list['ready'] . ' of them have everything an agent needs. Pick one and the agent is built from it; nothing else has to be typed.', true);

                return $this->report($started, 'role_agents', $list['total'] === 0 ? 'No job roles were found for that.' : 'These job roles can become an agent. Pick one.', 'jobrole', $steps, [], ['role_agents' => $list]);
            }

            // "Do the tasks of the job role X": each recorded task is worked on and reported as completed / partly done / not done, with the reason.
            if ($is('role_tasks', G2gJobRoleGrounding::wantsTasksDone($requirement))) {
                $found = G2gJobRoleGrounding::ground($requirement, $inst)['role'];
                if ($found !== null) {
                    $view = app(G2gRoleTaskDoer::class)->start($scope, $found['id']);
                    $steps[] = $this->step('Find the job role', 'Found the job role "' . $found['name'] . '" and its ' . $view['counts']['total'] . ' tasks in your organisation.', true);
                    $steps[] = $this->step('Do the tasks', 'Each task is worked on, a few at a time. What can be written is written as a draft for you to review; what needs a person or another system is reported as not done, with the reason.', true);

                    return $this->report($started, 'role_tasks', 'Working on the tasks of "' . $found['name'] . '".', 'jobrole', $steps, [], ['role_tasks' => $view]);
                }
            }

            // The person chose an agent that already exists: the work is given to it.
            if ($useAgent !== null && $useAgent !== '') {
                return $this->workWithChosen($started, $useAgent, $requirement, $module, $scope);
            }

            // A published procedure says what to read, what to deliver and what stays with a person, so nothing has to be asked first.
            if ($this->tasks !== null && method_exists($this->tasks, 'followsProcedure') && $this->tasks->followsProcedure($requirement, $scope)) {
                $task = $this->tasks->start($requirement, $scope);
                $steps[] = $this->step('Follow the approved procedure', 'This work has a published ESO, so it is done exactly as that procedure says.', true);

                return $this->report($started, 'task', 'Done by the published procedure.', $module, $steps, [], ['task' => $task]);
            }

            // First say what was understood and what will come back, ask what is unclear, and let the person choose who does it.
            if (! $skipChoice && $this->tasks !== null && ($u = $this->understanding?->of($requirement, $answers, $scope)) !== null) {
                if ($u['questions'] !== []) {
                    $steps[] = $this->step('Understand the requirement', $u['goal'], false);

                    return $this->report($started, 'need_info', 'Before I start, I need to know this.', $module, $steps, [], ['questions' => self::screenQuestions($u['questions'])]);
                }
                $options = app(G2gAgentChooser::class)->candidates($requirement, $scope);
                $steps[] = $this->step('Understand the requirement', $u['goal'], true);
                $steps[] = $this->step('Check the existing agents', $options === [] ? 'No agent of your organisation fits this yet.' : count($options) . ' agent(s) already fit this.', true);

                return $this->report($started, 'choose_agent', 'Check that this is what you meant, then choose who does it.', $module, $steps, [], ['agent_choice' => ['requirement' => $requirement, 'agents' => $options, 'understanding' => $u]]);
            }
            $agreed = $this->understanding?->brief($requirement, $scope) ?? '';

            // A question, or one piece of work to do now: it is answered straight away. The agent that did it is saved for next time.
            if ($route === 'question' && $this->tasks !== null) {
                $task = $this->tasks->start(($agreed === '' ? '' : $agreed . "\n\nRequest: ") . G2gJobRoleGrounding::ground($requirement, $inst)['requirement'], $scope);
                $steps[] = $this->step('Understand the requirement', 'You want an answer or one piece of work, so it is started now. It reads only your organisation\'s data and asks before any change.', true);

                return $this->report($started, 'task', 'Working on it.', $module, $steps, [], ['task' => $task]);
            }

            // Before anything is started: the agents that already fit this requirement are shown first, and the person says whether to use one
            // of them or to make a new agent.
            if (! $skipChoice && $this->tasks !== null) {
                $options = app(G2gAgentChooser::class)->candidates($requirement, $scope);
                if ($options !== []) {
                    $steps[] = $this->step('Check the existing agents', count($options) . ' agent(s) of your organisation already fit this. Pick one to do the work, or make a new agent.', true);

                    return $this->report($started, 'choose_agent', 'These agents can already do this. Pick one, or make a new agent.', $module, $steps, [], ['agent_choice' => ['requirement' => $requirement, 'agents' => $options]]);
                }
            }

            // Making one course, content or assessment has its own screen and agent (the AI's own routes are not task tools).
            // Everything else is work for the general task agent, which uses the application's APIs.
            if ($this->tasks !== null) {
                if ($is('one_course_or_assessment', preg_match('/\b(create|make|generate|build)\b.{0,40}\b(course|assessment|quiz|question paper)s?\b/i', $requirement) === 1)) {
                    $key = preg_match('/assessment|quiz|question paper/i', $requirement) === 1 ? 'g2g:assessment_generation' : 'g2g:course_builder';

                    return $this->useExisting($started, $module, $requirement, ['agent_key' => $key, 'name' => $key === 'g2g:course_builder' ? 'Course Builder Agent' : 'Assessment Agent', 'purpose' => ''], '', $steps, $scope);
                }
                // No agent fits: a new agent is made from the requirement and stored in agent management. It does nothing until the person
                // switches it on; the work then goes to it (use_agent).
                $made = app(G2gRequirementAgent::class)->create($scope, $requirement, $module);
                $steps[] = $this->step('Make the agent', ($made['already_existed'] ? 'An agent for this was already stored: "' : 'A new agent "') . $made['name'] . '" is saved in your agents list (Open all agents).', true);
                $steps[] = $this->step('Permission', $made['status'] === 'deployed' ? 'It is already switched on.' : 'It is not active yet. Switch it on to let it work; it never changes anything without asking.', $made['status'] === 'deployed');

                return $this->report($started, 'agent_created', $made['status'] === 'deployed' ? 'The agent is ready and active. Start the work.' : 'The agent is made. Switch it on, then it does the work.', $module, $steps, [], ['new_agent' => $made + ['requirement' => $requirement]]);
            }

            // 1. Which module is this about?
            if ($module === '') {
                $found = $this->detectModule($requirement, $answers, $inst, $scope->userId);
                if (isset($found['ask'])) {
                    $steps[] = $this->step('Find the module', 'I could not tell which module this is about.', false);

                    return $this->report($started, 'need_info', 'Which module is this about?', '', $steps, [], [
                        'questions' => [['question' => 'Which module is this about?', 'why' => 'So I only look at that module\'s data and agents.', 'options' => $found['ask']]],
                    ]);
                }
                $module = $found['module'];
                if (isset($found['existing'])) {
                    $steps[] = $this->step('Find the module', 'This is about the "' . $this->label($module) . '" module.', true);
                    $steps[] = $this->step('Check the existing agents', 'An agent for this already exists in the shared engine, so no new one is built.', true);
                    $key = 'generated:' . $module;
                    $found = $this->registry->find($key, $inst);

                    return $this->useExisting($started, $module, $requirement, ['agent_key' => $key, 'name' => $found?->name ?? $key, 'purpose' => $found?->purpose ?? ''], 'This agent already does what you need.', $steps, $scope);
                }
                $answers = array_values(array_filter($answers, static fn ($x) => ($x['question'] ?? '') !== 'Which module is this about?'));
                $steps[] = $this->step('Find the module', 'This is about the "' . $this->label($module) . '" module.', true);
            } else {
                $steps[] = $this->step('Module', 'Working inside the "' . $this->label($module) . '" module only.', true);
            }

            // 2. Is there an agent already, must something be asked, or must something be built?
            $routed = $this->router->route($module, $requirement, $answers, $scope, $forceBuild);
            $decision = (string) ($routed['decision'] ?? '');

            if ($decision === 'use_existing') {
                $agent = (array) $routed['agent'];
                $steps[] = $this->step('Check the existing agents', 'Found "' . $agent['name'] . '" which already does this; no new agent is needed.', true);

                return $this->useExisting($started, $module, $requirement, $agent, (string) ($routed['message'] ?? ''), $steps, $scope);
            }

            if ($decision === 'need_info') {
                $steps[] = $this->step('Check what is needed', 'I need a few details before I can do this correctly.', false);

                return $this->report($started, 'need_info', (string) $routed['message'], $module, $steps, [], ['questions' => $routed['questions']]);
            }

            if ($decision === 'suggest') {
                return $this->report($started, 'suggest', (string) $routed['message'], $module, $steps, [], ['suggestions' => $routed['suggestions']]);
            }

            if ($decision === 'proposal') {
                $steps[] = $this->step('Check the existing agents', 'No existing agent covers this, so a new one is designed from the module\'s real tables (' . implode(', ', (array) ($routed['tables'] ?? [])) . ').', true);

                if (isset($routed['change'])) {
                    $this->store->requestChange($inst, (string) $routed['proposal_id'], (array) $routed['change']);
                }

                return $this->tryProposal($started, $module, $requirement, (string) $routed['proposal_id'], (string) ($routed['message'] ?? ''), $steps, $scope);
            }

            $steps[] = $this->step('Decide', 'This cannot be done from what the module holds.', false);

            return $this->report($started, 'cannot', (string) ($routed['message'] ?? 'This cannot be done.'), $module, $steps, [], ['next' => 'Describe the requirement with the words used on the module\'s own screens, or pick a different module.']);
        } catch (Throwable $e) {
            $steps[] = $this->step('Stopped', $this->plainReason($e), false);

            return $this->report($started, 'failed', $this->plainReason($e), $module, $steps, [], ['next' => $this->nextFor($e)]);
        }
    }

    /**
     * The person said yes: approve the proposal, switch it on, and run it on the real data. Needs the preview to have worked
     * (the store refuses otherwise).
     *
     * @return array<string,mixed>
     */
    public function approveAndRun(string $id, AiRequestScope $scope): array
    {
        @set_time_limit(240);   // studying a module and the AI calls can take over a minute; the dev server's 60s default would cut it off
        $started = microtime(true);
        G2gAgentAi::resetTrace();
        $inst = $scope->selectedInstituteId;
        $steps = [];

        try {
            $a = $this->store->find($inst, $id) ?? throw new InvalidArgumentException('No such automation in this organisation.');
            $module = (string) $a['module'];
            $this->store->approve($inst, $id, $scope->userId);
            $steps[] = $this->step('Permission', 'You approved it, so it can be switched on.', true);
            foreach ($this->replaced($inst, $module, $id) as $old) {
                $this->store->destroy($inst, $old, $scope->userId);
                $steps[] = $this->step('Replace the old agent', "The earlier agent of this module ({$old}) was archived.", true);
            }
            $this->store->activate($inst, $id, $scope->userId);
            $steps[] = $this->step('Add to the shared engine', 'Saved as agent "generated:' . $module . '"; it now appears in the agent list for this organisation.', true);
            $result = $this->service->run($module, $scope);
            $steps[] = $this->step('Run on real data', (string) ($result['summary'] ?? ''), (bool) ($result['ok'] ?? false));

            $wanted = (array) ($a['requested_change'] ?? []);
            if ($wanted !== [] && $this->changes !== null) {
                $change = $this->changes->propose($id, (string) $wanted['table'], (string) $wanted['column'], $wanted['value'], (array) $wanted['where'], $scope);
                $preview = $this->changes->preview($id, $change['id'], $scope);
                $count = (int) $preview['count'];
                $ok = $count > 0 && ! $preview['too_many'];
                $steps[] = $this->step('Find the records to change', $preview['too_many'] ? 'More than ' . G2gChangeService::MAX_ROWS . ' records match; describe a narrower set.' : "{$count} record(s) match.", $ok);
                if ($ok) {
                    return $this->report($started, 'needs_approval', "{$count} record(s) of {$change['table']} would get {$change['column']} = \"{$change['value']}\". Nothing is written yet.", $module, $steps, $this->agentsOf($a, 'new'), [
                        'result' => $result,
                        'change' => ['automation_id' => $id, 'change_id' => $change['id'], 'table' => $change['table'], 'column' => $change['column'], 'value' => (string) $change['value'], 'count' => $count, 'sample_ids' => $preview['sample_ids']],
                        'permission' => "Write to these {$count} record(s)? The old values are saved, so you can undo it.",
                    ]);
                }

                return $this->report($started, 'cannot', $count === 0 ? 'No record matches, so there is nothing to change.' : 'Too many records match to change at once.', $module, $steps, $this->agentsOf($a, 'new'), ['result' => $result, 'next' => 'Say which records more exactly.']);
            }

            $answer = $this->answerFrom((string) ($a['blueprint']['instruction'] ?? ''), $result, $inst, $scope->userId);

            return $this->report($started, 'answered', (string) ($result['summary'] ?? 'Done.'), $module, $steps, $this->agentsOf($a, 'new'), ['result' => $result, 'automation_id' => $id, 'answer' => $answer]);
        } catch (Throwable $e) {
            $steps[] = $this->step('Stopped', $this->plainReason($e), false);

            return $this->report($started, 'failed', $this->plainReason($e), '', $steps, [], ['next' => $this->nextFor($e)]);
        }
    }

    /**
     * The person said yes to filing the bugs a test run found.
     *
     * @return array<string,mixed>
     */
    public function fileBugs(string $qaId, AiRequestScope $scope): array
    {
        @set_time_limit(180);
        $started = microtime(true);
        G2gAgentAi::resetTrace();
        $steps = [];

        try {
            if ($this->qa === null) {
                throw new InvalidArgumentException('The QA tester is not available here.');
            }
            $r = $this->qa->fileTickets($qaId, $scope, request());
            $new = array_filter($r['tickets'], static fn ($t) => ! $t['existing']);
            $steps[] = $this->step('Permission', 'You approved it, so the bugs are sent to the development team.', true);
            $steps[] = $this->step('File the tickets', count($new) . ' new ticket(s) filed, ' . (count($r['tickets']) - count($new)) . ' already open.', true);
            $numbers = implode(', ', array_filter(array_column($r['tickets'], 'ticket_no')));

            return $this->report($started, 'answered', "Done. Ticket(s): {$numbers}. The development team can pick them up from the Support Queue.", (string) $r['module'], $steps, [$this->qaAgent()], [
                'qa' => $r, 'action' => ['label' => 'Open the tickets', 'href' => '/module/crm/support/tickets'],
            ]);
        } catch (Throwable $e) {
            $steps[] = $this->step('Stopped', $this->plainReason($e), false);

            return $this->report($started, 'failed', $this->plainReason($e), '', $steps, [], ['next' => 'Check that you may add tickets in Sales & Marketing > Support, then try again.']);
        }
    }

    /**
     * The administrator said yes to a course automation: store the requirement, switch the autopilot on, start the first cycle.
     *
     * @param array<string,mixed> $spec source, requirement, filters, language
     * @return array<string,mixed>
     */
    public function approveCourseAutomation(array $spec, AiRequestScope $scope, bool $runNow = true): array
    {
        @set_time_limit(120);
        $started = microtime(true);
        G2gAgentAi::resetTrace();
        $steps = [];

        try {
            if ($this->courses === null) {
                throw new InvalidArgumentException('Course automation is not available here.');
            }
            $r = $this->courses->approve($spec, $scope, $runNow);
            $steps[] = $this->step('Permission', 'You approved it, so the course autopilot for your ' . strtolower((string) ($r['status']['source_label'] ?? 'data')) . ' is switched on.', true);
            $steps[] = $this->step('Save the requirement', 'Your words and the filters are stored; only what you asked for is made.', true);
            $go = (array) ($r['started'] ?? []);
            $steps[] = $this->step('Start the first course', ! $runNow ? 'Not started now; the scheduler makes the first one within 5 minutes.'
                : (! empty($go['started']) || ! empty($go['ran_here']) ? 'The first course is being prepared now, one item after another.' : (string) ($go['reason'] ?? 'The first cycle could not start.')), $runNow ? (! empty($go['started']) || ! empty($go['ran_here'])) : true);
            $src = \App\Services\Lms\Builder\CourseSources\CourseSources::get((string) $spec['source']);

            return $this->report($started, 'answered', 'Done. Courses are now made one after another for your ' . strtolower($src->label()) . '. Open the progress screen to watch them appear.', $src->key(), $steps,
                $this->courses->agents($src, $scope), ['course_automation_started' => true, 'action' => ['label' => 'Watch the progress', 'href' => '/ai/competency-autopilot?source=' . $src->key()]]);
        } catch (Throwable $e) {
            $steps[] = $this->step('Stopped', $this->plainReason($e), false);

            return $this->report($started, 'failed', $this->plainReason($e), '', $steps, [], ['next' => $this->nextFor($e)]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------

    /**
     * What to tell the person about a course requirement: a question when a name is unclear, or the plan with real counts and the
     * agents that do the work, and a request for permission. Nothing has been switched on at this point.
     *
     * @param array<string,mixed> $course the answer of G2gCourseIntent::decide
     * @return array<string,mixed>
     */
    private function courseReport(float $started, array $course, AiRequestScope $scope): array
    {
        $steps = [$this->step('Understand the requirement', 'This asks for courses to be made automatically from your own data, so it is handled by the course autopilot.', true)];
        $module = (string) ($course['source'] ?? ($course['plan']['source'] ?? ''));

        if (($course['kind'] ?? '') === 'need_info') {
            $steps[] = $this->step('Check the names', 'Something you named is not in your data exactly as written; I will not guess it.', false);

            return $this->report($started, 'need_info', 'I need to be sure which one you mean.', $module, $steps, [], ['questions' => $course['questions']]);
        }

        $p = (array) $course['plan'];
        $steps[] = $this->step('Find the data', "Your {$p['source_label']}: {$p['total']} record(s) match, {$p['done']} already have a course, {$p['todo']} still need one.", $p['total'] > 0);
        $existing = count(array_filter((array) $p['agents'], static fn ($a) => $a['origin'] === 'existing'));
        $steps[] = $this->step('Check the agents', "{$existing} of " . count((array) $p['agents']) . ' agents that do this work already exist in the shared engine, so they are used and nothing new is built.', $existing === count((array) $p['agents']));

        if ($p['total'] === 0) {
            return $this->report($started, 'cannot', "Nothing in your {$p['source_label']} matches that, so there is nothing to make courses from.", $module, $steps, (array) $p['agents'], ['next' => 'Describe it with the department or category names used in the module.']);
        }
        if ($p['todo'] === 0) {
            return $this->report($started, 'answered', "Every one of those {$p['source_label']} already has a course.", $module, $steps, (array) $p['agents'], ['course_automation' => $p]);
        }
        if ($p['already_asked'] && $p['enabled']) {
            $steps[] = $this->step('Already running', 'This requirement is already switched on; the courses are being made in turn.', true);

            return $this->report($started, 'answered', "This is already being done: {$p['done']} of {$p['total']} are ready, one more is prepared every 5 minutes.", $module, $steps, (array) $p['agents'], [
                'course_automation' => $p, 'action' => ['label' => 'Watch the progress', 'href' => '/ai/competency-autopilot?source=' . $p['source']],
            ]);
        }

        return $this->report($started, 'needs_approval', "I can make a draft course for each of the {$p['todo']} {$p['source_label']} that has none, one after another.", $module, $steps, (array) $p['agents'], [
            'course_automation' => $p,
            'permission' => "Switch it on? Each course is a DRAFT that only you can publish. It takes about {$p['todo']} cycles of 5 minutes (more if the AI model's daily limit is reached).",
        ]);
    }

    /** @return array<string,mixed> the agent is saved; nothing is approved here */
    private function reviewReport(float $started, string $requirement, AiRequestScope $scope): array
    {
        if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
            throw new InvalidArgumentException('Only an administrator can set up the task check agent.');
        }
        $reviewer = app(G2gTaskReviewer::class);
        $agent = $reviewer->ensureAgent($scope, $requirement);
        try {
            $s = $reviewer->preview($scope);
            $clear = count(array_filter($s['preview'], static fn ($p) => $p['decision'] === 'approve'));
            $checked = $this->step('Check the work', count($s['preview']) . " task(s) checked: {$clear} meet the task, " . (count($s['preview']) - $clear) . ' need something more.', true);
            $message = $s['preview'] === [] ? 'No completed task is waiting for approval.' : 'Read the result of the check, then approve the clear ones. Nothing has been approved yet.';
        } catch (\Throwable $e) {
            $s = $reviewer->status($scope);
            $checked = $this->step('Check the work', 'The check could not run: ' . mb_substr($e->getMessage(), 0, 200), false);
            $message = 'The tasks could not be checked just now. Press "Check again" in a little while.';
        }
        $steps = [
            $this->step('Understand the requirement', 'You want completed tasks checked: approve the ones that meet the task, keep the others pending and give the reason.', true),
            $this->step('Find the data', "{$s['waiting']} completed task(s) are not approved yet.", true),
            $this->step('Choose the agent', '"' . $agent['name'] . '" is built for exactly this: it reads each task and what was submitted, and approves through your own approval screen\'s rules.', true),
            $checked,
        ];

        return $this->report($started, 'task_review', $message, 'task-management', $steps,
            [['key' => 'agentic:' . $agent['id'], 'name' => $agent['name'], 'origin' => $agent['already_existed'] ? 'existing' : 'new', 'job' => 'Approves clear completed tasks and keeps the others pending with a reason.']], ['task_review' => $s]);
    }

    /** @return array<string,mixed> the agent is saved and the real counts are shown; no task is changed here */
    private function mappingReport(float $started, string $requirement, AiRequestScope $scope): array
    {
        if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
            throw new InvalidArgumentException('Only an administrator can set up the task mapping agent.');
        }
        $mapper = app(G2gTaskRoleMapper::class);
        $agent = $mapper->ensureAgent($scope, $requirement);
        $s = $mapper->status($scope);
        $steps = [
            $this->step('Understand the requirement', 'You want the daily tasks people add in the calendar linked to the official tasks of their job role.', true),
            $this->step('Find the data', "{$s['total']} tasks: {$s['linked']} already linked, {$s['unlinked']} not linked ({$s['without_role']} of these belong to people with no job role tasks).", $s['total'] > 0),
            $this->step('Make the agent', ($agent['already_existed'] ? 'The agent "' . $agent['name'] . '" is already saved for your organisation.' : 'The agent "' . $agent['name'] . '" is saved in your agents list.') . ' No task has been changed.', true),
        ];

        return $this->report($started, 'task_mapping', 'Check the suggested links below, then switch the agent on for new tasks.', 'task-management', $steps,
            [['key' => 'agentic:' . $agent['id'], 'name' => $agent['name'], 'origin' => $agent['already_existed'] ? 'existing' : 'new', 'job' => 'Links daily tasks to job role tasks.']], ['task_mapping' => $s]);
    }

    /** @return array<string,mixed> */
    private function qaReport(float $started, string $requirement, string $module, AiRequestScope $scope): array
    {
        // A module is tested alone only when the person is on it or names it; otherwise the whole application, batch by batch.
        if ($module === '') {
            $module = G2gQaTester::namedModule($requirement, $this->qa->routes());
        }
        $r = $this->qa->run($module === '' ? null : $module, $scope, request());
        $bugs = count($r['bugs']);
        $steps = [
            $this->step('Use the QA tester agent', 'It opens the application\'s real screens (their read APIs) with your login. It does not click in a browser or submit forms.', true),
            $this->step('Test', "{$r['tested']} of {$r['available']} screen APIs tested: {$r['passed']} passed, {$bugs} failed, " . count($r['slow']) . ' slow, ' . count($r['not_tested']) . ' need a filter or a permission.', true),
        ];
        $message = $bugs === 0
            ? "No server errors in the {$r['tested']} screen APIs tested." . ($r['tested'] < $r['available'] ? ' Run it again to test the next ones.' : '')
            : "{$bugs} bug(s) found in the {$r['tested']} screen APIs tested.";

        return $this->report($started, $bugs === 0 ? 'answered' : 'needs_approval', $message, $module, $steps, [$this->qaAgent()], ['qa' => $r] + ($bugs === 0 ? [] : [
            'permission' => "Report these to the development team? One support ticket is filed per bug (a bug already open is not filed twice).",
        ]));
    }

    /** @return array{key:string,name:string,origin:string,job:string} */
    private function qaAgent(): array
    {
        return ['key' => 'g2g:qa_tester', 'name' => 'QA Tester Agent', 'origin' => 'existing', 'job' => 'Tests the screens as you and files the bugs after your permission.'];
    }

    /** @return array<int,string> ids of the automations already on for this module, which switching a new one on replaces */
    private function replaced(int $inst, string $module, string $newId): array
    {
        return array_values(array_map(static fn ($x) => (string) $x['id'], array_filter(
            $this->store->all($inst),
            static fn ($x) => $x['id'] !== $newId && $x['module'] === $module && in_array($x['status'], ['active', 'paused'], true)
        )));
    }

    /** @param array<string,mixed> $agent @param array<int,array<string,mixed>> $steps @return array<string,mixed> */
    private function useExisting(float $started, string $module, string $requirement, array $agent, string $why, array $steps, AiRequestScope $scope): array
    {
        $key = (string) $agent['agent_key'];
        $agents = [['key' => $key, 'name' => (string) $agent['name'], 'origin' => 'existing', 'job' => (string) ($agent['purpose'] ?? '')]];

        if (str_starts_with($key, 'generated:')) {
            $result = $this->service->run(substr($key, 10), $scope);
            $steps[] = $this->step('Run the existing agent', (string) ($result['summary'] ?? ''), (bool) ($result['ok'] ?? false));

            $answer = $this->answerFrom($requirement, $result, $scope->selectedInstituteId, $scope->userId);
            if ($answer !== null) {
                $steps[] = $this->step('Answer', 'Worked out from the figures the agent read.', true);
            }

            return $this->report($started, 'answered', (string) ($result['summary'] ?? $why), $module, $steps, $agents, ['result' => $result, 'answer' => $answer]);
        }

        [$href, $label] = self::SCREENS[$key] ?? ['/ai/agent-engine', 'Open the agent list'];
        $steps[] = $this->step('Hand over', 'This agent needs a few choices (for example the department), so it opens with your requirement already filled in.', true);

        return $this->report($started, 'open_screen', $why !== '' ? $why : 'This agent already does what you need.', $module, $steps, $agents, [
            'action' => ['label' => $label, 'href' => $href . (isset(self::SCREENS[$key]) ? '?requirement=' . rawurlencode($requirement) : '')],
        ]);
    }

    /** @param array<int,array<string,mixed>> $steps @return array<string,mixed> */
    private function tryProposal(float $started, string $module, string $requirement, string $id, string $why, array $steps, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $a = $this->store->find($inst, $id) ?? throw new InvalidArgumentException('The proposal could not be read back.');
        $agents = $this->agentsOf($a, 'new');
        $change = (array) ($a['requested_change'] ?? []);
        $steps[] = $this->step('Design a new agent', count($agents) . ' small agent(s) designed; ' . ($change === [] ? 'it reports from your data.' : 'it can change data, but only after you see the records and approve.') . ' Nothing is switched on yet.', true);

        $report = $this->service->preview($id, $scope);
        $steps[] = $this->step('Try it on your real data', (string) ($report['summary'] ?? ''), (bool) ($report['ok'] ?? false));

        if (! ($report['ok'] ?? false)) {
            return $this->report($started, 'cannot', 'The new agent could not read any data for this organisation: ' . (string) ($report['summary'] ?? ''), $module, $steps, $agents, ['next' => 'Pick another module, or check that this organisation has data there.', 'result' => $report]);
        }

        $answer = $this->answerFrom($requirement, $report, $inst, $scope->userId);
        if ($answer !== null) {
            $steps[] = $this->step('Answer', 'Worked out from the figures the new agent read.', true);
        }

        return $this->report($started, 'needs_approval', $why !== '' ? $why : 'Here is what I would build. It works on your real data.', $module, $steps, $agents, [
            'automation_id' => $id, 'result' => $report, 'answer' => $answer,
            'permission' => ($change === []
                ? 'Switch this agent on? It will be saved in the shared engine so you and others can use it again.'
                : "Switch this agent on? Next you will see exactly which records of {$change['table']} would get {$change['column']} = \"{$change['value']}\"; nothing is written until you approve that too.")
                . ($this->replaced($inst, $module, $id) === [] ? '' : ' It replaces the agent already switched on for this module (the old one is archived).'),
        ]);
    }

    /** @param array<int,array{question:string,answer:string}> $answers @return array{module?:string,existing?:string,ask?:array<int,array{id:string,label:string}>} */
    private function detectModule(string $requirement, array $answers, int $inst, int $userId): array
    {
        // Finding the modules means reading the application's routes (several seconds); the answer only changes when the application does, so it is kept for an hour.
        $modules = \Illuminate\Support\Facades\Cache::remember('g2g_engine_modules_v1', 3600, function () use ($inst) {
            $out = [];
            foreach ($this->catalogue->modules($inst) as $m) {
                $out[$m['module']] = $m['label'];
            }

            return $out;
        });
        $text = $requirement;
        foreach ($answers as $a) {
            if (isset($modules[strtolower(trim((string) ($a['answer'] ?? '')))])) {
                return ['module' => strtolower(trim((string) $a['answer']))];
            }
            $text .= ' ' . (string) ($a['answer'] ?? '');
        }
        $list = [];
        foreach ($modules as $k => $label) {
            $list[] = "{$k}: {$label}";
        }
        // Agents this organisation already switched on (generated earlier): if one already does the request it is used, not rebuilt.
        $active = [];
        foreach ($this->store->all($inst) as $a) {
            if (($a['status'] ?? '') === 'active') {
                $active[(string) $a['module']] = mb_substr((string) ($a['blueprint']['instruction'] ?? ''), 0, 200);
            }
        }
        $have = [];
        foreach ($active as $m => $instruction) {
            $have[] = "{$m}: {$instruction}";
        }
        $messages = [
            ['role' => 'system', 'content' => 'You choose which module of a business application a request belongs to. Return only JSON: {"module":"<key>","existing":"<module key of an existing agent>"} using ONLY keys from the lists. "module" may be "" when it is not clear. Set "existing" ONLY when one of the already-built agents clearly does exactly what is asked (same data, same kind of report), otherwise "". The request may be in any language.'],
            ['role' => 'user', 'content' => "Modules:\n" . implode("\n", $list) . "\n\nAlready-built agents (module: what it does):\n" . ($have === [] ? '(none)' : implode("\n", $have)) . "\n\nRequest: " . mb_substr($text, 0, 1500)],
        ];
        $ai = $this->llm !== null
            ? (array) ($this->llm)($messages, $inst, $userId)
            : app(G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'engine_module', 'deepseek_tables' => []]);
        $key = strtolower(trim((string) ($ai['module'] ?? '')));
        $existing = strtolower(trim((string) ($ai['existing'] ?? '')));
        if (isset($active[$existing])) {
            return ['module' => $existing, 'existing' => $existing];
        }
        if (isset($modules[$key])) {
            return ['module' => $key];
        }

        $options = [];
        foreach ($modules as $k => $label) {
            $options[] = ['id' => $k, 'label' => $label];
        }

        return ['ask' => $options];
    }

    /**
     * The answer to what the person asked, in their own words, worked out from the figures the agent really read (counts and
     * breakdowns only, never a record's content). Null when the model is unavailable: the report still shows the data.
     *
     * @param array<string,mixed> $report
     */
    private function answerFrom(string $requirement, array $report, int $inst, int $userId): ?string
    {
        if (! ($report['ok'] ?? false) || trim($requirement) === '') {
            return null;
        }
        $figures = [];
        foreach ((array) ($report['tables'] ?? []) as $t) {
            $figures[] = ['table' => $t['name'], 'total_records' => $t['total'], 'breakdown_by' => $t['breakdown']['by'] ?? null, 'breakdown' => $t['breakdown']['values'] ?? [], 'missing_values' => array_slice((array) ($t['missing'] ?? []), 0, 6)];
        }
        $messages = [
            ['role' => 'system', 'content' => 'You answer a business question using ONLY the figures given, which were read from the organisation\'s own database. Return only JSON: {"answer":""}. '
                . 'Answer the question directly in 1 to 3 short sentences, with the exact numbers. A breakdown value "(empty)" means the record has no value in that column. '
                . 'If the figures cannot answer the question fully, say exactly what they do show and what is missing. Never invent a number or name. Reply in the language of the question.'],
            ['role' => 'user', 'content' => 'Question: ' . mb_substr($requirement, 0, 800) . "\nFigures: " . json_encode($figures, JSON_UNESCAPED_UNICODE)],
        ];
        try {
            $ai = $this->llm !== null
                ? (array) ($this->llm)($messages, $inst, $userId)
                : app(G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'engine_answer', 'deepseek_tables' => []]);
        } catch (Throwable) {
            return null;
        }
        $a = trim(strip_tags((string) ($ai['answer'] ?? '')));

        return $a === '' ? null : mb_substr($a, 0, 600);
    }

    /** @param array<string,mixed> $automation @return array<int,array<string,mixed>> */
    private function agentsOf(array $automation, string $origin): array
    {
        return array_map(static fn ($x) => ['key' => 'generated:' . ($automation['module'] ?? ''), 'name' => (string) ($x['name'] ?? ''), 'origin' => $origin, 'job' => (string) ($x['responsibility'] ?? '')], (array) ($automation['blueprint']['agents'] ?? []));
    }

    private function label(string $module): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $module));
    }

    /** @return array{label:string,detail:string,ok:bool} */
    private function step(string $label, string $detail, bool $ok): array
    {
        return ['label' => $label, 'detail' => $detail, 'ok' => $ok];
    }

    private function plainReason(Throwable $e): string
    {
        $m = $e->getMessage();
        if (preg_match('/timed out|cURL error 28/i', $m)) {
            return 'The AI model did not answer in time. Nothing was changed.';
        }
        if (preg_match('/quota|429|exceeded/i', $m)) {
            return 'The AI model\'s daily limit is used up, so I cannot think about this right now. Nothing was changed.';
        }
        if ($e instanceof \App\Domain\AI\Support\AiNotConfiguredException) {
            return 'No AI model is set up for this organisation. Nothing was changed.';
        }

        return $e instanceof InvalidArgumentException || $e instanceof \RuntimeException ? $m : 'Something went wrong while doing this. Nothing was changed.';
    }

    private function nextFor(Throwable $e): string
    {
        $m = $e->getMessage();
        if (preg_match('/timed out|cURL error 28/i', $m)) {
            return 'Try again in a minute.';
        }
        if (preg_match('/quota|429|exceeded/i', $m)) {
            return 'Try again later, or an administrator can switch the model in AI Stack.';
        }

        return 'Change the requirement and try again.';
    }

    /**
     * @param array<int,array<string,mixed>> $steps
     * @param array<int,array<string,mixed>> $agents
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    /** The work goes to the agent the person picked: its own brief and the requirement, through the general task agent (which asks before any change). @return array<string,mixed> */
    private function workWithChosen(float $started, string $key, string $requirement, string $module, AiRequestScope $scope): array
    {
        $d = $this->registry->find($key, $scope->selectedInstituteId);
        if ($d === null) {
            throw new InvalidArgumentException('That agent is not available to your organisation.');
        }
        if (! $d->available) {
            throw new InvalidArgumentException('That agent is not switched on yet. Switch it on in "Open all agents", then use it.');
        }
        $steps = [$this->step('Use the agent', 'The work goes to "' . $d->name . '".', true)];
        if (str_starts_with($key, 'g2g:')) {
            return $this->useExisting($started, $module, $requirement, ['agent_key' => $key, 'name' => $d->name, 'purpose' => $d->purpose], '', $steps, $scope);
        }
        if ($this->tasks === null) {
            throw new RuntimeException('Agents cannot be given work here yet.');
        }
        $agreed = $this->understanding?->brief($requirement, $scope) ?? '';
        $requirement = G2gJobRoleGrounding::ground($requirement, $scope->selectedInstituteId)['requirement'];
        $brief = 'You are "' . $d->name . '". ' . mb_substr($d->purpose, 0, 380) . ' Use only this application\'s real data; never invent; ask before you add or change anything; end with what was done and what was not, with the reason.';
        $task = $this->tasks->start($brief . ($agreed === '' ? '' : "\n" . $agreed) . "\n\nRequest: " . mb_substr($requirement, 0, 1400), $scope);
        $steps[] = $this->step('Start the work', 'The agent is working on your requirement. It asks before it changes anything.', true);

        return $this->report($started, 'task', 'Working on it.', $module, $steps, [], ['task' => $task]);
    }

    private function report(float $started, string $status, string $message, string $module, array $steps, array $agents, array $extra = []): array
    {
        $calls = G2gAgentAi::$trace;
        $models = array_values(array_unique(array_map(static fn ($c) => trim(($c['provider'] ?? '') . ' ' . ($c['model'] ?? '')), $calls)));

        return array_merge([
            'status' => $status, 'message' => $message, 'module' => $module, 'steps' => $steps, 'agents' => $agents,
            'agent_summary' => [
                'existing' => count(array_filter($agents, static fn ($a) => $a['origin'] === 'existing')),
                'new' => count(array_filter($agents, static fn ($a) => $a['origin'] === 'new')),
            ],
            'model' => ['calls' => count($calls), 'used' => $models, 'waited_seconds' => round(array_sum(array_map(static fn ($c) => (int) ($c['ms'] ?? 0), $calls)) / 1000, 1)],
            'seconds' => round(microtime(true) - $started, 1),
        ], $extra);
    }
    /** The screen reads each option as {id, label}; with no option it shows a box to type in. */
    public static function screenQuestions(array $questions): array
    {
        return array_map(static function (array $q): array {
            $options = array_map(static fn ($o) => ['id' => (string) $o, 'label' => (string) $o], array_values((array) ($q['options'] ?? [])));
            unset($q['options']);

            return $options === [] ? $q : $q + ['options' => $options];
        }, $questions);
    }

}
