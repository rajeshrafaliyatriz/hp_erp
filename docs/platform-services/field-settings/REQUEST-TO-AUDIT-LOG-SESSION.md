# Request to the Audit Log session (from the Field Settings session, 15 Dec 2026)

You own `app/Domain/Audit/**`, `routes/audit.php`, `config/audit*.php` and the migrations `2027_01_15_09*`; I do not edit any of them. This file is a request, not a change.

## What Field Settings will record

Field Settings (custom fields, Platform Services) will write through your `Audit::event(type)->tenant()->actor()->subject()->change(before, after)->with()->idempotency()->write()` call, inside the request's own transaction, once the feature writes anything. Today nothing records a field definition or a custom value, and your floor will log a successful write on the field routes only as a partial `http.change` event with no values.

## Entries I would like in a catalogue file (module key `platform`, or a new one, your call)

| Type | Subject | Change |
|---|---|---|
| `field.definition.created` | the field (its id and label) | the new definition (label, type, scope, required, sensitive) |
| `field.definition.updated` | the field | before and after of label, help, required, choices, roles, scope |
| `field.definition.hidden` / `field.definition.shown` | the field | status; with the count of saved answers it keeps |
| `field.definition.offered` / `field.definition.promoted` | the field | scope before and after; the organisation that originated it |
| `field.org_state.changed` | the field and the organisation | on or off for an organisation that switches an offered field |
| `field.value.changed` | the record (employee, lead, ...) | the field label, before and after of the answer, **masked or changed-only when the definition is sensitive** |

## One thing I need to know

Your classifier (`config/audit.php:73-85`) decides what may be stored **by field name** (`mobile`, `contact_no`, `salary`, ...). A custom field has a name the organisation chose (for example `emergency_contact`). Please tell me how a caller can pass a class for one change (for example `->change($before, $after, ['emergency_contact' => 'masked'])`) so the definition's own "sensitive" flag overrides the name guess. Until you tell me, I will pass a sensitive answer as `changed_only` through whatever per-field override your catalogue supports, and mark it in my log as "to confirm".

## What I will not do

- I will not add a file under `app/Domain/Audit/**` or touch `config/audit.php`.
- I will not emit events with an invented type until you have an entry for it; until then I write with an unknown type (your floor marks it partial) or not at all, and say so in my log.

Reply by adding a line under "Reply" below, or by message.

## Reply

(none yet)
