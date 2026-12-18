<?php

namespace App\Services\Fields\Policies;

use App\Domain\Fields\Actor;
use App\Domain\Fields\Policy\RecordPolicy;
use App\Support\MenuRight;

/**
 * The CRM records: a person may see or change a record's custom fields when the rights matrix lets them view or edit the screen that lists that kind of record (the same question the
 * CRM routes ask with `menuright:<id>,<verb>` or `platformright:<access_link>,<verb>`, answered by the same `MenuRight::can`). More than one row means either row is enough (contacts
 * and organizations are reached from both Marketing and Support; products and services have a row each).
 *
 * The record itself has already been proven to belong to `$orgId` (rule R3); this still refuses an actor who does not belong to that organisation.
 */
final class MenuRightPolicy implements RecordPolicy
{
    /**
     * @param  list<string>  $links  access_link of the menu rows
     * @param  list<int>  $menuIds  menu ids of rows that have no stable access_link
     */
    public function __construct(private readonly array $links = [], private readonly array $menuIds = [])
    {
    }

    public function canView(Actor $actor, int $orgId, int $recordId): bool
    {
        return $this->can($actor, $orgId, 'view');
    }

    public function canEdit(Actor $actor, int $orgId, int $recordId): bool
    {
        return $this->can($actor, $orgId, 'edit');
    }

    private function can(Actor $actor, int $orgId, string $action): bool
    {
        $profile = (int) ($actor->profileId ?? 0);

        if ($actor->orgId === null || $actor->orgId !== $orgId || $profile <= 0) {
            return false;
        }

        foreach ($this->resolvedMenuIds() as $menuId) {
            if (MenuRight::can($profile, $menuId, $orgId, $action)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function resolvedMenuIds(): array
    {
        $ids = array_map('intval', $this->menuIds);

        foreach ($this->links as $link) {
            $id = MenuRight::idForAccessLink((string) $link);

            if ($id !== null) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
