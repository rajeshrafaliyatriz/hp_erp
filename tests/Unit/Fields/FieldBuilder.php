<?php

namespace Tests\Unit\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\FieldType;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;

/**
 * Builds the value objects for these tests with plain defaults, so a test names only what it is about. It is not a test (its name does not end in "Test"). An unknown key is an
 * error on purpose: a typo in a test must not quietly build a different field.
 */
final class FieldBuilder
{
    /** @param array<string, mixed> $with  the constructor arguments to change, by name */
    public static function definition(array $with = []): FieldDefinition
    {
        $id = $with['id'] ?? 1;

        return new FieldDefinition(...array_merge([
            'id' => $id,
            'entity' => 'employee',
            'key' => 'field_' . $id,
            'label' => 'Field ' . $id,
            'type' => FieldType::TEXT,
            'scope' => Scope::ORG,
            'ownerOrgId' => 1,
            'state' => State::ACTIVE,
            'required' => false,
            'sortOrder' => 0,
            'helpText' => null,
            'options' => [],
            'numberMin' => null,
            'numberMax' => null,
            'preset' => null,
            'pattern' => null,
            'viewRoles' => [],
            'editRoles' => [],
            'sensitive' => false,
            'section' => null,
            'legacyCommonToAll' => false,
            'originOrgId' => null,
        ], $with));
    }

    /** @param array<string, mixed> $with */
    public static function actor(array $with = []): Actor
    {
        return new Actor(...array_merge([
            'userId' => 1,
            'orgId' => 1,
            'roleKey' => 'employee',
            'profileId' => 1,
            'isPlatformOwner' => false,
            'isDelegate' => false,
        ], $with));
    }

    /**
     * The choices of a dropdown / pickmany: every value in `$active` is on offer, every value in `$inactive` was taken away.
     *
     * @param  list<string>  $active
     * @param  list<string>  $inactive
     * @return list<array{value: string, label: string, active: bool}>
     */
    public static function choices(array $active, array $inactive = []): array
    {
        $options = [];

        foreach ($active as $value) {
            $options[] = ['value' => (string) $value, 'label' => strtoupper((string) $value), 'active' => true];
        }

        foreach ($inactive as $value) {
            $options[] = ['value' => (string) $value, 'label' => strtoupper((string) $value), 'active' => false];
        }

        return $options;
    }
}
