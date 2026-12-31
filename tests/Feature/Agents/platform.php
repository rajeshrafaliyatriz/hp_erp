<?php

// php tests/Feature/Agents/platform.php <organisation> : Organization, Competency, Talent, Learning and Agentic AI answers against SQL and the
// ERP's own totals. One organisation per run. Read only; the model is never asked. Prints counts, never a name.
require __DIR__.'/boot.php';

use Illuminate\Support\Facades\DB;

$org = (int) ($argv[1] ?? 6);
$me = someone($org, 'administrator');
actAs($me);
$ask = function (string $question) {
    $r = chat($question);

    return TestModel::$asked ? ['text' => 'THE MODEL WAS ASKED', 'blocks' => []] + $r : $r;
};
$count = fn (array $r, string $what) => preg_match('/\*\*(\d+) (?:'.$what.')/u', $r['text'], $m) ? (int) $m[1] : (preg_match('/\n(?:No |You have no )/', $r['text']) ? 0 : -1);
$api = function (string $path, array $query = []) {
    [$status, $body] = scope()->get($path, $query);

    return $status === 200 ? $body : [];
};

$n = DB::table('hrms_departments')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->count();
check("Departments = SQL ({$n})", $count($ask('list of departments'), 'departments?') === $n);
$n = count($api('org-locations', ['status' => 'all'])['data'] ?? []);
check("Centres = the ERP ({$n})", $count($ask('list of centres'), 'centres?') === $n);
check('Organisation profile is shown or said empty', preg_match('/profile/i', $ask('organisation profile')['text']) === 1);
$n = (int) ($api('competency-library/competency-list', ['per_page' => 100])['pagination']['total'] ?? -2);
check("Competency library = the ERP ({$n})", $count($ask('competency library'), 'competenc') === $n);
$n = (int) ($api('competency/certifications', ['per_page' => 100])['pagination']['total'] ?? -2);
check("Certifications = the ERP ({$n})", $count($ask('show all certifications'), 'certifications?') === $n);
$n = count($api('competency/gap', ['user_id' => $me])['data']['competencies'] ?? []);
$r = $ask('show my competency gaps');
check("My competencies = the ERP ({$n})", $n === 0 ? str_contains($r['text'], 'No competency') : $count($r, 'competenc') === $n);
$n = count($api('competency/assessment-cycles')['data'] ?? []);
check("Assessment campaigns = the ERP ({$n})", $count($ask('assessment status'), 'assessment campaigns?') === $n);
$r = $ask('hiring summary');
$kpis = $api('talent/dashboard')['data']['kpis'] ?? [];
$shown = array_column(block($r, 'stats')['items'] ?? [], 'value', 'label');
check('Hiring figures = the Talent Dashboard', $kpis && ($shown['Open positions'] ?? '') === (string) $kpis['open_positions'] && ($shown['Candidates'] ?? '') === (string) $kpis['candidates']);
$n = (int) ($api('onboarding/journeys', ['per_page' => 100])['pagination']['total'] ?? -2);
check("Onboarding = the ERP ({$n})", $count($ask('onboarding list'), 'employees? being onboarded') === $n);
$n = (int) ($api('offboarding/cases', ['per_page' => 100])['pagination']['total'] ?? -2);
check("Offboarding = the ERP ({$n})", $count($ask('offboarding cases'), 'exit cases?') === $n);
$n = (int) ($api('mobility/jobs', ['per_page' => 100])['total'] ?? -2);
check("Internal openings = the ERP ({$n})", $count($ask('internal job openings'), 'internal openings?') === $n);
$n = count($api('me/talent/interviews')['data']['interviews'] ?? []);
check("My interviews = the ERP ({$n})", $count($ask('my interviews'), 'interviews?') === $n);
$stats = $api('lmsAssignment/stats')['data'] ?? [];
$n = count($api('lmsAssignment')['data'] ?? []);
check("Assigned training = the ERP ({$n})", $count($ask('learning assignments'), 'assignments?') === $n);
$n = (int) ($stats['overdue'] ?? -2);
check("Overdue training = the ERP's own count ({$n})", $count($ask('overdue trainings'), 'assignments?') === $n);
$n = (int) ($api('lms/courses/kpis')['data']['total_courses'] ?? -2);
check("Courses = the ERP ({$n})", $count($ask('list of courses'), 'courses?') === $n);
$n = count($api('lms/sessions')['data'] ?? []);
check("Sessions = the ERP ({$n})", $count($ask('upcoming training sessions'), 'sessions?') === $n);
$n = count($api('lms/learning/certificates', ['scope' => 'all'])['data'] ?? []);
check("Course certificates = the ERP ({$n})", $count($ask('course certificates'), 'certificates?') === $n);
$n = (int) ($api('agentic/agents', ['per_page' => 100])['pagination']['total'] ?? -2);
$r = $ask('list of ai agents');
check("AI agents = the ERP ({$n})", $count($r, 'agents?') === $n);
check('No prompt or setting of an agent is shown', ! preg_match('/system_prompt|temperature|endpoint/i', json_encode($r['blocks'])));
$n = count($api('agentic/runs', ['per_page' => 200])['data'] ?? []);
check("Agent runs = the ERP ({$n})", $count($ask('agent run log'), 'runs?') === $n);

$employee = someone($org, 'employee');
if ($employee) {
    actAs($employee);
    // an employee gets what their own menu shows, no more
    foreach (['organization_profile' => 'organisation profile', 'agent_runs' => 'agent run log', 'talent_summary' => 'hiring summary'] as $tool => $q) {
        $may = App\Support\Agents\Modules::of($tool)::may(scope(), $tool);
        $r = chat($q, [['tool' => $tool]]);
        check('An employee '.($may ? 'has this page, or the ERP says no' : 'is refused').": {$tool}", $may ? ($r['text'] ?? '') !== '' : ! $r['blocks']);
    }
    $n = count($api('competency/my-certifications')['data'] ?? []);
    $r = chat('show all certifications');
    check("An employee sees only their own certifications ({$n})", $count($r, 'certifications?') === $n && str_contains($r['text'], 'your own'));
    $own = DB::table('tbluser')->where('id', $employee)->value('id');
    $rows = block(chat('learning assignments'), 'table')['rows'] ?? [];
    check('An employee sees only their own training', count(array_unique(array_column($rows, 0))) <= 1);
}
finish("platform {$org}");
