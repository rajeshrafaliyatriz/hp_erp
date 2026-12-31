<?php

namespace App\Support\Agents;

/** Learning: courses, who was assigned what, training sessions and certificates of courses. Read only. */
final class CourseTools extends Module
{
    public const KEY = 'learning';

    public const TITLE = 'Learning (LMS)';

    public const ABOUT = 'Courses and how far learners are, training assigned to employees and what is overdue, training sessions, course certificates.';

    public const LIKE = 'did everybody finish the safety training';

    public const RECORDS = 'courses, trainings, sessions or course certificates';

    public const GLOSSARY = ', talim = training';

    public const WORDS = 'what can (?:\\w+ )?(?:study|learn)|(?:mari|maari|my) talim|(?:overdue|pending|completed) (?:trainings?|courses?)|learning assignments?|courses?(?![a-z])|trainings?|learning|learners?|lms(?![a-z])|enrol\w*|training sessions?|course certificates?|my certificates of courses?|તાલીમ[\p{L}\p{M}]*|કોર્સ[\p{L}\p{M}]*|ટ્રેનિંગ[\p{L}\p{M}]*';

    public const WEAK = 'sessions?(?![a-z])|talim\w*';

    public const LABELS = ['assignment_list' => 'Assigned training', 'course_list' => 'Courses', 'session_list' => 'Training sessions', 'course_certificates' => 'Course certificates'];

    public const PAGES = [
        '/module/lms/training-and-records/assignments' => 'Assignments', '/module/lms/administration/course-builder' => 'Course Builder', '/module/lms/administration/administration-and-governance' => 'Administration & Governance',
    ];

    protected const ASKS = [
        'course_certificates' => 'course certificates?|certificates? (?:of|for) (?:courses?|trainings?)|training certificates?',
        'session_list' => 'sessions?',
        'course_list' => 'courses? (?:list|catalog\w*)|(?:list|number) of courses|how many courses|all courses|course catalog\w*',
        'assignment_list' => 'talim|trainings?|assigned|assignments?|courses?|learning|learners?|enrol\w*|તાલીમ|કોર્સ|ટ્રેનિંગ',
    ];

    protected const STATES = [
        'Overdue' => 'overdue|over due|late|mudat vit\w*', 'Completed' => 'completed?|finished|done|puru\w*|પૂરી?\p{M}*', 'In Progress' => 'in ?-?progress|ongoing|chalu|ચાલુ', 'Not Started' => 'not started|sharu nathi',
    ];

    protected const ASIDE = 'talim|batavo|study|learn|here|people|what|can|assigned|assignments?|courses?|training|trainings|certificates?|list|catalog\w*|how|many|upcoming|mine|my|sessions?|calendar|status|all|who|has';

    public static function definitions(): array
    {
        return [
            self::tool('assignment_list', 'Training assigned to employees, with progress and due date.', self::searchField() + ['status' => ['type' => 'string', 'enum' => ['Overdue', 'Completed', 'In Progress', 'Not Started']]]),
            self::tool('course_list', 'Courses with learners and completion.'),
            self::tool('session_list', 'Training sessions on the calendar.', self::periodFields()),
            self::tool('course_certificates', 'Certificates given for completed courses.', self::searchField()),
        ];
    }

    public static function guidance(): array
    {
        return ['Who has to do or finished which training: assignment_list. The courses themselves: course_list. Sessions: session_list. Certificates: course_certificates.'];
    }

    public static function agents(Scope $scope): array
    {
        return [['name' => 'Learning Desk', 'role' => self::others($scope) ? 'Training and courses' : 'Your training', 'blurb' => 'Shows assigned training, what is overdue, courses and sessions.',
            'can' => self::others($scope) ? ['Overdue training', 'Courses and completion', 'Sessions', 'Certificates'] : ['Your training', 'Sessions', 'Your certificates'],
            'prompts' => self::others($scope) ? ['Overdue trainings', 'List of courses'] : ['My trainings', 'Upcoming training sessions']]];
    }

    public static function chips(Scope $scope): array
    {
        return [['label' => 'Training', 'text' => self::others($scope) ? 'Overdue trainings' : 'My trainings']];
    }

    protected function assignmentList(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('lmsAssignment');
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $all = $this->scope->is('admin', 'hr');
        $labels = [];
        if (isset($args['person']) && ($person = $this->who($args, false))) {
            if (! $this->isMe($person) && ! $all) {
                return $this->ownOnly();
            }
            $flat = fn (string $s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)));
            // the register names the learner, it gives no id; for an employee it holds only their own rows
            if ($all) {
                $rows = array_filter($rows, fn ($r) => $flat((string) $r['learner_name']) === $flat($person['name']));
            }
            $labels[] = $person['name'];
        } elseif (! $all) {
            $labels[] = $this->t('your own', 'તમારી પોતાની');
        }
        if (isset($args['status'])) {
            $rows = array_filter($rows, fn ($r) => strcasecmp((string) $r['status'], $args['status']) === 0);
            $labels[] = $args['status'];
        }
        $rows = array_values($rows);
        $n = count($rows);
        $note = $all ? '' : $this->onlyMine($question, ! $n);
        if (! $n) {
            return $this->reply($labels, 'No assigned training matches this.'.$note, 'આવી કોઈ સોંપેલી તાલીમ નથી.'.$note);
        }
        $states = self::tally($rows, 'status');
        $split = implode(', ', array_map(fn ($s, $c) => $c.' '.mb_strtolower($s), array_keys($states), $states));

        return $this->reply($labels, '**'.self::many($n, 'assignment').'**: '.$split.'.'.$note.$this->shown($n), "**{$n} assignment**: {$split}.".$note.$this->shown($n), [
            self::table('Assigned training', ['Learner' => 'learner_name', 'Course' => 'course_name', 'Department' => 'department', 'Due' => fn ($r) => self::day((string) ($r['due_date'] ?? '')), 'Progress' => fn ($r) => self::percent((float) ($r['progress'] ?? 0)), 'Status' => 'status'], $rows)]);
    }

    protected function courseList(array $args, string $question): array
    {
        $found = $this->pages('lms/courses', [], 'data', 'meta.last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No course is added.', 'કોઈ course ઉમેરેલો નથી.');
        }
        usort($rows, fn ($a, $b) => (int) $b['learners'] <=> (int) $a['learners']);
        $taken = count(array_filter($rows, fn ($r) => (int) $r['learners'] > 0));

        return $this->reply([], '**'.self::many($n, 'course').'**, '.$taken.' of them have learners.'.$this->shown($n), "**{$n} course**, તેમાંથી {$taken} માં learner છે.".$this->shown($n), [
            self::table('Courses', ['Course' => 'display_name', 'Category' => 'subject_category', 'Learners' => 'learners', 'Completed' => 'completed_learners', 'Completion' => fn ($r) => self::percent((float) $r['completion_rate'])], $rows)]);
    }

    protected function sessionList(array $args, string $question): array
    {
        [$from, $to, $label] = $this->period($args, '');
        [$status, $body] = $this->scope->get('lms/sessions', array_filter(['from' => $from, 'to' => $to]));
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $n = count($rows);
        $labels = [$label ?: self::day(substr((string) ($body['meta']['from'] ?? ''), 0, 10)).$this->t(' to ', ' થી ').self::day(substr((string) ($body['meta']['to'] ?? ''), 0, 10))];
        if (! $n) {
            return $this->reply($labels, 'No training session is on the calendar in this time.', 'આ સમયમાં કોઈ training session નથી.');
        }

        return $this->reply($labels, '**'.self::many($n, 'session').'**.'.$this->shown($n), "**{$n} session**.".$this->shown($n), [
            self::table('Sessions', ['Session' => 'room_name', 'Date' => fn ($r) => self::day((string) ($r['event_date'] ?? '')), 'From' => fn ($r) => self::clock((string) ($r['from_time'] ?? '')), 'To' => fn ($r) => self::clock((string) ($r['to_time'] ?? '')), 'Trainer' => 'trainer_name', 'Venue' => 'venue', 'Seats' => 'seats_total'], $rows)]);
    }

    protected function courseCertificates(array $args, string $question): array
    {
        $all = $this->scope->is('admin', 'hr');
        $person = isset($args['person']) ? $this->who($args, false) : null;
        if ($person && ! $this->isMe($person) && ! $all) {
            return $this->ownOnly();
        }
        $mine = $this->isMe($person) || ! $all;
        [$status, $body] = $this->scope->get('lms/learning/certificates', $mine ? [] : ['scope' => 'all']);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        if ($person && ! $mine) {
            $rows = array_filter($rows, fn ($r) => (int) ($r['user_id'] ?? 0) === $person['id']);
        }
        $labels = [$mine ? $this->t('your own', 'તમારા પોતાના') : ($person ? $person['name'] : $this->t('everybody', 'બધા'))];
        $rows = array_values($rows);
        $n = count($rows);
        if (! $n) {
            return $this->reply($labels, 'No course certificate is recorded.', 'કોઈ course certificate નથી.');
        }

        return $this->reply($labels, '**'.self::many($n, 'certificate').'**.'.$this->shown($n), "**{$n} certificate**.".$this->shown($n), [
            self::table('Certificates', ($mine ? [] : ['Learner' => 'learner_name']) + ['Course' => 'course_title', 'Number' => 'certificate_number', 'Issued' => fn ($r) => self::day(substr((string) ($r['issued_at'] ?? ''), 0, 10)), 'Expires' => fn ($r) => self::day(substr((string) ($r['expires_at'] ?? ''), 0, 10)), 'Status' => 'status'], $rows)]);
    }
}
