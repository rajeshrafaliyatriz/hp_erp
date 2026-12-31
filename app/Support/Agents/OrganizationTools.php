<?php

namespace App\Support\Agents;

/** The organisation itself: its profile, departments with their heads, and centres. Read only. */
final class OrganizationTools extends Module
{
    public const KEY = 'organization';

    public const TITLE = 'Organization';

    public const ABOUT = 'The organisation\'s profile, its departments with their heads and number of employees, and its centres or office locations.';

    public const LIKE = 'who is in charge of the stores section';

    public const RECORDS = 'the organisation, its departments or centres';

    public const GLOSSARY = ', vibhag na vada = department head, shakha = branch';

    public const WORDS = 'vibhag na vada|department heads?|heads? of (?:the )?(?:departments?|\w+ department)|(?:list|number) of (?:departments|centres?|centers?|branches)|departments? list|how many (?:departments|centres|centers|branches)|sub ?departments?|centres?(?![a-z])|centers?(?![a-z])|branch(?:es)?(?![a-z])|office locations?|organi[sz]ation(?:al)? (?:profile|details?|information|structure)|company (?:profile|details?|name|address)|registered address|વિભાગના વડા|શાખા[\p{L}\p{M}]*|કંપની(?:ની)? (?:વિગત|માહિતી)';

    public const LABELS = ['organization_profile' => 'Organisation profile', 'department_list' => 'Departments and their heads', 'center_list' => 'Centres'];

    public const PAGES = [
        '/module/organizational-management/organization-setup/organization-profile' => 'Organization Profile',
        '/module/organizational-management/organization-setup/department-management' => 'Department Management',
        '/module/organizational-management/organization-setup/centers' => 'Centers',
    ];

    protected const ASKS = [
        'center_list' => 'cent(?:re|er)s?|branch(?:es)?|office locations?|shakha|શાખા',
        'organization_profile' => 'organi[sz]ation(?:al)? (?:profile|details?|information)|company (?:profile|details?|name|address)|registered address|કંપની',
        'department_list' => 'departments?|vibhag\w*|વિભાગ',
    ];

    protected const ASIDE = 'organi[sz]ation\w*|company|profile|details?|information|head|heads|vada|sub|list|structure|name|address|registered|office|locations?|kon|who|che|chhe|our|વડા|વિગત|માહિતી';

    public static function may(Scope $scope, string $tool): bool
    {
        return self::others($scope);
    }

    public static function definitions(): array
    {
        return [
            self::tool('organization_profile', 'Name, address and contact of the organisation.'),
            self::tool('department_list', 'Departments with their head and number of employees.', self::departmentField()),
            self::tool('center_list', 'Centres or office locations.'),
        ];
    }

    public static function guidance(): array
    {
        return ['Departments and their heads: department_list. Company details: organization_profile. Centres, branches: center_list.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::others($scope) ? [['name' => 'Organisation Desk', 'role' => 'Departments and profile', 'blurb' => 'Shows departments with their heads, the company profile and centres.',
            'can' => ['Departments and heads', 'Organisation profile', 'Centres'], 'prompts' => ['List of departments with their heads', 'Organisation profile']]] : [];
    }

    public static function chips(Scope $scope): array
    {
        return self::others($scope) ? [['label' => 'Department heads', 'text' => 'Department heads list']] : [];
    }

    protected function organizationProfile(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('organization/profile');
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $p = (array) ($body['data']['profile'] ?? []);
        $fields = ['Legal name' => 'legal_name', 'Type' => 'organization_type', 'Industry' => 'industry', 'Employees (as filled)' => 'employee_count', 'Work week' => 'work_week', 'E-mail' => 'email', 'Mobile' => 'mobile_no', 'Website' => 'website', 'Registered address' => 'registered_address'];
        $rows = [];
        foreach ($fields as $label => $key) {
            if (($value = trim((string) (is_scalar($p[$key] ?? null) ? $p[$key] : ''))) !== '') {
                $rows[] = ['field' => $label, 'value' => $value];
            }
        }
        if (! $rows) {
            return $this->reply([], 'The organisation profile is not filled in yet.', 'Organisation profile હજી ભરેલી નથી.');
        }

        return $this->reply([], 'Organisation profile.', 'Organisation ની વિગત.', [self::table('Profile', ['Detail' => 'field', 'Value' => 'value'], $rows)]);
    }

    protected function departmentList(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('departments-management', ['status' => 'active']);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $all = $body['departments'] ?? [];
        $names = array_column($all, 'department', 'id');
        $rows = $all;
        $labels = [];
        if (isset($args['department'])) {
            $in = array_flip($this->departmentIds($args['department']));
            $rows = array_filter($rows, fn ($r) => isset($in[(int) $r['id']]) || isset($in[(int) ($r['parent_id'] ?? 0)]));
            $labels[] = $args['department'];
        }
        $rows = array_values($rows);
        $n = count($rows);
        if (! $n) {
            return $this->reply($labels, 'No department matches this.', 'આવો કોઈ department નથી.');
        }
        $headless = count(array_filter($rows, fn ($r) => trim((string) ($r['head_name'] ?? '')) === ''));
        $note = $headless ? $this->t(" {$headless} have no head set.", " {$headless} માં head નક્કી નથી.") : '';

        return $this->reply($labels, '**'.self::many($n, 'department').'**.'.$note.$this->shown($n), "**{$n} department**.".$note.$this->shown($n), [
            self::table('Departments', ['Department' => 'department', 'Under' => fn ($r) => (string) ($names[$r['parent_id'] ?? 0] ?? ''), 'Head' => fn ($r) => trim((string) ($r['head_name'] ?? '')) ?: '-', 'Employees' => fn ($r) => (int) ($r['employee_count'] ?? 0)], $rows)]);
    }

    protected function centerList(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('org-locations', ['status' => 'all']);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No centre is added.', 'કોઈ centre ઉમેરેલું નથી.');
        }

        return $this->reply([], '**'.self::many($n, 'centre').'**.', "**{$n} centre**.", [
            self::table('Centres', ['Centre' => 'name', 'City' => 'city', 'State' => 'state', 'Head' => 'head_name', 'Departments' => 'departments_count', 'Employees' => 'employees_count'], $rows)]);
    }
}
