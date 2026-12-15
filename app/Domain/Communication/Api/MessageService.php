<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Account\ModuleMap;
use App\Domain\Communication\Core\CapabilityMatrix;
use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Send\SendOutcome;
use App\Domain\Communication\Store\Ledger;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Messages and Activity tabs (CONTRACT.md 9a): the ledger of one organisation as a person reads it, one message in full, and Retry.
 *
 * WHAT A PERSON IS NEVER SHOWN. A state a way of sending cannot prove ("delivered" on an e-mail) is shown as "Needs a check" and as `unknown`, never as itself. An address is always
 * masked. A message sent through a PERSON'S OWN account (a Google sign-in) shows its state and time and nothing about who it was for, what it said or why: its row is the
 * person's, not the organisation's. The text of a message (`body`) is shown only to somebody who may edit, and never for such an account. Anything a provider said passes through
 * `Redact::text` again on its way out.
 *
 * ISOLATION. Every query starts from the caller's organisation, so a message of another organisation is not found (404), never forbidden. On top of that, a caller who may see
 * only SOME modules is shown only those modules' messages (`$modules`), whether or not they named a module: the gate lets "any module row" in, and a record must not be read
 * through a door that was opened for another module.
 *
 * ABOUT THE `module` COLUMN. Messages made by `Communicator` carry the MESSAGE module (`hrms`, `talent` ...). Messages recorded by the seam under an older sender carry the MAILBOX
 * module (`hrit_management`, `talent_recruitment`, `default`). A filter for one module therefore matches both spellings of it.
 */
final class MessageService
{
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'push', 'inapp'];

    private const PROVIDERS = ['smtp' => 'Mail server', 'google_send' => 'Mail server', 'sms_http' => 'SMS gateway', 'whatsapp_cloud' => 'WhatsApp', 'fcm' => 'Push service', 'inapp' => 'Inbox'];

    public function __construct(private readonly AccountDirectory $accounts = new AccountDirectory(), private readonly Ledger $ledger = new Ledger())
    {
    }

    /**
     * @param  array<string, mixed>  $filters  module, state, channel, from, to, q
     * @param  list<string>|null  $modules  the modules the caller may read, null for all of them
     * @return array<string, mixed> `rows`, `page`, `per_page`, `total`, `has_more`
     *
     * @throws Refusal
     */
    public function list(int $tenant, string $zone, array $filters, int $page, int $limit, ?array $modules, bool $canEdit): array
    {
        $query = $this->scoped($tenant, $modules, isset($filters['module']) ? (string) $filters['module'] : null);
        $personKeys = $this->personKeys($tenant);
        $errors = [];

        foreach (['state' => MessageState::ALL, 'channel' => self::CHANNELS] as $field => $allowed) {
            if (($filters[$field] ?? '') !== '' && ! in_array($filters[$field], $allowed, true)) {
                $errors[$field] = ['That is not one of the choices.'];
            }
        }
        foreach (['from', 'to'] as $field) {
            if (($filters[$field] ?? '') !== '' && (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters[$field]) !== 1 || strtotime((string) $filters[$field]) === false)) {
                $errors[$field] = ['Write the date as year-month-day, like 2026-12-31.'];
            }
        }
        if ($errors !== []) {
            throw Refusal::invalid('Those filters could not be read.', $errors);
        }

        if (($filters['state'] ?? '') !== '') {
            $query->where('state', $filters['state']);
        }
        if (($filters['channel'] ?? '') !== '') {
            $query->where('channel', $filters['channel']);
        }
        if (($filters['from'] ?? '') !== '') {
            $query->where('created_at', '>=', $this->startOfDay((string) $filters['from'], $zone, 0));
        }
        if (($filters['to'] ?? '') !== '') {
            $query->where('created_at', '<', $this->startOfDay((string) $filters['to'], $zone, 1));
        }
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $this->search($query, trim((string) $filters['q']), $personKeys);
        }

        $total = (clone $query)->count();
        $found = $query->orderByDesc('id')->forPage($page, $limit)->get();
        $labels = $this->accountLabels($tenant, $zone);

        return [
            'rows' => $found->map(fn (object $r): array => $this->row($r, $zone, $labels, $personKeys, $canEdit))->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $limit,
            'has_more' => ($page * $limit) < $total,
        ];
    }

    /**
     * @param  list<string>|null  $modules
     * @return array<string, mixed>|null null: no such message in this organisation
     */
    public function detail(int $tenant, int $id, string $zone, ?array $modules, bool $canEdit): ?array
    {
        $r = $this->find($tenant, $id, $modules);

        if ($r === null) {
            return null;
        }

        $personKeys = $this->personKeys($tenant);
        $person = $this->isPersonOwned($r, $personKeys);
        $row = $this->row($r, $zone, $this->accountLabels($tenant, $zone), $personKeys, $canEdit);
        $verdict = $this->verdict($r, $canEdit);

        $timeline = [];
        try {
            foreach (DB::table(Ledger::EVENT)->where('message_id', $id)->where('sub_institute_id', $tenant)->orderBy('at')->orderBy('id')->get(['state', 'source', 'detail', 'at']) as $event) {
                $timeline[] = [
                    'at_label' => (string) When::label((string) $event->at, $zone),
                    'state' => (string) $event->state,
                    'sentence' => $person || $event->detail === null || trim((string) $event->detail) === '' ? $this->wordsFor($r, (string) $event->state) : (string) Redact::text((string) $event->detail, 500),
                    'source' => (string) $event->source,
                ];
            }
        } catch (Throwable) {
            // no event table on this host: the row still stands
        }

        $why = [];
        foreach ((array) json_decode((string) $r->why, true) as $line) {
            if (is_array($line) && isset($line['sentence'])) {
                $why[] = ['step' => (string) ($line['step'] ?? ''), 'passed' => (bool) ($line['passed'] ?? false), 'sentence' => (string) Redact::text((string) $line['sentence'], 500)];
            }
        }

        unset($row['can']);

        return $row + [
            'provider_label' => self::PROVIDERS[SendOutcome::driverFor($r->account_key, (string) $r->channel)] ?? 'Mail server',
            'attempts' => (int) $r->attempt,
            'timeline' => $timeline,
            'why' => $why,
            'body' => $canEdit && ! $person && $r->body !== null ? (string) $r->body : null,
            'can' => ['retry' => $verdict[0], 'retry_sentence' => $verdict[0] ? null : $verdict[1]],
        ];
    }

    /**
     * A new attempt on a message that never reached the provider. The row goes back to `waiting` with its attempt count kept (the delivery clock's own claim then adds one) and is
     * tried now. Only the person whose press changes the row first wins: two presses cannot send twice.
     *
     * @param  list<string>|null  $modules
     * @param  callable(?string): bool  $mayEdit  does the caller hold the edit right for this module (null: no module is known)?
     * @return array{result: array{state: string, state_label: string, sentence: string}, message: array<string, mixed>}
     *
     * @throws Refusal
     */
    public function retry(int $tenant, int $id, string $zone, ?array $modules, callable $mayEdit, Attempt $attempt): array
    {
        $r = $this->find($tenant, $id, $modules) ?? throw Refusal::notFound('That message was not found.');
        $canEdit = $mayEdit($this->rightsModuleOf((string) $r->module));
        [$allowed, $sentence] = $this->verdict($r, $canEdit);

        if (! $allowed) {
            throw Refusal::conflict((string) $sentence);
        }

        $moved = DB::table(Ledger::MESSAGE)->where('id', $id)->where('sub_institute_id', $tenant)->where('state', $r->state)->update([
            'state' => MessageState::WAITING, 'not_before' => null, 'claimed_by' => null, 'lease_expires_at' => null, 'reason_code' => null, 'reason' => null,
            // a retry that is older than the expiry would be closed at once as "waited too long"
            'expires_at' => gmdate('Y-m-d H:i:s', time() + max(1, (int) config('communication.expire_days', 7)) * 86400),
            'updated_at' => Ledger::nowUtc(),
        ]);

        if ($moved !== 1) {
            throw Refusal::conflict('Somebody else has just sent this message again.');
        }

        $this->ledger->event($id, $tenant, 'retry:' . (int) $r->attempt . ':' . Str::random(8), MessageState::WAITING, 'person', 'A person asked for it to be sent again.');

        $done = $attempt->run($id, 'retry');
        $now = $this->find($tenant, $id, $modules);
        $state = $done['state'] ?? MessageState::WAITING;

        return [
            'result' => [
                'state' => $state,
                'state_label' => $now === null ? 'Needs a check' : $this->shown($now, $state)[1],
                'sentence' => $done['sentence'] ?? 'It is waiting for the delivery clock to send it.',
            ],
            'message' => $this->detail($tenant, $id, $zone, $modules, true) ?? [],
        ];
    }

    // ── rows ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, string>  $labels
     * @param  list<string>  $personKeys
     * @return array<string, mixed>
     */
    private function row(object $r, string $zone, array $labels, array $personKeys, bool $canEdit): array
    {
        $person = $this->isPersonOwned($r, $personKeys);
        [$state, $label] = $this->shown($r, (string) $r->state);
        $type = MessageTypes::find((string) $r->type_key);

        return [
            'id' => (int) $r->id,
            'created_at_label' => (string) When::label((string) $r->created_at, $zone),
            'module' => (string) $r->module,
            'type_label' => $type?->label ?? ucfirst(str_replace(['_', '.'], ' ', (string) $r->type_key)),
            'channel' => (string) $r->channel,
            'recipient_label' => $person ? 'A private message' : $this->recipient($r),
            'state' => $state,
            'state_label' => $label,
            'reason_sentence' => $person || $r->reason === null || trim((string) $r->reason) === '' ? null : Redact::text((string) $r->reason),
            'account_label' => $r->account_key === null ? null : ($labels[$r->account_key] ?? null),
            'can' => ['retry' => $this->verdict($r, $canEdit)[0]],
        ];
    }

    /** @return array{0: string, 1: string} the state to show, and its words */
    private function shown(object $r, string $state): array
    {
        $driver = SendOutcome::driverFor($r->account_key, (string) $r->channel);

        return CapabilityMatrix::canReport($driver, $state)
            ? [$state, CapabilityMatrix::label($driver, $state)]
            : [MessageState::UNKNOWN, 'Needs a check'];
    }

    private function wordsFor(object $r, string $state): string
    {
        return $this->shown($r, $state)[1];
    }

    /**
     * May this message be sent again, and if not, why. A message never reached the provider when it has no provider id and no send time; one that did, or that may have
     * (`unknown`), is never sent again from here: that could put it in front of the person twice.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function verdict(object $r, bool $canEdit): array
    {
        $state = (string) $r->state;
        $reached = $r->provider_message_id !== null || $r->sent_at !== null;

        try {
            if ($state === MessageState::UNKNOWN) {
                return [false, 'Check with the provider before sending it again.'];
            }

            if (! $canEdit) {
                return [false, 'You do not have the right to send messages again.'];
            }

            if ($r->source !== 'communicator') {
                return [false, 'This message was sent by an older screen, so it cannot be sent again from here.'];
            }

            if (MessageState::retryable($state, $reached)) {
                return [true, null];
            }
        } catch (Throwable) {
            return [false, 'This message cannot be sent again from here.'];
        }

        // an in-app notice has no provider: it is written straight into the person's inbox
        if ((string) ($r->channel ?? '') === 'inapp' && in_array($state, [MessageState::ACCEPTED, MessageState::DELIVERED, MessageState::READ], true)) {
            return [false, "It is already in the person's inbox, so it cannot be sent again from here."];
        }

        return [false, match ($state) {
            MessageState::WAITING, MessageState::SENDING => 'It is still on its way.',
            MessageState::ACCEPTED, MessageState::DELIVERED, MessageState::READ => 'The provider already has this message, so it cannot be sent again from here.',
            MessageState::BOUNCED => 'This message bounced back. Send a new message instead.',
            default => 'The provider already took this message, so sending it again could reach the person twice.',
        }];
    }

    private function recipient(object $r): string
    {
        $name = trim((string) ($r->to_name ?? ''));

        if ($name !== '') {
            return $name;
        }

        $address = trim((string) ($r->to_address ?? ''));

        if ($address === '') {
            return 'A person in this organisation';
        }

        return str_contains($address, '@') ? RulesService::maskEntry($address) : (RulesService::maskPhone($address) ?? 'A phone number');
    }

    // ── queries ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  list<string>|null  $modules */
    private function find(int $tenant, int $id, ?array $modules): ?object
    {
        return $this->scoped($tenant, $modules, null)->where('id', $id)->first();
    }

    /**
     * The caller's organisation, narrowed to the modules the caller may read (and to the one they named, if any).
     *
     * @param  list<string>|null  $modules
     */
    private function scoped(int $tenant, ?array $modules, ?string $named): Builder
    {
        $query = DB::table(Ledger::MESSAGE)->where('sub_institute_id', $tenant);
        $named = $named === null || trim($named) === '' ? null : trim($named);

        if ($named !== null && in_array($named, Rights::MODULES, true)) {
            return $this->onlyModules($query, $modules === null || in_array($named, $modules, true) ? [$named] : []);
        }

        if ($named !== null) {
            // a module name that is not one of the seven: only somebody who may read everything can ask for it
            return $modules === null ? $query->where('module', $named) : $query->whereRaw('1 = 0');
        }

        return $modules === null ? $query : $this->onlyModules($query, $modules);
    }

    /** @param  list<string>  $modules */
    private function onlyModules(Builder $query, array $modules): Builder
    {
        $values = [];

        foreach ($modules as $module) {
            $values[] = $module;
            $box = ModuleMap::mailbox($module);

            // the mailbox spelling of the module; `default` (the mailbox of everything with none of its own) belongs to the organisation row only
            if ($box !== 'default') {
                $values[] = $box;
            }
            if ($module === 'organization') {
                $values[] = 'default';
            }
        }

        return $values === [] ? $query->whereRaw('1 = 0') : $query->whereIn('module', array_values(array_unique($values)));
    }

    /** @param  list<string>  $personKeys */
    private function search(Builder $query, string $q, array $personKeys): void
    {
        $text = trim((string) preg_replace('/[%_\\\\]+/', ' ', $q));
        $like = '%' . $text . '%';
        $needle = mb_strtolower($text);
        $byLabel = array_keys(array_filter(MessageTypes::all(), static fn ($type): bool => str_contains(mb_strtolower($type->label), $needle)));

        $query->where(function (Builder $w) use ($like, $byLabel, $personKeys): void {
            $w->where('type_key', 'like', $like);

            if ($byLabel !== []) {
                $w->orWhereIn('type_key', $byLabel);
            }

            // who a message was for is searchable except where the message is a person's own
            $w->orWhere(function (Builder $who) use ($like, $personKeys): void {
                $who->where(function (Builder $name) use ($like): void {
                    $name->where('to_name', 'like', $like)->orWhere('to_address', 'like', $like);
                });

                if ($personKeys !== []) {
                    $who->where(function (Builder $own) use ($personKeys): void {
                        $own->whereNull('account_key')->orWhereNotIn('account_key', $personKeys);
                    });
                }
            });
        });
    }

    /** `YYYY-MM-DD` at midnight in the organisation's zone, plus `$days`, as the UTC text the ledger stores. */
    private function startOfDay(string $date, string $zone, int $days): string
    {
        try {
            $day = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone($zone));
        } catch (Throwable) {
            $day = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'));
        }

        return $day->modify("+{$days} day")->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<string, string> account key => the words a person knows it by */
    private function accountLabels(int $tenant, string $zone): array
    {
        $labels = ['platform:smtp' => "The platform's own mail server"];

        foreach ($this->accounts->rows($tenant, $zone) as $row) {
            $labels[$row['key']] = (string) $row['label'];
        }

        return $labels;
    }

    /** @return list<string> `google:<id>` of every account that belongs to one person */
    private function personKeys(int $tenant): array
    {
        try {
            if (! Schema::hasTable('g2g_comm_account')) {
                return [];
            }

            return DB::table('g2g_comm_account')->where('sub_institute_id', $tenant)->where('owner_kind', 'person')->pluck('id')->map(static fn ($id): string => 'google:' . $id)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param  list<string>  $personKeys */
    private function isPersonOwned(object $r, array $personKeys): bool
    {
        return $r->account_key !== null && in_array($r->account_key, $personKeys, true);
    }

    /** The Platform Services row that governs a message of this ledger module, or null when none is known (an older sender's own module). */
    private function rightsModuleOf(string $module): ?string
    {
        if (in_array($module, Rights::MODULES, true)) {
            return $module;
        }

        if ($module === 'default') {
            return 'organization';
        }

        foreach (Rights::MODULES as $candidate) {
            if (ModuleMap::mailbox($candidate) === $module) {
                return $candidate;
            }
        }

        return null;
    }
}
