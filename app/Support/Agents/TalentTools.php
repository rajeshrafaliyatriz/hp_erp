<?php

namespace App\Support\Agents;

/** Hiring, joining and leaving, as the Talent screens show them. Read only. */
final class TalentTools extends Module
{
    public const KEY = 'talent';

    public const TITLE = 'Talent';

    public const ABOUT = 'Hiring pipeline and open positions, internal job openings, employees being onboarded, exits (offboarding) and one\'s own interviews to take.';

    public const LIKE = 'how far along are we with the new people';

    public const RECORDS = 'hiring, onboarding, offboarding or interviews';

    public const GLOSSARY = ', bharti = recruitment';

    public const WORDS = 'how far .{0,30}new (?:people|joiners?|hires?)|bharti\\w*|(?:who is )?leaving (?:us|the (?:company|organi[sz]ation))|recruit\w*|hiring|candidates?|applicants?|open (?:positions?|jobs?|vacanc\w*)|job (?:openings?|postings?)|vacanc(?:y|ies)|pipeline|talent|on-?board\w*|off-?board\w*|exits?(?![a-z])|resignations?|notice period|interviews?|ભરતી[\p{L}\p{M}]*|ઇન્ટરવ્યૂ[\p{L}\p{M}]*';

    public const LABELS = ['talent_summary' => 'Hiring and talent summary', 'onboarding_list' => 'Onboarding', 'offboarding_list' => 'Offboarding', 'internal_jobs' => 'Internal job openings', 'my_interviews' => 'My interviews'];

    public const PAGES = [
        '/module/talent-management/talent-dashboard' => 'Talent Dashboard', '/module/talent-management/recruitment' => 'Recruitment', '/module/talent-management/onboarding' => 'Onboarding', '/module/talent-management/offboarding' => 'Offboarding',
    ];

    protected const ASKS = [
        'my_interviews' => 'interviews?|ઇન્ટરવ્યૂ',
        'onboarding_list' => 'on-?board\w*',
        'offboarding_list' => 'leaving|off-?board\w*|exits?|resignations?|notice period',
        'internal_jobs' => 'internal jobs?|job (?:openings?|postings?)|vacanc\w*|open jobs?',
        'talent_summary' => 'bharti\w*|recruit\w*|hiring|candidates?|applicants?|pipeline|talent|open positions?|ભરતી',
    ];

    protected const ASIDE = 'notice|period|(?:on|i|is|are|ni|us)(?![a-z])|being|who|bharti|leaving|internal|job|jobs|open|openings?|positions?|summary|dashboard|status|cases?|list|my|take|have|to|upcoming|leaving|information|mahiti|માહિતી';

    public static function may(Scope $scope, string $tool): bool
    {
        return in_array($tool, ['my_interviews', 'internal_jobs'], true) || self::others($scope);
    }

    public static function definitions(): array
    {
        return [
            self::tool('talent_summary', 'Open positions, candidates, the hiring pipeline by stage.'),
            self::tool('onboarding_list', 'New employees being onboarded and their progress.', self::searchField()),
            self::tool('offboarding_list', 'Employees leaving: resignation, last working day.', self::searchField()),
            self::tool('internal_jobs', 'Job openings for internal movement.'),
            self::tool('my_interviews', 'Interviews the user has to take.', self::searchField()),
        ];
    }

    public static function guidance(): array
    {
        return ['Hiring, candidates, pipeline: talent_summary. Joining: onboarding_list. Leaving: offboarding_list. Openings for staff: internal_jobs. The user\'s interviews: my_interviews.'];
    }

    public static function agents(Scope $scope): array
    {
        return [['name' => 'Talent Desk', 'role' => 'Hiring, joining, leaving', 'blurb' => 'Shows the hiring pipeline, who is being onboarded, who is leaving and your interviews.',
            'can' => self::others($scope) ? ['Hiring summary', 'Onboarding', 'Offboarding', 'Internal openings'] : ['Internal openings', 'Your interviews'],
            'prompts' => self::others($scope) ? ['Hiring summary', 'Who is being onboarded?'] : ['Internal job openings', 'My interviews']]];
    }

    public static function chips(Scope $scope): array
    {
        return self::others($scope) ? [['label' => 'Hiring', 'text' => 'Hiring summary']] : [['label' => 'Openings', 'text' => 'Internal job openings']];
    }

    protected function talentSummary(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('talent/dashboard');
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $d = $body['data'] ?? [];
        $k = $d['kpis'] ?? [];
        $stages = $d['pipeline']['stages'] ?? [];

        return $this->reply([], 'Hiring and talent, as the Talent Dashboard shows it.', 'Talent Dashboard પ્રમાણે.', [
            self::stats(['Open positions' => $k['open_positions'] ?? '-', 'Candidates' => $k['candidates'] ?? '-', 'Onboarding' => $k['onboarding'] ?? '-', 'Offboarding' => $k['offboarding'] ?? '-', 'Internal moves' => $k['mobility'] ?? '-']),
            $stages ? self::table('Hiring pipeline', ['Stage' => 'label', 'Count' => 'value'], $stages) : null,
        ]);
    }

    protected function onboardingList(array $args, string $question): array
    {
        $found = $this->pages('onboarding/journeys', [], 'data', 'pagination.last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }

        return $this->journeys($args, $found['rows'], 'Onboarding', 'employee_id', ['Employee' => 'name', 'Position' => 'position', 'Department' => 'department', 'Joining' => fn ($r) => self::day((string) ($r['joining_date'] ?? '')), 'Stage' => 'stage_label', 'Status' => 'status_label', 'Tasks done' => fn ($r) => (int) ($r['task_completed'] ?? 0).'/'.(int) ($r['task_total'] ?? 0)], 'employee being onboarded', 'employees being onboarded');
    }

    protected function offboardingList(array $args, string $question): array
    {
        $found = $this->pages('offboarding/cases', [], 'data', 'pagination.last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }

        return $this->journeys($args, $found['rows'], 'Offboarding', 'employee.id', ['Employee' => fn ($r) => (string) ($r['employee']['name'] ?? ''), 'Department' => 'department', 'Type' => 'exitType', 'Status' => 'status', 'Notice' => fn ($r) => self::day((string) ($r['noticeDate'] ?? '')), 'Last working day' => fn ($r) => self::day((string) ($r['lastWorkingDay'] ?? ''))], 'exit case', 'exit cases');
    }

    private function journeys(array $args, array $rows, string $title, string $idKey, array $columns, string $one, string $many): array
    {
        $labels = [];
        if (isset($args['person']) && ($person = $this->who($args, false))) {
            $rows = array_filter($rows, fn ($r) => (int) data_get($r, $idKey) === $person['id']);
            $labels[] = $person['name'];
        }
        $rows = array_values($rows);
        $n = count($rows);
        if (! $n) {
            return $this->reply($labels, "No {$one} is recorded.", 'આવી કોઈ નોંધ નથી.');
        }

        return $this->reply($labels, '**'.self::many($n, $one, $many).'**.'.$this->shown($n), "**{$n}** {$title}.".$this->shown($n), [self::table($title, $columns, $rows)]);
    }

    protected function internalJobs(array $args, string $question): array
    {
        $found = $this->pages('mobility/jobs', [], 'data', 'last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No internal job opening is listed.', 'કોઈ internal job opening નથી.');
        }

        return $this->reply([], '**'.self::many($n, 'internal opening').'**.', "**{$n} internal opening**.", [
            self::table('Internal openings', ['Title' => 'title', 'Department' => 'department', 'Location' => 'location', 'Vacancies' => 'vacancies', 'Posted' => fn ($r) => self::day((string) ($r['posted_on'] ?? '')), 'Last date' => fn ($r) => self::day((string) ($r['deadline'] ?? '')), 'Status' => 'status'], $rows)]);
    }

    protected function myInterviews(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('me/talent/interviews');
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data']['interviews'] ?? [];
        $due = (int) ($body['data']['counts']['feedback_due'] ?? 0);
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'You have no interview to take.', 'તમારે કોઈ interview લેવાનું નથી.');
        }

        return $this->reply([], '**'.self::many($n, 'interview').'**'.($due ? ", {$due} waiting for your feedback." : '.'), "**{$n} interview**".($due ? ", {$due} નો feedback બાકી." : '.'), [
            self::table('My interviews', ['Candidate' => 'candidate_name', 'Job' => 'job_title', 'Date' => fn ($r) => self::day((string) ($r['date'] ?? '')), 'Time' => 'time', 'Status' => 'status'], $rows)]);
    }
}
