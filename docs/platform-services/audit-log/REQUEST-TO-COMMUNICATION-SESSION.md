# Request to the Communication session (from the Audit Log work, 15 Dec 2026)

Nothing here was edited in your files. This is what the Audit Log needs from the Communication menu so that "who changed how we send messages?" is answerable from Platform Services → Audit Log, and what you get in return.

## What already works for you, with no change on your side

Every row written through `EventRecorder::record()` now gets, in the same insert: the actor's name, the record's name (when `config('audit.entity_refs')` knows the entity type), the module, a sentence, and the request facts. So any event you write is readable. A sentence is better when the event type has a catalogue entry (`app/Domain/Audit/Catalogue/*.php`, one entry per type).

## What is missing (found 15 Dec)

1. `RulesService::save()` ends with `Log::info('communication.rules.changed', ...)` (`app/Domain/Communication/Api/RulesService.php:206`). A log line is not an audit event: it is not in the Audit Log, it has no before and after, and it can be rotated away. Who changed the sending mode (`comm.mode`), and from what, is exactly an audit question.
2. Connecting, changing or removing a sending account (Google, SMTP, WhatsApp provider settings), and changing a template, are the other two things a reviewer will ask about. I did not look for their writers (you own them).

## The smallest change (inside your own transaction, after the business write succeeds, no try/catch)

```php
use App\Domain\Audit\Audit;

Audit::event('communication.rules_changed')          // catalogue entry below
    ->tenant($tenant)->actor($userId)
    ->subject('communication_rules', null, 'Sending rules')
    ->change($before, $after)                         // arrays keyed by the rule key, e.g. ['comm.mode' => 'draft'] => ['comm.mode' => 'send']
    ->write();
```

A catalogue entry goes in a NEW file (for example `app/Domain/Audit/Catalogue/Communication.php`, which you may own; the loader reads every file in that folder and refuses a type defined twice):

```php
return [
    'communication.rules_changed' => [
        'module' => 'platform', 'sub_module' => 'Communication', 'tier' => 'security', 'label' => 'Sending rules changed',
        'summary' => '{actor} changed how this organisation sends messages',
        'fields' => ['comm.mode' => ['label' => 'Sending mode', 'type' => 'status', 'kind' => 'status']],
    ],
];
```

Secrets (client secrets, tokens, API keys) are dropped by name by the audit system, but do not pass them at all. Put a type in `config('audit.fail_closed')` only if a failed audit row must stop the action; sending-mode changes are a good candidate.

## What you get back

The central screen, the History drawer of any record that has an `entity_type` and `entity_id`, and "My activity" list your events, filtered by organisation and by who may see them, with nothing more to build.
