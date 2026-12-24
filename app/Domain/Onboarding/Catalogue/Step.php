<?php

namespace App\Domain\Onboarding\Catalogue;

use App\Domain\Onboarding\Proof\Proof;
use App\Support\RoleKey;
use InvalidArgumentException;

/**
 * One thing a person can do, with a proof that it is done (CONTRACT.md sections 1 and 3).
 *
 *   key          `module.name`, e.g. `hrms.leave_types` (the module is the journey it belongs to; at most 96 characters, because the state store keys on it)
 *   kind         `setup` (configure) or `use` (a first real action)
 *   scope        `org` (the whole organisation shares the progress) or `user` (this person only)
 *   title ... actionLink   the words a person reads; plain, no technical terms (the catalogue's own integrity test holds Track C to the copy rules)
 *   gate         the screen and the right the step needs (the safety check)
 *   audience     the role keys the step is FOR (relevance, not safety); `['*']` means anyone who passes the gate
 *   proof        how "done" is decided
 *   after        step keys that must be done first; a step with an unfinished prerequisite is `waiting`, not offered
 *   skippable    only these can be skipped; "skipped" is its own status, never merged into done
 */
final readonly class Step
{
    public const KINDS = ['setup', 'use'];

    public const SCOPES = ['org', 'user'];

    /** @var list<string> */
    public array $audience;

    /** @var list<string> */
    public array $after;

    /**
     * @param  list<string>  $audience
     * @param  list<string>  $after
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $scope,
        public string $title,
        public string $why,
        public string $doneWhen,
        public Gate $gate,
        public string $actionLabel,
        public string $actionLink,
        array $audience,
        public Proof $proof,
        array $after = [],
        public bool $skippable = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $key) !== 1 || strlen($key) > 96) {
            throw new InvalidArgumentException("A step key is `module.name` in lower case (at most 96 characters), got '{$key}'.");
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Step {$key}: kind is setup or use, got '{$kind}'.");
        }
        if (! in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException("Step {$key}: scope is org or user, got '{$scope}'.");
        }
        if ($scope === 'org' && $proof->perUser()) {
            throw new InvalidArgumentException("Step {$key}: an organisation step cannot carry a proof of one person's own rows.");
        }

        $audience = array_values(array_unique(array_map('strval', $audience)));

        if ($audience === []) {
            throw new InvalidArgumentException("Step {$key}: an audience is ['*'] or a list of role keys.");
        }
        if (in_array('*', $audience, true) && count($audience) > 1) {
            throw new InvalidArgumentException("Step {$key}: ['*'] stands alone in an audience.");
        }
        foreach ($audience as $role) {
            if ($role !== '*' && ! in_array($role, RoleKey::ALL, true)) {
                throw new InvalidArgumentException("Step {$key}: '{$role}' is not a role key.");
            }
        }

        $after = array_values(array_unique(array_map('strval', $after)));

        if (in_array($key, $after, true)) {
            throw new InvalidArgumentException("Step {$key} cannot come after itself.");
        }

        $this->audience = $audience;
        $this->after = $after;
    }

    /** The journey this step belongs to: the part of the key before the dot. */
    public function module(): string
    {
        return explode('.', $this->key, 2)[0];
    }

    /** Is this step for everyone who passes the gate? */
    public function isForEveryone(): bool
    {
        return $this->audience === ['*'];
    }

    public function isForRole(?string $roleKey): bool
    {
        return $this->isForEveryone() || ($roleKey !== null && in_array($roleKey, $this->audience, true));
    }

    /** A derived step is proved by data and can never be completed by hand. */
    public function isDerived(): bool
    {
        return ! $this->proof->isManual();
    }
}
