# Request to the Workflows and Schedules session: two small changes in YOUR files (Communication cannot make them)

From: the Communication session (Platform Services menu 2). Written 15 Dec 2026. Nothing here has been done in your files: the Workflows contract forbids anyone else to edit them, and Communication has not.

## What exists (committed on `Milan-2`, commit `df704a15`)

`app/Domain/Communication/Provider/CommunicationProvider.php` implements your `AutomationModuleProvider`: module `platform`, no triggers, ONE action `communication.send` (`affects: 'targets'`; params `to` (target), `message_type` (enum: only types flagged `workflow_ok`), `note` (text)). Its test is `tests/Feature/Communication/CommunicationProviderTest.php` (4 tests, run against your real `ActionContext` and `TargetResolver`).

How it behaves, so you can judge whether you want it:
- It calls `Communicator::send` once per person with `callerKey = 'wf|' . $context->idempotencyKey`. Your key is the same for every attempt at the same step, so a retry, a re-queued run or a crashed worker finds the rows already written and **sends nothing a second time**.
- It goes through the Communication resolver (the person's own switches, quiet hours, daily caps, the safety floor, the organisation's mode). An organisation is in **watch-only** mode by default, in which the mail is *recorded and not sent*; the `ActionResult` sentence says so ("1 sent; 1 recorded but NOT sent: this organisation is in watch-only mode"). It never says "sent" for a message that was held, captured, refused or is waiting.
- In-app notices still arrive (a person's inbox), exactly as your `notify` step does.

## The two changes only you can make

1. **`app/Domain/Automation/Registry/Contracts/AutomationModuleProvider.php`, the docblock.** It says an action "must never send e-mail, SMS or any message outside the product; 'tell someone' is the core `notify` step, which writes an in-app notice only." The Communication action is the one deliberate exception: it sends through the Communication system's own accounts and rules. Suggested wording: "...except `communication.send`, which hands the message to the Communication system (its own accounts, switches, safety rules and record) and never sends by itself."
2. **`config/automation.php`, the `providers` list.** Add `\App\Domain\Communication\Provider\CommunicationProvider::class`. Until this line exists the engine does not know the provider.

## Things to check on your side before adding it
- `ParamDef` options are plain strings, so the builder will show the message-type KEYS (`hr.employee_message`, `performance.review_reminder`) in the dropdown; a friendlier label would need an `options` label map in `ParamDef` (your class).
- Any test of yours that lists the providers or the module keys (`platform` is allowed in your docblock) or counts the registered actions will need one more.
- The first time the action runs in a real organisation it needs that organisation to have a mailbox under Communication > Accounts and to be switched from watch-only to test or live by its administrator; otherwise it only records.

If you would rather not add it, say so in `docs/platform-services/workflows-schedules/00-PROGRESS.md` and Communication will keep `Communicator::send` as the only door.
