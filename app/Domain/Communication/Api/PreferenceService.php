<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Registry\TypeDef;
use App\Domain\Communication\Store\Templates;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * My Profile > Notifications, the channel dimension (CONTRACT.md 9a and 9b item 5): for each kind of message a person receives, which ways of sending they want it by.
 *
 * Only the signed-in person's own `user_preferences` rows are read or written (`comm_pref.<type>.<channel>` = `1` or `0`, the keys the resolver already reads at step 4); the
 * master e-mail switch (`notify_email`) and the ten `notify_event.*` switches keep their own calls and their meaning, and are READ here so a cell tells the truth about e-mail.
 *
 * A CELL IS A CATEGORY (one module's messages) BY A CHANNEL, and is one of four things:
 *   - not there at all: no message of that category is ever sent that way;
 *   - locked, ON, "Your organisation requires this message": every message of the category that is sent that way is a required one, which nobody may switch off;
 *   - locked, OFF: the organisation has no wording for it that way, so nothing would be sent whatever the person chose;
 *   - free: `on` is true while at least one optional message of the category is on for this person by that channel. Switching it writes every OPTIONAL message of the category
 *     and never touches a required one.
 */
final class PreferenceService
{
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'inapp'];

    /** @var array<string, array{0: string, 1: string}> module => [label, description] */
    private const CATEGORIES = [
        'organization' => ['Your organisation', 'Changes to your access and other news from your organisation.'],
        'hrms' => ['HR and people', 'Leave, performance reviews and messages from HR.'],
        'talent' => ['Recruitment', 'Hiring, onboarding and people leaving.'],
        'lms' => ['Learning', 'Courses, assignments and assessments.'],
        'competency' => ['Skills and capability', 'Assessments, certificates and development plans.'],
        'task' => ['Tasks', 'Tasks that are sent back or need you.'],
        'crm' => ['Sales and support', 'Leads, tickets, opportunities and invoices.'],
    ];

    public function __construct(private readonly Templates $templates = new Templates())
    {
    }

    /**
     * @return array{categories: list<array<string, mixed>>}
     */
    public function read(int $tenant, int $user): array
    {
        $stored = $this->stored($user);
        $categories = [];

        foreach ($this->byModule() as $module => $types) {
            $cells = [];

            foreach (self::CHANNELS as $channel) {
                $cell = $this->cell($tenant, $types, $channel, $stored);

                if ($cell !== null) {
                    $cells[$channel] = $cell['cell'];
                }
            }

            if ($cells !== []) {
                $categories[] = [
                    'key' => $module,
                    'label' => self::CATEGORIES[$module][0] ?? ucfirst($module),
                    'description' => self::CATEGORIES[$module][1] ?? '',
                    'channels' => $cells,
                ];
            }
        }

        return ['categories' => $categories];
    }

    /**
     * @return array{categories: list<array<string, mixed>>}
     *
     * @throws Refusal
     */
    public function write(int $tenant, int $user, string $category, string $channel, bool $on): array
    {
        $types = $this->byModule()[$category] ?? null;
        $cell = $types === null || ! in_array($channel, self::CHANNELS, true) ? null : $this->cell($tenant, $types, $channel, $this->stored($user));

        if ($cell === null) {
            throw Refusal::notFound('That choice was not found.');
        }

        if ($cell['cell']['locked']) {
            throw Refusal::conflict((string) $cell['cell']['reason']);
        }

        $now = now();

        foreach ($cell['switchable'] as $type) {
            DB::table('user_preferences')->updateOrInsert(
                ['user_id' => $user, 'device_id' => '', 'pref_key' => "comm_pref.{$type->key}.{$channel}"],
                fn (bool $exists): array => ['sub_institute_id' => $tenant, 'pref_value' => $on ? '1' : '0', 'updated_at' => $now] + ($exists ? [] : ['created_at' => $now]),
            );
        }

        return $this->read($tenant, $user);
    }

    /**
     * @param  list<TypeDef>  $types  every message of one category
     * @param  array<string, string>  $stored
     * @return array{cell: array{on: bool, locked: bool, reason: ?string}, switchable: list<TypeDef>}|null null: nothing of this category is ever sent this way
     */
    private function cell(int $tenant, array $types, string $channel, array $stored): ?array
    {
        $usable = array_values(array_filter($types, static fn (TypeDef $t): bool => in_array($channel, $t->channels, true)));

        if ($usable === []) {
            return null;
        }

        $worded = array_values(array_filter($usable, function (TypeDef $t) use ($tenant, $channel): bool {
            $words = $this->templates->effective($tenant, $t->key, $channel);

            return $words !== null && ($words['status'] ?? 'active') === 'active';
        }));
        $optional = array_values(array_filter($worded, static fn (TypeDef $t): bool => $t->category !== 'mandatory'));

        if ($worded === []) {
            return ['cell' => ['on' => false, 'locked' => true, 'reason' => 'Your organisation does not send this kind of message this way.'], 'switchable' => []];
        }

        if ($optional === []) {
            return ['cell' => ['on' => true, 'locked' => true, 'reason' => 'Your organisation requires this message.'], 'switchable' => []];
        }

        $on = false;
        foreach ($optional as $type) {
            $on = $on || $this->effectivelyOn($type, $channel, $stored);
        }

        return ['cell' => ['on' => $on, 'locked' => false, 'reason' => null], 'switchable' => $optional];
    }

    /** What the resolver would decide for this person at step 4: their own choice first, then (e-mail only) the master switch and the per-event switch. */
    private function effectivelyOn(TypeDef $type, string $channel, array $stored): bool
    {
        $own = $stored["comm_pref.{$type->key}.{$channel}"] ?? null;

        if ($own === '0' || $own === '1') {
            return $own === '1';
        }

        if ($channel === 'email') {
            if (array_key_exists('notify_email', $stored) && ! filter_var($stored['notify_email'], FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }

            return ($stored["notify_event.{$type->key}"] ?? null) !== '0';
        }

        return true;
    }

    /** @return array<string, list<TypeDef>> module => the kinds of message it owns, in the registry's order */
    private function byModule(): array
    {
        $out = [];

        foreach (MessageTypes::all() as $type) {
            $out[$type->module][] = $type;
        }

        // a stable order for the screen: the modules in the order the labels are listed, anything unlisted last
        $order = array_flip(array_keys(self::CATEGORIES));
        uksort($out, static fn (string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return $out;
    }

    /** @return array<string, string> */
    private function stored(int $user): array
    {
        try {
            return DB::table('user_preferences')
                ->where('user_id', $user)->where('device_id', '')
                ->where(static fn ($q) => $q->where('pref_key', 'like', 'comm_pref.%')->orWhere('pref_key', 'like', 'notify_event.%')->orWhere('pref_key', 'notify_email'))
                ->pluck('pref_value', 'pref_key')->map(static fn ($v): string => (string) $v)->all();
        } catch (Throwable) {
            return [];
        }
    }
}
