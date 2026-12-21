<?php

namespace App\Domain\MasterSetup\Registry;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Scope;

/**
 * An AREA of Master Setup: one business policy an organisation can set (Leave policy, later Probation, Priority and SLA ...).
 *
 * An area is a small class that says (a) what it is called and where it lives (module), (b) which levels it may be given to (`scopes`), (c) what can be set (`settings`, each with the code
 * that reads it), (d) how to clean and check a payload, (e) how to say a payload in one plain sentence, and (f) what it does to a real person (`preview`, computed by the SAME function the
 * module uses, so the preview cannot disagree with the result).
 *
 * Adding an area is one class and one line in `config/master_setup.php`. Nothing else in the spine changes.
 */
abstract class Area
{
    public const VERSIONED_POLICY = 'versioned_policy';

    abstract public function key(): string;

    /** The module key as the platform names it (`hrms`, `talent`, `task`, `competency`, `lms`, `crm`, `support`, `organization`). */
    abstract public function module(): string;

    abstract public function title(): string;

    /** One line, in the words of the person who sets it: what this controls. */
    abstract public function purpose(): string;

    /** @return list<string> the levels this area may be given to */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    /** @return list<SettingDef> */
    abstract public function settings(): array;

    /** Classes (other than the settings' own readers) that must exist for the area to work, e.g. its preview. @return list<string> */
    public function requiredClasses(): array
    {
        return [];
    }

    /**
     * Clean and check a payload for this organisation. Returns the payload exactly as it will be stored; throws `PolicyException` with a message per field.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    abstract public function normalise(int $tenant, array $payload): array;

    /**
     * The policy in plain sentences, one per thing it covers (for the list row, the preview and the history).
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{key: string, label: string, sentence: string, short: string}>  `short` is the first two sentences, for a list row
     */
    abstract public function sentences(int $tenant, array $payload): array;

    /**
     * What this policy does to one real person, computed by the module's own function.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $subject  who and from when (`user_id`, `as_of`)
     * @return array<string, mixed>
     */
    abstract public function preview(int $tenant, array $payload, array $subject): array;

    /** Everything a screen needs to draw the area's form besides the settings: lists to pick from (leave types, months ...), served by the API, never typed into the front end. @return array<string, mixed> */
    public function pickers(int $tenant): array
    {
        return [];
    }

    /**
     * Starting points offered when someone makes a NEW policy: labelled EXAMPLES, never legal advice and never a default that applies by itself. Served by the API so the screen
     * hard-codes none of them.
     *
     * @return list<array{key: string, label: string, hint: string, rules: array<string, mixed>}>
     */
    public function presets(): array
    {
        return [];
    }

    /**
     * Whether the module is OBEYING this area yet, for areas that have an on / off (leave: the organisation is on the old path until someone turns the new policy on). Null means the
     * area has no such switch: a saved policy is simply in force from its date. Otherwise `['live' => bool, 'from' => ?string]`, and the screen says "Not live / Live from ..." from it.
     *
     * @return array{live: bool, from: ?string}|null
     */
    public function liveState(int $tenant, string $today): ?array
    {
        return null;
    }

    /**
     * For an area with an on / off: what turning it on would do, shown BEFORE anyone confirms. Null means the area has no on / off (the API then answers "not found").
     * Shape: `['ready' => bool, 'blockers' => list<string>, 'people' => int, 'modes' => list<array{id: string, label: string}>, 'default_mode' => string, 'opening' => list<array{person: string, leave_type: string, remaining: float, by_policy: float}>, 'differences' => list<array{person: string, leave_type: string, old: float, new: float, reason: string}>]`.
     *
     * `modes` are the ways people can start when it is turned on (leave: `legacy` = the days they have left now, `policy` = the new rules as if they had applied since the leave year began), each with
     * the words to show, and `default_mode` is the id to preselect. In every `opening` row `remaining` is the opening of the `legacy` mode and `by_policy` the opening of the `policy` mode. An area
     * with nothing to choose gives no modes (an empty list) and the screen shows no choice.
     *
     * @return array<string, mixed>|null
     */
    public function turnOnPreview(int $tenant, string $today): ?array
    {
        return null;
    }

    /**
     * Turn the area on from `$from` (today or later). Throws `PolicyException` when it cannot, with a sentence a person understands.
     *
     * `$options['mode']` is the id of one of the preview's `modes` (leave: how people start). Anything else, or nothing, means the preview's `default_mode`; a wrong value is never an error.
     *
     * @param  array<string, mixed>  $options
     */
    public function turnOn(int $tenant, string $from, int $actorId, string $today, array $options = []): void
    {
        throw PolicyException::notFound('This cannot be turned on.');
    }

    /** Turn the area off from `$from`: the module goes back to how it worked before. */
    public function turnOff(int $tenant, string $from, int $actorId, string $today): void
    {
        throw PolicyException::notFound('This cannot be turned off.');
    }

    /**
     * Called by the API after a payload is cleaned and BEFORE it is stored: a place for a rule that needs more than the payload (leave: the leave year cannot be changed once the
     * policy is live). Throw `PolicyException` to refuse; the screen shows the message.
     *
     * @param  array<string, mixed>  $payload  the cleaned payload
     */
    public function beforeSave(int $tenant, string $scopeType, string $scopeId, array $payload, string $today): void
    {
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'key' => $this->key(),
            'module' => $this->module(),
            'title' => $this->title(),
            'purpose' => $this->purpose(),
            'archetype' => self::VERSIONED_POLICY,
            'scopes' => $this->scopes(),
            'settings' => array_map(static fn (SettingDef $s): array => $s->toArray(), $this->settings()),
        ];
    }

    /**
     * Readers that do not exist yet. Empty means the area is whole.
     *
     * @return list<string>
     */
    public function missingReaders(): array
    {
        $missing = [];
        foreach ($this->settings() as $setting) {
            if ($setting->readers === []) {
                $missing[] = $setting->key . ' (no reader declared)';
            }
            foreach ($setting->readers as $reader) {
                if (! self::readerExists($reader)) {
                    $missing[] = $reader;
                }
            }
        }
        foreach ($this->requiredClasses() as $class) {
            if (! class_exists($class)) {
                $missing[] = $class;
            }
        }

        return array_values(array_unique($missing));
    }

    public static function readerExists(string $reader): bool
    {
        [$class, $method] = array_pad(explode('::', $reader, 2), 2, '');

        return $class !== '' && $method !== '' && class_exists($class) && method_exists($class, $method);
    }
}
