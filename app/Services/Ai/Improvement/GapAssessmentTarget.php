<?php

namespace App\Services\Ai\Improvement;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\Improvement\SampleCases;
use App\Domain\AI\Improvement\Standalone;

/**
 * The pilot: competency-gap assessment and development recommendation. Which skills are short and which is shortest
 * follow from the numbers, so those are scored; how good a recommendation reads still needs a person.
 */
final class GapAssessmentTarget implements ImprovementTarget, SampleCases, Standalone
{
    public const KEY = 'g2g.gap_assessment';

    public function key(): string
    {
        return self::KEY;
    }

    public function product(): string
    {
        return 'people_competency';
    }

    public function label(): string
    {
        return 'Competency gap assessment (pilot)';
    }

    public function basePrompt(): string
    {
        return 'You assess the competency gaps of one employee against a job role and recommend development. '
            . 'Return only JSON: {"gaps":["skill name"],"priority":"skill name","recommendations":[{"skill":"","action":"","evidence":""}]}.';
    }

    public function wantsJson(): bool
    {
        return true;
    }

    public function suggestedRules(): string
    {
        return "1. Compare each required skill with the employee's level; a skill the employee does not list is level 0.\n"
            . "2. A gap exists only when the employee's level is below the required level. Use the skill names exactly as written.\n"
            . "3. The priority is the gap with the largest difference.\n"
            . "4. Give one recommendation per gap, and in evidence state the required and current level.\n"
            . "5. Never list a skill that meets or exceeds its required level.";
    }

    public function sampleCases(): array
    {
        $case = static fn (string $split, string $input, array $gaps, string $priority): array => [
            'split' => $split,
            'input' => $input,
            'checks' => [
                ['type' => 'list_has', 'path' => 'gaps', 'value' => $gaps],
                ['type' => 'list_only', 'path' => 'gaps', 'value' => $gaps],
                ['type' => 'equals', 'path' => 'priority', 'value' => $priority],
            ],
        ];

        return [
            $case('learn', 'Role: Data Analyst. Required levels (0-5): SQL 4, Excel 3, Communication 3. Employee levels: SQL 1, Excel 3, Communication 2.', ['SQL', 'Communication'], 'SQL'),
            $case('learn', 'Role: HR Executive. Required levels (0-5): Recruitment 4, Payroll 3, Labour Law 3. Employee levels: Recruitment 4, Payroll 1, Labour Law 2.', ['Payroll', 'Labour Law'], 'Payroll'),
            $case('learn', 'Role: Sales Executive. Required levels (0-5): Negotiation 4, CRM 3, Product Knowledge 4. Employee levels: CRM 3, Product Knowledge 3.', ['Negotiation', 'Product Knowledge'], 'Negotiation'),
            $case('learn', 'Role: QA Tester. Required levels (0-5): Test Design 4, Automation 3, SQL 2. Employee levels: Test Design 4, Automation 0, SQL 1.', ['Automation', 'SQL'], 'Automation'),
            $case('learn', 'Role: Accountant. Required levels (0-5): GST 4, Tally 3, Reporting 3. Employee levels: GST 2, Tally 5, Reporting 2.', ['GST', 'Reporting'], 'GST'),
            $case('learn', 'Role: Team Lead. Required levels (0-5): Planning 4, Coaching 4, Reporting 2. Employee levels: Planning 3, Coaching 1, Reporting 4.', ['Planning', 'Coaching'], 'Coaching'),
            $case('select', 'Role: Network Engineer. Required levels (0-5): Routing 4, Security 4, Documentation 2. Employee levels: Routing 3, Security 1, Documentation 2.', ['Routing', 'Security'], 'Security'),
            $case('select', 'Role: Teacher. Required levels (0-5): Lesson Planning 4, Assessment 3, Classroom Management 4. Employee levels: Lesson Planning 1, Assessment 2, Classroom Management 4.', ['Lesson Planning', 'Assessment'], 'Lesson Planning'),
            $case('select', 'Role: Store Manager. Required levels (0-5): Inventory 4, Customer Service 4, Scheduling 3. Employee levels: Inventory 4, Customer Service 3.', ['Customer Service', 'Scheduling'], 'Scheduling'),
            $case('select', 'Role: Developer. Required levels (0-5): PHP 4, Git 3, Testing 3. Employee levels: PHP 4, Git 2, Testing 0.', ['Git', 'Testing'], 'Testing'),
            $case('final', 'Role: Nurse. Required levels (0-5): Patient Care 5, Records 3, Emergency 4. Employee levels: Patient Care 4, Records 3, Emergency 1.', ['Patient Care', 'Emergency'], 'Emergency'),
            $case('final', 'Role: Designer. Required levels (0-5): Figma 4, Research 3, Accessibility 3. Employee levels: Figma 2, Research 3.', ['Figma', 'Accessibility'], 'Accessibility'),
            $case('final', 'Role: Project Manager. Required levels (0-5): Risk 4, Budgeting 4, Agile 3. Employee levels: Risk 3, Budgeting 1, Agile 5.', ['Risk', 'Budgeting'], 'Budgeting'),
            $case('final', 'Role: Support Agent. Required levels (0-5): Ticketing 3, Empathy 4, Product Knowledge 4. Employee levels: Ticketing 2, Empathy 4, Product Knowledge 1.', ['Ticketing', 'Product Knowledge'], 'Product Knowledge'),
        ];
    }
}
