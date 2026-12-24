<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Ai\AiRequestScope;
use App\Support\MenuRight;
use Illuminate\Support\Facades\DB;

/**
 * The person asking, as Help Guide needs to know them: who, which organisation, which role, and what that role holds on the Help screen's own menu row.
 *
 * The organisation and the user come from the scope the middleware built from the token, never from request input. The rights are the matrix's own answer (`MenuRight::can`, the same
 * call `RequirePlatformRight` makes for the route gate), asked per verb and remembered for this one request: an object is made for each request, so nothing is remembered across people.
 */
final class HelpGuideCaller
{
    /** @var array<string, bool> */
    private array $rights = [];

    private ?int $department = null;

    private bool $departmentKnown = false;

    public function __construct(public readonly int $userId, public readonly int $tenant, public readonly ?int $profileId)
    {
    }

    public static function fromScope(AiRequestScope $scope): self
    {
        return new self($scope->userId, $scope->selectedInstituteId, $scope->userProfileId);
    }

    /** For code that has the user and the organisation but no request scope (the Document Library upload). The profile is the user's own. */
    public static function forUser(int $userId, int $tenant): self
    {
        $profile = DB::table('tbluser')->where('id', $userId)->value('user_profile_id');

        return new self($userId, $tenant, $profile ? (int) $profile : null);
    }

    /** Does the role hold view / add / edit / delete on the Help Guide row? */
    public function can(string $verb): bool
    {
        if (array_key_exists($verb, $this->rights)) {
            return $this->rights[$verb];
        }

        $menuId = MenuRight::idForAccessLink(HelpGuides::menuLink());
        $allowed = $this->profileId !== null && $this->profileId > 0 && $menuId !== null && MenuRight::can($this->profileId, (int) $menuId, $this->tenant, $verb);

        return $this->rights[$verb] = $allowed;
    }

    /** Does the role hold VIEW on the screen at this access_link? (the `required_link` of an entry) */
    public function holdsView(string $accessLink): bool
    {
        $menuId = MenuRight::idForAccessLink($accessLink);

        return $this->profileId !== null && $this->profileId > 0 && $menuId !== null && MenuRight::can($this->profileId, (int) $menuId, $this->tenant, 'view');
    }

    public function department(): ?int
    {
        if (! $this->departmentKnown) {
            $value = DB::table('tbluser')->where('id', $this->userId)->value('department_id');
            $this->department = $value ? (int) $value : null;
            $this->departmentKnown = true;
        }

        return $this->department;
    }

    public function isMaster(): bool
    {
        return $this->tenant === HelpGuides::master();
    }

    /** `platform` when the person's organisation is the master organisation, else `tenant`. Set by the server, never by the client. */
    public function scopeName(): string
    {
        return $this->isMaster() ? HelpGuideEntry::SCOPE_PLATFORM : HelpGuideEntry::SCOPE_TENANT;
    }

    /** @return array{view: bool, add: bool, edit: bool, delete: bool} */
    public function allRights(): array
    {
        return ['view' => $this->can('view'), 'add' => $this->can('add'), 'edit' => $this->can('edit'), 'delete' => $this->can('delete')];
    }
}
