<?php

namespace App\Support\Agents;

/** Competencies of a job role, gaps, certifications, assessments. Read only, as the Capability screens show them. */
final class CompetencyTools extends Module
{
    public const KEY = 'competency';

    public const TITLE = 'Competency';

    public const ABOUT = 'Competencies and skills of a job role, what an employee still lacks, certifications and their expiry, assessment campaigns.';

    public const LIKE = 'what do I still have to learn for my role';

    public const RECORDS = 'competencies, skills, gaps, certifications or assessments';

    public const GLOSSARY = ', kaushalya = skill';

    public const WORDS = 'competenc(?:y|ies)|capabilit(?:y|ies)|skills?(?![a-z])|skill ?gaps?|gaps?(?![a-z])|certifications?|certificates? (?:expir\w*|of employees)|assessments?|framework|કૌશલ્ય[\p{L}\p{M}]*|સ્કિલ[\p{L}\p{M}]*';

    public const WEAK = 'certificates?(?![a-z])|expir(?:ing|ed|y)';

    protected const ASIDE = 'ગેપ|gap|gaps|batavo|બતાવો|મારા|competenc\w*|skills?|library|list|master|status|campaigns?|employees?|show|need|what|competency';

    public const LABELS = ['capability_gap' => 'Competencies and gaps of an employee', 'certification_list' => 'Certifications', 'competency_list' => 'Competency library', 'assessment_status' => 'Assessment campaigns'];

    public const PAGES = [
        '/module/talent-management/certifications' => 'Certifications', '/module/talent-management/employee-profiles' => 'Employee Profiles', '/module/capability-intelligence/competency-library' => 'Competencies', '/module/lms/assessments' => 'Competency Assessments',
    ];

    public const PERSON = 'capability_gap';

    protected const ASKS = [
        'certification_list' => 'certifications?|certificates?|expir\w*',
        'assessment_status' => 'assessments?',
        'competency_list' => '(?:competenc(?:y|ies)|skills?) (?:library|list|master)|(?:list|all) (?:of )?(?:competenc(?:y|ies)|skills?)|how many (?:competenc(?:y|ies)|skills?)',
        'capability_gap' => 'gaps?|competenc(?:y|ies)|capabilit(?:y|ies)|skills?|કૌશલ્ય|સ્કિલ',
    ];

    protected const STATES = ['expired' => 'expired|over', 'expiring' => 'expiring|about to expire|expire soon'];

    public static function may(Scope $scope, string $tool): bool
    {
        return in_array($tool, ['capability_gap', 'certification_list'], true) || self::others($scope);
    }

    public static function definitions(): array
    {
        return [
            self::tool('capability_gap', 'Competencies of one employee\'s job role (the user when nobody is named) and what is below the required level.', self::searchField()),
            self::tool('certification_list', 'Certifications of employees and when they expire.', self::searchField() + ['status' => ['type' => 'string', 'enum' => ['expired', 'expiring']]]),
            self::tool('competency_list', 'The competency library of the organisation.'),
            self::tool('assessment_status', 'Assessment campaigns and how much is completed.'),
        ];
    }

    public static function guidance(): array
    {
        return ['Skills, competencies or gaps of a person: capability_gap. Certificates: certification_list. The library itself: competency_list. Assessments: assessment_status.'];
    }

    public static function agents(Scope $scope): array
    {
        return [['name' => 'Capability Desk', 'role' => 'Competencies and certificates', 'blurb' => 'Shows what a job role needs, where the gaps are and which certificates run out.',
            'can' => self::others($scope) ? ['Gaps of an employee', 'Certifications', 'Competency library', 'Assessments'] : ['Your competencies and gaps', 'Your certifications'],
            'prompts' => ['Show my competency gaps', 'My certifications']]];
    }

    public static function chips(Scope $scope): array
    {
        return [['label' => 'My skill gaps', 'text' => 'Show my competency gaps']];
    }

    protected function capabilityGap(array $args, string $question): array
    {
        $person = $this->who($args);
        $me = $this->isMe($person);
        if (! $me && ! self::others($this->scope)) {
            return $this->ownOnly();
        }
        [$status, $body] = $this->scope->get('competency/gap', ['user_id' => $person['id']]);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data']['competencies'] ?? [];
        $labels = [$person['name']];
        if (! $rows) {
            return $this->reply($labels, 'No competency is set for this employee\'s job role, so there is no gap to work out.', 'આ કર્મચારીના job role માટે કોઈ competency નક્કી નથી, એટલે gap ગણી શકાતો નથી.');
        }
        $rated = count(array_filter($rows, fn ($r) => ($r['measured_level'] ?? null) !== null && $r['measured_level'] !== ''));
        $below = count(array_filter($rows, fn ($r) => (float) ($r['gap'] ?? 0) > 0));
        $n = count($rows);
        // an unrated competency is no gap of zero
        $note = $rated < $n ? $this->t(' '.($n - $rated).' are not assessed yet, so nothing is known about them.', ' '.($n - $rated).' ની હજી આકારણી થઈ નથી.') : '';

        return $this->reply($labels, '**'.self::many($n, 'competency', 'competencies').'** for the job role, '.$rated.' assessed, '.$below.' below the required level.'.$note,
            "Job role માટે **{$n} competency**, {$rated} ની આકારણી થઈ છે, {$below} જરૂરી સ્તરથી નીચે.".$note, [
                self::table('Competencies', ['Competency' => 'competency_name', 'Required' => 'required_proficiency', 'Measured' => fn ($r) => ($r['measured_level'] ?? '') === '' || $r['measured_level'] === null ? 'Not assessed' : $r['measured_level'],
                    'Gap' => fn ($r) => (float) ($r['gap'] ?? 0) > 0 ? self::number($r['gap']) : '-', 'Mandatory' => fn ($r) => ! empty($r['is_mandatory']) ? 'Yes' : 'No'], $rows)]);
    }

    protected function certificationList(array $args, string $question): array
    {
        $person = isset($args['person']) ? $this->who($args, false) : null;
        $others = self::others($this->scope);
        if ($person && ! $this->isMe($person) && ! $others) {
            return $this->ownOnly();
        }
        // the register of everybody's certificates is for these roles; everybody else has their own
        $others = $others && $this->scope->is('admin', 'hr', 'executive', 'auditor', 'reporting_manager', 'department_head');
        $mine = $this->isMe($person) || ! $others;
        if ($mine) {
            [$status, $body] = $this->scope->get('competency/my-certifications');
            if ($status !== 200) {
                return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
            }
            $rows = $body['data'] ?? [];
        } else {
            $found = $this->pages('competency/certifications', [], 'data', 'pagination.last_page', 100);
            if (! isset($found['rows'])) {
                return $this->denied($found);
            }
            $rows = $found['rows'];
        }
        $labels = [$mine ? $this->t('your own', 'તમારા પોતાના') : ($person ? $person['name'] : $this->t('everybody', 'બધા'))];
        if ($person && ! $mine) {
            $rows = array_filter($rows, fn ($r) => (int) ($r['user_id'] ?? 0) === $person['id']);
        }
        $days = fn ($r) => isset($r['days_to_expiry']) && $r['days_to_expiry'] !== null ? (int) $r['days_to_expiry'] : null;
        if (($args['status'] ?? '') === 'expired') {
            $rows = array_filter($rows, fn ($r) => $days($r) !== null && $days($r) < 0);
            $labels[] = $this->t('expired', 'મુદત વીતી');
        } elseif (($args['status'] ?? '') === 'expiring') {
            $rows = array_filter($rows, fn ($r) => $days($r) !== null && $days($r) >= 0 && $days($r) <= 90);
            $labels[] = $this->t('expiring within 90 days', '90 દિવસમાં પૂરા થતા');
        }
        $rows = array_values($rows);
        $n = count($rows);
        $note = $mine && ! $others ? $this->onlyMine($question, ! $n) : '';
        if (! $n) {
            return $this->reply($labels, 'No certification matches this.'.$note, 'આવું કોઈ certification નથી.'.$note);
        }

        return $this->reply($labels, '**'.self::many($n, 'certification').'**.'.$note.$this->shown($n), "**{$n} certification**.".$note.$this->shown($n), [
            self::table('Certifications', ($mine || $person ? [] : ['Employee' => 'employee_name', 'Department' => 'department']) + ['Certification' => 'name', 'Status' => 'status_label', 'Issued' => fn ($r) => self::day((string) ($r['issued_date'] ?? '')), 'Expires' => fn ($r) => self::day((string) ($r['expiry_date'] ?? ''))], $rows)]);
    }

    protected function competencyList(array $args, string $question): array
    {
        $found = $this->pages('competency-library/competency-list', [], 'data', 'pagination.last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No competency is in the library.', 'Library માં કોઈ competency નથી.');
        }
        $types = self::tally($rows, 'competency_type');

        return $this->reply([], '**'.self::many($n, 'competency', 'competencies').'** in the library.'.$this->shown($n), "Library માં **{$n} competency**.".$this->shown($n), [
            count($types) > 1 ? self::bars('Competencies by type', array_slice($types, 0, 12, true)) : null,
            self::table('Competencies', ['Code' => 'code', 'Competency' => 'name', 'Type' => 'competency_type', 'Category' => 'category', 'Department' => 'department', 'Status' => 'status'], $rows)]);
    }

    protected function assessmentStatus(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('competency/assessment-cycles');
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No assessment campaign is set up.', 'કોઈ assessment campaign નથી.');
        }

        return $this->reply([], '**'.self::many($n, 'assessment campaign').'**.', "**{$n} assessment campaign**.", [
            self::table('Assessment campaigns', ['Campaign' => 'name', 'Framework' => 'framework_name', 'Type' => 'type', 'People' => 'participants', 'Completed' => fn ($r) => self::percent((float) ($r['completion'] ?? 0)), 'Status' => 'status', 'Date' => 'date'], $rows)]);
    }
}
