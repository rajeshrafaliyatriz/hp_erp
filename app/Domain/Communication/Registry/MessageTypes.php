<?php

namespace App\Domain\Communication\Registry;

use App\Services\Events\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Every kind of message the product sends, in one list (CONTRACT.md sections 2 and 12): the 24 event notices the notifier already knows (`NotificationDispatcher::NOTIFIES`)
 * and the three new types of Stage A.
 *
 * The 24 are READ, never copied: their words stay in `g2g_notification_template` (the platform default), and an organisation's own wording lives in `g2g_comm_template`
 * (`Templates`). Their variables are the `{payload.x}` placeholders their platform templates use today, so what the editor offers is what the notifier fills.
 *
 * Which of them are `mandatory` is a product decision recorded HERE, in one place, with the reason: a message that asks a person to act (a leave request waiting for them,
 * an SLA that was breached), or that is about their access (their rights changed, they were offboarded), cannot be switched off by that person. Everything else is optional.
 */
final class MessageTypes
{
    /** @var array<string, TypeDef>|null */
    private static ?array $all = null;

    /** Event type => [module, plain label, category]. The module is the Platform Services module row that governs who may edit it. */
    private const EVENTS = [
        'task.rejected' => ['task', 'A task you did was sent back', 'optional'],
        'assessment.completed' => ['competency', 'An assessment was completed', 'optional'],
        'assessment.requested' => ['competency', 'You were asked to rate someone', 'mandatory'],
        'certification.expiring' => ['competency', 'A certificate is about to expire', 'optional'],
        'certification.expired' => ['competency', 'A certificate has expired', 'optional'],
        'certification.issued' => ['competency', 'A certificate was issued', 'optional'],
        'development_plan.approved' => ['competency', 'A development plan was approved', 'optional'],
        'development_plan.overdue' => ['competency', 'A development plan is overdue', 'optional'],
        'capability.course_gap_flagged' => ['competency', 'A skill gap needs a course', 'optional'],
        'employee.offboarded' => ['talent', 'An employee was offboarded', 'mandatory'],
        'employee.hired' => ['talent', 'A new hire accepted an offer', 'optional'],
        'talent.interview_panel_notice' => ['talent', 'An interview you are on has changed', 'optional'],
        'talent.interview_feedback_due' => ['talent', 'Your interview scorecard is waiting', 'optional'],
        'performance.self_review_sent' => ['hrms', 'A self-review was sent to you', 'mandatory'],
        'performance.self_review_passed_on' => ['hrms', 'A self-review was passed on to you', 'mandatory'],
        'rights.changed' => ['organization', 'Your access was changed', 'mandatory'],
        'leave.submitted' => ['hrms', 'A leave request is waiting for your decision', 'mandatory'],
        'leave.decided' => ['hrms', 'Your leave request was decided', 'optional'],
        'leave.escalated' => ['hrms', 'A leave request was escalated to you', 'mandatory'],
        'learning.auto_assigned' => ['lms', 'A course was assigned to you', 'optional'],
        'learning.assignment_due_soon' => ['lms', 'A course assignment is due soon', 'optional'],
        'lms.assessment_missing' => ['lms', 'A course has no assessment yet', 'optional'],
        'lms.assessment_ready' => ['lms', 'A course assessment is ready', 'optional'],
        'ticket.sla_breached' => ['crm', 'A support ticket missed its time limit', 'mandatory'],
        'crm.ticket.created' => ['crm', 'A new support ticket was created', 'optional'],
        'crm.lead.replied' => ['crm', 'A lead replied', 'optional'],
        'crm.opportunity.inactive' => ['crm', 'An opportunity has gone quiet', 'optional'],
        'crm.opportunity.overdue' => ['crm', 'An opportunity is past its closing date', 'optional'],
        'crm.invoice.overdue' => ['crm', 'An invoice is overdue', 'optional'],
    ];

    /** @return array<string, TypeDef> keyed by type key */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $platform = self::platformChannels();
        $all = [];

        foreach (NotificationDispatcher::NOTIFIES as $event) {
            [$module, $label, $category] = self::EVENTS[$event] ?? [explode('.', $event)[0], ucfirst(str_replace(['_', '.'], ' ', $event)), 'optional'];
            $channels = array_values(array_intersect(['inapp', 'email'], $platform[$event]['channels'] ?? ['inapp']));
            $all[$event] = new TypeDef($event, $module, $label, $category, $channels === [] ? ['inapp'] : $channels, self::variablesFor($platform[$event]['keys'] ?? []), [], false, false, 'event');
        }

        foreach (self::newTypes() as $type) {
            $all[$type->key] = $type;
        }

        return self::$all = $all;
    }

    public static function find(string $key): ?TypeDef
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<TypeDef> */
    public static function forModule(?string $module): array
    {
        return array_values(array_filter(self::all(), static fn (TypeDef $t) => $module === null || $module === '' || $t->module === $module));
    }

    public static function forget(): void
    {
        self::$all = null;
    }

    /** @return list<TypeDef> */
    private static function newTypes(): array
    {
        $note = fn (string $key, string $label, string $example) => ['key' => $key, 'label' => $label, 'example' => $example];

        return [
            new TypeDef(
                'performance.review_reminder', 'hrms', 'A reminder to finish a performance review', 'optional', ['email', 'inapp'],
                [$note('person_name', 'Person', 'Asha Rao'), $note('review_name', 'Review', 'Annual review 2026'), $note('due_date', 'Due date', '20 Dec 2026')],
                [
                    'email' => ['subject' => 'Reminder: {payload.review_name} is due on {payload.due_date}', 'body' => "Hello {payload.person_name},\n\nThis is a reminder that {payload.review_name} is due on {payload.due_date}.\n\nPlease finish it from the Performance Reviews screen."],
                    'inapp' => ['subject' => '{payload.review_name} is due on {payload.due_date}', 'body' => 'Please finish it from the Performance Reviews screen.'],
                ],
                false, true, 'new'
            ),
            new TypeDef(
                'recruitment.candidate_message', 'talent', 'A message to a job candidate', 'optional', ['email'],
                [$note('candidate_name', 'Candidate', 'Ben Iyer'), $note('job_title', 'Job', 'Accountant'), $note('message', 'Your message', 'We would like to invite you for an interview.'), $note('sender_name', 'Sender', 'Priya from HR')],
                ['email' => ['subject' => '{payload.job_title}: a message from {payload.sender_name}', 'body' => "Hello {payload.candidate_name},\n\n{payload.message}\n\nRegards,\n{payload.sender_name}"]],
                false, false, 'new'
            ),
            new TypeDef(
                'hr.employee_message', 'hrms', 'A message to an employee', 'optional', ['email', 'inapp'],
                [$note('person_name', 'Employee', 'Asha Rao'), $note('headline', 'Headline', 'Welcome to the team'), $note('message', 'Your message', 'Your laptop is ready for collection.'), $note('sender_name', 'Sender', 'Priya from HR')],
                [
                    'email' => ['subject' => '{payload.headline}', 'body' => "Hello {payload.person_name},\n\n{payload.message}\n\nRegards,\n{payload.sender_name}"],
                    'inapp' => ['subject' => '{payload.headline}', 'body' => '{payload.message}'],
                ],
                false, true, 'new'
            ),
        ];
    }

    /**
     * What the platform templates of each event say today: which channels have an ACTIVE one and which `{payload.x}` placeholders they use.
     *
     * @return array<string, array{channels: list<string>, keys: list<string>}>
     */
    private static function platformChannels(): array
    {
        try {
            if (! Schema::hasTable('g2g_notification_template')) {
                return [];
            }

            $out = [];

            foreach (DB::table('g2g_notification_template')->where('is_active', true)->get(['event_type', 'channel', 'subject', 'body', 'action_path']) as $row) {
                $out[$row->event_type]['channels'][] = (string) $row->channel;
                preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', (string) $row->subject . ' ' . (string) $row->body . ' ' . (string) $row->action_path, $m);
                $out[$row->event_type]['keys'] = array_values(array_unique(array_merge($out[$row->event_type]['keys'] ?? [], array_map('strtolower', $m[1]))));
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{key: string, label: string, example: string}>
     */
    private static function variablesFor(array $keys): array
    {
        return array_map(static fn (string $k) => ['key' => $k, 'label' => ucfirst(str_replace('_', ' ', $k)), 'example' => 'Sample'], $keys);
    }
}
