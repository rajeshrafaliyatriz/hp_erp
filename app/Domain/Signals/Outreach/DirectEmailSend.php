<?php

namespace App\Domain\Signals\Outreach;

use App\Domain\Gtm\GtmAudit;
use App\Domain\Gtm\GtmOutreachMessage;
use App\Domain\Gtm\Outreach\EmailCopies;
use App\Domain\Gtm\OutreachMailer;
use Illuminate\Support\Facades\DB;

/**
 * "Send now" of the Outreach send box, for e-mail (30 Dec 2026, docs/agentic-crm/briefs/OUTREACH-EMAIL-CONTRACT.md).
 *
 * It does NOT send anything itself and it skips no safeguard. For each person it (1) takes the saved draft the person chose, or makes a new draft the same way "Save as draft" does
 * (SignalContactBridge: consent, suppression, blocked contacts, the 20-character rule), (2) records the sender's approval of exactly that text, which is the one thing a person's click
 * on Send stands for, and (3) hands the message to OutreachMailer::send, where every other condition still applies: the organisation's e-mail switch, the mailbox, the unsubscribe link,
 * the suppression list, Master Setup > Outreach limits, the daily cap and the outreach gate. Nothing it refuses is retried by itself.
 *
 * Where the organisation requires a second approver (GTM_OUTREACH_REQUIRE_SECOND_APPROVER), a person cannot approve a message they wrote: that message is left as a draft and the answer says
 * so. A message is never sent twice: an identical one that was sent a moment ago is not sent again, and the draft made for it is cancelled.
 */
final class DirectEmailSend
{
    public const MAX_PEOPLE = 20;

    /** The states a message may be sent from: the same set the send box's claim (OutreachController::directStart) accepts. */
    private const SENDABLE = ['draft', 'rejected', 'pending_approval', 'approved', 'failed'];

    /** An identical message to the same contact sent or being sent this recently is a repeat (a double click, a retry after a timeout), not a new message. */
    private const REPEAT_MINUTES = 15;

    public function __construct(private readonly SignalContactBridge $bridge, private readonly OutreachMailer $mailer)
    {
    }

    /**
     * @param  list<int>  $personIds
     * @param  array<int, int>  $messageIds  person id => the saved draft to send for that person
     * @param  array<int, array{subject?: ?string, body?: ?string}>  $perPerson  reviewed text per person (wins over the shared text)
     * @param  list<string>  $cc  cleaned and valid
     * @param  list<string>  $bcc  cleaned and valid
     * @return array{sent: int, failed: int, skipped: int, message: string, results: list<array<string, mixed>>}
     */
    public function run(int $tenant, int $actor, array $personIds, array $messageIds, string $subject, string $body, array $perPerson, array $cc, array $bcc): array
    {
        $ids = array_values(array_unique(array_map('intval', array_merge($personIds, array_keys($messageIds)))));
        $results = [];
        foreach ($ids as $personId) {
            $own = $perPerson[$personId] ?? [];
            $results[] = $this->one(
                $tenant, $actor, $personId, $messageIds[$personId] ?? null,
                trim((string) ($own['subject'] ?? '')) !== '' ? (string) $own['subject'] : $subject,
                trim((string) ($own['body'] ?? '')) !== '' ? (string) $own['body'] : $body,
                $cc, $bcc,
            );
        }
        $count = fn (string $status) => count(array_filter($results, fn ($r) => $r['status'] === $status));

        return ['sent' => $count('sent'), 'failed' => $count('failed'), 'skipped' => $count('skipped'), 'message' => $this->summary($results), 'results' => $results];
    }

    /** @return array<string, mixed> */
    private function one(int $tenant, int $actor, int $personId, ?int $draftId, string $subject, string $body, array $cc, array $bcc): array
    {
        $p = DB::table('g2g_signal_contacts as p')->join('g2g_companies as c', 'c.id', '=', 'p.company_id')->where('p.sub_institute_id', $tenant)->where('p.id', $personId)
            ->whereNull('p.deleted_at')->whereNull('c.deleted_at')->first(['p.*', 'c.name as company_name']);
        if (! $p) {
            return $this->row($personId, null, 'This person', null, 'skipped', 'not_found', 'This person could not be found.');
        }
        $label = trim((string) $p->full_name) ?: "{$p->company_name} (company line)";
        $address = OutreachReach::emailOf($p);
        $skip = fn (string $code, string $why, ?int $messageId = null) => $this->row($personId, $messageId, $label, $address, 'skipped', $code, $this->labelled($label, $why));

        // 1. the message: a saved draft the person chose, or a new draft made the way "Save as draft" makes it
        $made = false;
        if ($draftId !== null) {
            $m = GtmOutreachMessage::where('sub_institute_id', $tenant)->find($draftId);
            if (! $m || ! $p->gtm_contact_id || (int) $m->contact_id !== (int) $p->gtm_contact_id) {
                return $skip('draft_mismatch', 'That saved draft does not belong to this person, so nothing was sent.');
            }
            if (! in_array($m->status, self::SENDABLE, true)) {
                return $skip('not_sendable', $m->status === 'sending' ? 'This message is already being sent.' : "A {$m->status} message cannot be sent again.", (int) $m->id);
            }
            if (mb_strlen(trim($body)) < 20) {
                return $skip('bad_body', 'Write a message of at least 20 characters.', (int) $m->id);
            }
            if ($m->subject !== $subject || $m->body !== $body) {
                // Changed text is new text: whatever was approved no longer describes it (the approval below is recorded again for the text that is sent).
                $m->forceFill(['subject' => $subject, 'body' => $body, 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null])->save();
            }
        } else {
            $draft = $this->bridge->write($tenant, $actor, [$personId], $subject, $body)[0] ?? null;
            if (! $draft || ! $draft['ok']) {
                return $this->row($personId, null, $label, $address, 'skipped', (string) ($draft['code'] ?? 'error'), (string) ($draft['message'] ?? "{$label}: the message could not be written."));
            }
            $m = GtmOutreachMessage::where('sub_institute_id', $tenant)->find((int) $draft['message_id']);
            $made = true;
        }

        // 2. a repeat is not sent again
        $repeat = GtmOutreachMessage::where('sub_institute_id', $tenant)->where('contact_id', $m->contact_id)->where('id', '!=', $m->id)->whereIn('status', ['sent', 'sending'])
            ->where('subject', $m->subject)->where('body', $m->body)->where('updated_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))->exists();
        if ($repeat) {
            if ($made) {
                DB::table('gtm_outreach_messages')->where('id', $m->id)->where('sub_institute_id', $tenant)->where('status', 'draft')->update(['status' => 'cancelled', 'decided_by' => $actor, 'updated_at' => now()]);
                GtmAudit::record('gtm.outreach.cancelled', $tenant, 'gtm_outreach_messages', (int) $m->id, $actor, ['reason' => 'an identical message was just sent']);
            }

            return $skip('already_sent', 'This exact message was sent a moment ago, so it was not sent again.', (int) $m->id);
        }

        // 3. the sender's approval of exactly this text (the policy of the approve step stays)
        if (config('gtm.outreach.require_second_approver') && (int) $m->created_by === $actor) {
            return $skip('second_approver_required', 'A different administrator must approve a message you wrote. It is kept as a draft in Messages.', (int) $m->id);
        }
        $m->refresh();
        $hash = $m->contentHash();
        $won = DB::table('gtm_outreach_messages')->where('sub_institute_id', $tenant)->where('id', $m->id)->whereIn('status', self::SENDABLE)->update([
            'status' => 'approved', 'approved_by' => $actor, 'approved_at' => now(), 'approved_hash' => $hash, 'decided_by' => $actor, 'decision_note' => null,
            'scheduled_for' => null, 'next_attempt_at' => null, 'attempts' => 0, 'error' => null, 'updated_at' => now(),
        ]);
        if ($won !== 1) {
            return $skip('not_sendable', 'This message is already being sent.', (int) $m->id);
        }
        GtmAudit::record('gtm.outreach.approved', $tenant, 'gtm_outreach_messages', (int) $m->id, $actor, ['hash' => $hash, 'scheduled_for' => null, 'via' => 'send_box']);

        // 4. the gated send: everything else is asked there
        $r = $this->mailer->send($m->refresh(), $actor, false, ['cc' => $cc, 'bcc' => $bcc]);
        $target = $m->refresh()->to_email ?: $address;
        if ($r['ok']) {
            return $this->row($personId, (int) $m->id, $label, $target, 'sent', 'sent', null);
        }
        if ($r['code'] === 'send_failed') {
            return $this->row($personId, (int) $m->id, $label, $target, 'failed', 'send_failed', $this->labelled($label, $r['message']));
        }

        return $this->row($personId, (int) $m->id, $label, $target, 'skipped', (string) $r['code'], $this->labelled($label, $r['message']));
    }

    /** One answer row. `reason` explains a message that was refused before anything went out; `error` one the mail server did not take. @return array<string, mixed> */
    private function row(int $personId, ?int $messageId, string $name, ?string $target, string $status, string $code, ?string $text): array
    {
        return ['id' => (string) $personId, 'person_id' => $personId, 'message_id' => $messageId, 'name' => $name, 'target' => $target, 'status' => $status, 'code' => $code]
            + ($status === 'failed' ? ['error' => (string) $text] : ($status === 'skipped' ? ['reason' => (string) $text] : []));
    }

    private function labelled(string $label, string $text): string
    {
        return str_starts_with($text, $label) ? $text : "{$label}: {$text}";
    }

    /** @param list<array<string, mixed>> $results */
    private function summary(array $results): string
    {
        $total = count($results);
        $sent = count(array_filter($results, fn ($r) => $r['status'] === 'sent'));
        if ($total > 0 && $sent === $total) {
            return $sent === 1 ? '1 email sent.' : "{$sent} emails sent.";
        }
        $why = array_values(array_map(fn ($r) => (string) ($r['error'] ?? $r['reason'] ?? ''), array_filter($results, fn ($r) => $r['status'] !== 'sent')));
        $head = $sent > 0 ? "{$sent} of {$total} emails sent." : 'Nothing was sent.';
        $shown = array_slice($why, 0, 3);
        $text = trim($head.' '.implode(' ', $shown).(count($why) > 3 ? ' And '.(count($why) - 3).' more were not sent.' : ''));

        return mb_strlen($text) > 700 ? rtrim(mb_substr($text, 0, 699)).'…' : $text;
    }
}
