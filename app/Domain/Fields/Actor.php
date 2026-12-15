<?php

namespace App\Domain\Fields;

/**
 * Who is asking, as far as custom fields are concerned. The caller builds it from the token owner and never from a header or an input (rule R5), so everything in it is
 * already trusted here.
 *
 * `roleKey` is the normalised role key of the user (the `RoleKey`, never the raw role name; it can be null). `isDelegate` marks a parent organisation's account working inside
 * a branch. `isPlatformOwner` is `RequirePlatformOwner::isOwner`: it lets a person manage platform fields and passes a field's role lists, and nothing else.
 */
final readonly class Actor
{
    /** The roles that count as privileged for sensitive fields: they may see a sensitive field in a list or an export (masked, unless the field names them as editors). */
    public const PRIVILEGED_ROLES = ['administrator', 'hr_manager', 'hr_executive'];

    public function __construct(
        public int $userId,
        public ?int $orgId,
        public ?string $roleKey,
        public ?int $profileId,
        public bool $isPlatformOwner = false,
        public bool $isDelegate = false,
    ) {
    }

    /**
     * True when this actor's role key is one of `$roleKeys`. Compared in lower case with the spaces trimmed; an actor with no role never matches, and neither does an empty list.
     *
     * @param  list<string>  $roleKeys
     */
    public function hasAnyRole(array $roleKeys): bool
    {
        $mine = self::roleText($this->roleKey);

        if ($mine === '') {
            return false;
        }

        foreach ($roleKeys as $key) {
            if (self::roleText($key) === $mine) {
                return true;
            }
        }

        return false;
    }

    /** True when the role is one of `PRIVILEGED_ROLES`. A platform owner is not "privileged" by role; the resolver lets a platform owner pass separately. */
    public function hasPrivilegedRole(): bool
    {
        return $this->hasAnyRole(self::PRIVILEGED_ROLES);
    }

    private static function roleText(mixed $key): string
    {
        return is_string($key) ? strtolower(trim($key)) : '';
    }
}
