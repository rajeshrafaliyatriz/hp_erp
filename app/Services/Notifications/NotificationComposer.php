<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\DB;

/**
 * Turns an event into the words a person reads.
 *
 * TWO SUBSTITUTION PASSES, IN THIS ORDER AND NOT THE OTHER:
 *   1. {term:key}    - the tenant's word for a thing
 *   2. {payload.key} - facts from the event
 *
 * TERMINOLOGY FIRST, PAYLOAD SECOND. DATA GOES IN LAST AND NOTHING READS IT.
 *
 * The first version of this class had it the other way round, and the X-06 proof
 * caught it: a task titled literally "{term:competency}" would have had its title
 * EXPANDED by the terminology pass, because payload values were already sitting in
 * the string when that pass ran. Harmless in that example and not harmless in
 * general - it is tenant data reaching a template engine, which is the shape every
 * template injection has.
 *
 * Running terminology against the TEMPLATE ONLY means that by the time any payload
 * value exists in the string, every pass that could interpret it has finished.
 *
 * There is a real cost, accepted knowingly: a payload value cannot contain a term
 * placeholder. Nothing needs that, and a template that did would be asking a
 * tenant's data to decide its own wording.
 *
 * A MISSING PAYLOAD KEY RENDERS AS AN EM DASH, NOT AS THE PLACEHOLDER.
 * "Reason given: {payload.approve_remarks}" reaching a human is worse than
 * "Reason given: —", and the notification still says the useful part.
 */
class NotificationComposer
{
    public function __construct(private TerminologyService $terminology)
    {
    }

    /**
     * @return array{subject:string, body:string, action_url:?string}|null
     *         null when no active template exists - which is how an event with no
     *         template stays silent instead of sending an empty message.
     */
    public function compose(object $event, string $channel, int $tenant, string $locale = 'en'): ?array
    {
        // An organisation's own wording (Platform Services > Communication > Messages) wins over the platform default. An override marked inactive means "do not
        // send this channel for this organisation": the notifier stays silent, exactly as it does for an event with no template. Any trouble reading overrides is read
        // as "there is none": the platform default is what has always been sent.
        $override = $this->organisationOverride($tenant, (string) $event->type, $channel, $locale);

        if ($override !== null && $override->status !== 'active') {
            return null;
        }

        $tpl = $override ?? DB::table('g2g_notification_template')
            ->where('event_type', $event->type)
            ->where('channel', $channel)
            ->where('locale', $locale)
            ->where('is_active', true)
            ->first();

        if (!$tpl) {
            return null;
        }

        // The stored payload wins; the facts below only fill what it does not hold (see factsFor()).
        $payload = $this->payloadFor($event) + $this->factsFor($event, $tenant);
        $terms   = $this->terminology->map($tenant, $locale);

        // PASS 1 — terminology, against the template and nothing else.
        $subject = $this->terminology->apply($tpl->subject, $terms);
        $body    = $this->terminology->apply($tpl->body, $terms);

        // PASS 2 — payload. Data lands after every pass that could read it.
        $subject = $this->substitutePayload($subject, $payload);
        $body    = $this->substitutePayload($body, $payload);
        // An action path never carries terminology - it is a URL, not prose.
        $url     = $tpl->action_path ? $this->substitutePayload($tpl->action_path, $payload) : null;

        return [
            'subject'    => $this->clip($subject, 255),
            'body'       => $body,
            // An action path still holding an unresolved placeholder points nowhere;
            // send the notification without a link rather than with a broken one.
            'action_url' => ($url !== null && !str_contains($url, '{')) ? $this->clip($url, 255) : null,
        ];
    }

    private function organisationOverride(int $tenant, string $type, string $channel, string $locale): ?object
    {
        try {
            return (new \App\Domain\Communication\Store\Templates())->override($tenant, $type, $channel, $locale);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The facts a hire's notice reads: the new person's name and the day they join (closure run, 24 Dec 2026). */
    public const HIRE_FACTS = ['person_name', 'joining_label'];

    /** The facts a self-review's notice reads: the person the review is about, and (for the moved-on kind) the person who moved it. */
    public const REVIEW_FACTS = ['person_name', 'moved_by_name'];

    /**
     * FACTS THE EVENT DOES NOT CARRY, LOOKED UP WHEN THE NOTICE IS COMPOSED (closure run, 24 Dec 2026).
     *
     * `employee.hired` is recorded by EmployeeFactory for every person it creates, and its payload holds an e-mail address, a department and an offer id, but neither the person's name nor
     * the day they join: and a notice that says "a new hire accepted the offer" and not WHO is no notice. The two self-review events are written by the Audit module, whose payload is a
     * fixed shape (`with`, `changes`) with nothing a template can read at the top. So the words are read here from the records, inside the event's own organisation, the way every
     * recipient is read at delivery. Nothing that is private to the person reaches a notice: a name, a day, and the name of the person who moved a review on. NEVER an address, a rating
     * or what anybody wrote.
     *
     * @return array<string, string>
     */
    private function factsFor(object $event, int $tenant): array
    {
        return match ((string) $event->type) {
            'employee.hired' => $this->hireFacts($event, $tenant),
            'performance.self_review_sent', 'performance.self_review_passed_on' => $this->reviewFacts($event, $tenant),
            default => [],
        };
    }

    /** @return array{person_name: string, joining_label: string} */
    private function hireFacts(object $event, int $tenant): array
    {
        $row = DB::table('tbluser')
            ->where('id', (int) ($event->entity_id ?? 0))
            ->where('sub_institute_id', $tenant)
            ->first(['first_name', 'last_name', 'user_name', 'joined_date']);

        return [
            'person_name'   => $this->nameOf($row, 'A new hire'),
            'joining_label' => $this->dayOf($row->joined_date ?? null) ?? 'a date that is not set yet',
        ];
    }

    /** @return array{person_name: string, moved_by_name: string} */
    private function reviewFacts(object $event, int $tenant): array
    {
        $review = DB::table('s_performance_reviews')
            ->where('id', (int) ($event->entity_id ?? 0))
            ->where('sub_institute_id', $tenant)
            ->first(['user_id']);

        return [
            'person_name'   => $this->nameOf($this->personRow((int) ($review->user_id ?? 0), $tenant), 'Someone'),
            'moved_by_name' => $this->nameOf($this->personRow((int) ($event->actor_id ?? 0), $tenant), 'Someone'),
        ];
    }

    private function personRow(int $userId, int $tenant): ?object
    {
        return $userId > 0
            ? DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name', 'user_name'])
            : null;
    }

    /** A person's name as the inbox shows it: first and last name, else the user name, else the plain fallback. */
    private function nameOf(?object $person, string $fallback): string
    {
        $name = trim(trim((string) ($person->first_name ?? '')) . ' ' . trim((string) ($person->last_name ?? '')));

        return $name !== '' ? $name : (trim((string) ($person->user_name ?? '')) !== '' ? trim((string) $person->user_name) : $fallback);
    }

    /** "5 Jan 2027" for a stored date, or null when there is none (or it is not a date). */
    private function dayOf(mixed $value): ?string
    {
        $text = trim((string) $value);

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $text) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable(substr($text, 0, 10)))->format('j M Y');
        } catch (\Throwable) {
            return null;
        }
    }

    private function payloadFor(object $event): array
    {
        $decoded = is_array($event->payload)
            ? $event->payload
            : json_decode((string) ($event->payload ?? ''), true);

        $payload = is_array($decoded) ? $decoded : [];

        // Event columns are addressable as payload keys so a template can say
        // {payload.entity_id} without every emitter having to duplicate it.
        $payload += [
            'entity_id'   => $event->entity_id,
            'entity_type' => $event->entity_type,
            'actor_id'    => $event->actor_id,
        ];

        return $payload;
    }

    private function substitutePayload(string $text, array $payload): string
    {
        return preg_replace_callback(
            '/\{payload\.([a-z0-9_]+)\}/i',
            function ($m) use ($payload) {
                $v = $payload[$m[1]] ?? null;
                if ($v === null || $v === '' || is_array($v)) {
                    return '—';
                }
                return (string) $v;
            },
            $text
        );
    }

    private function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}
