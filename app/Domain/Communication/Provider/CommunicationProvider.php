<?php

namespace App\Domain\Communication\Provider;

use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * How Communication joins the workflow engine (CONTRACT.md section 10): ONE action, `communication.send`, and no triggers.
 *
 * Workflows and Schedules decide WHEN and TO WHOM; this class only asks Communicator to prepare, send and record. It starts no clock and keeps no table: the engine owns time, runs,
 * retries and authority, Communicator owns accounts, wording, the record and the safety floor. A workflow therefore can never send anything the Communication system would refuse: it
 * goes through the same resolver (switches, quiet hours, the daily cap, the floor, the organisation's mode) as a message sent from a screen.
 *
 * EXACTLY ONCE: the engine gives an action a key that is the same for every attempt at the same step (`ActionContext::$idempotencyKey`). It becomes Communicator's `callerKey`, so a retry
 * of the step, a re-queued run or a crashed worker meets the rows already written and sends nothing a second time.
 *
 * HONEST RESULT: the sentence the run's history shows says what really happened. In the default watch-only mode it says the messages were recorded and NOT sent; it never says "sent"
 * for a message that was held, captured, refused or is still waiting.
 *
 * It is `targets`: it reaches only the people the step's `to` names (the engine limits that to the workflow's own scope), so a department head's workflow may use it on the department.
 * Only message types flagged `workflow_ok` are offered. NOT YET LISTED in config/automation.php (that file and the sentence in AutomationModuleProvider's docblock that says an action
 * must never send a message are the Workflows session's to change): until they are, the engine does not know this provider exists.
 */
final class CommunicationProvider implements AutomationModuleProvider
{
    /** @param  Communicator|null  $communicator  a test hands in one with fake drivers; the engine uses the real one */
    public function __construct(private readonly ?Communicator $communicator = null)
    {
    }

    public function module(): string
    {
        return 'platform';
    }

    public function triggers(): array
    {
        return [];
    }

    public function actions(): array
    {
        return [
            new ActionDef('communication.send', 'Send a message', 'platform', 'targets', [
                new ParamDef('to', 'Who gets the message', 'target', true),
                new ParamDef('message_type', 'Which message', 'enum', true, $this->workflowTypes(), null, null, null, 'Only messages made for workflows are offered. Their wording is edited under Communication > Messages.'),
                new ParamDef('note', 'Your own words', 'text', false, [], null, null, null, 'Used where the message has a place for a note. Leave empty to use the message as it is.'),
            ], fn (ActionContext $c, array $p) => $this->send($c, $p),
                'Sends the chosen message to each person through the organisation\'s own accounts, by the same rules as a message sent from a screen: a person\'s own switches, quiet hours, daily limits and the safety rules all apply. '
                . 'In watch-only mode the messages are recorded and not sent, and the history says so.'),
        ];
    }

    /** @return list<string> */
    private function workflowTypes(): array
    {
        return array_values(array_map(
            static fn ($type): string => $type->key,
            array_filter(MessageTypes::all(), static fn ($type): bool => $type->workflowOk),
        ));
    }

    /** @param  array<string, mixed>  $p */
    private function send(ActionContext $c, array $p): ActionResult
    {
        $type = MessageTypes::find((string) ($p['message_type'] ?? ''));

        if ($type === null || ! $type->workflowOk) {
            throw new ActionRefused('That message is not one a workflow may send.');
        }

        $people = $c->people((string) ($p['to'] ?? ''));
        $note = trim((string) ($p['note'] ?? ''));
        $facts = array_filter($c->facts, static fn ($v): bool => is_scalar($v));
        $communicator = $this->communicator ?? new Communicator();
        $tally = ['sent' => 0, 'waiting' => 0, 'unknown' => 0, 'again' => 0, 'captured' => 0, 'held' => 0, 'refused' => 0];
        $reason = null;
        $outcomes = 0;

        foreach ($people as $userId) {
            // what the step supplied wins; a message type's other blanks get a plain default so a person never reads a stray dash in the middle of a sentence
            $variables = $facts + ['note' => $note, 'message' => $note !== '' ? $note : (string) ($facts['message'] ?? ''), 'headline' => $type->label, 'sender_name' => 'Your organisation'];
            $variables['person_name'] ??= $this->nameOf($c->tenantId, $userId);

            foreach ($communicator->send(new MessageRequest($c->tenantId, $type->key, $type->module, [new Recipient($userId)], $variables, 'wf|' . $c->idempotencyKey, $c->runAsUserId)) as $o) {
                $outcomes++;

                if (! $o->created) {
                    $tally['again']++;
                } elseif (in_array($o->state, [MessageState::ACCEPTED, MessageState::DELIVERED], true)) {
                    $tally['sent']++;
                } elseif ($o->state === MessageState::WAITING) {
                    $tally['waiting']++;
                } elseif ($o->state === MessageState::UNKNOWN) {
                    $tally['unknown']++;
                } elseif ($o->code === 'observe_captured') {
                    $tally['captured']++;
                } elseif (in_array($o->code, ['floor_held', 'sandbox_not_allowlisted'], true)) {
                    $tally['held']++;
                } else {
                    $tally['refused']++;
                    $reason ??= $o->sentence;
                }
            }
        }

        if ($outcomes === 0) {
            throw new ActionRefused('None of those people has an address or an inbox this message can reach, so nothing was sent.');
        }

        $parts = [];
        $parts[] = $tally['sent'] > 0 ? $tally['sent'] . ' sent' : null;
        $parts[] = $tally['waiting'] > 0 ? $tally['waiting'] . ' waiting for the delivery clock' : null;
        $parts[] = $tally['unknown'] > 0 ? $tally['unknown'] . ' with no answer from the provider (to be checked, not sent again)' : null;
        $parts[] = $tally['captured'] > 0 ? $tally['captured'] . ' recorded but NOT sent: this organisation is in watch-only mode' : null;
        $parts[] = $tally['held'] > 0 ? $tally['held'] . ' held back: this server only sends to the test recipients' : null;
        $parts[] = $tally['refused'] > 0 ? $tally['refused'] . ' not sent (' . rtrim((string) $reason, '.') . ')' : null;
        $parts[] = $tally['again'] > 0 ? $tally['again'] . ' already handled by an earlier run of this step' : null;

        return new ActionResult($tally['sent'] + $tally['waiting'], ucfirst(implode('; ', array_filter($parts))) . '.');
    }

    private function nameOf(int $tenant, int $userId): string
    {
        try {
            $u = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name']);

            return $u === null ? '' : trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name));
        } catch (Throwable) {
            return '';
        }
    }
}
