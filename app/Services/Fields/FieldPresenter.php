<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\FieldAuthority;
use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Scope;

/**
 * Domain objects as the JSON the screens read (CONTRACT.md section 9). No decisions are made here: who sees what was decided by the resolver, and this only describes the result.
 */
final class FieldPresenter
{
    /** The mask a person sees where a sensitive answer is hidden from them. Never the answer. */
    public const MASK = '••••';

    /**
     * One field as a row of the editor.
     *
     * @param  array<string, mixed>  $extra  `org_on`, `answers`
     * @return array<string, mixed>
     */
    public static function row(FieldDefinition $d, ?int $orgId, Actor $actor, bool $mayManage, array $extra = []): array
    {
        return [
            'id' => $d->id,
            'key' => $d->key,
            'label' => $d->label,
            'type' => $d->type,
            'required' => $d->required,
            'help_text' => $d->helpText,
            'section' => $d->section,
            'state' => $d->state,
            'scope' => $d->scope,
            'owner' => self::owner($d, $orgId),
            'sensitive' => $d->sensitive,
            'view_roles' => $d->viewRoles,
            'edit_roles' => $d->editRoles,
            'options' => array_map(static fn (array $o): array => ['value' => $o['value'], 'label' => $o['label'], 'active' => $o['active']], $d->options),
            'number_min' => $d->numberMin,
            'number_max' => $d->numberMax,
            'preset' => $d->preset,
            'answers' => 0,
            'can_edit' => $mayManage && FieldAuthority::canManage($d, $orgId, $actor),
        ] + $extra;
    }

    /**
     * One field as a form needs it (what the person may do with it, and, when a record was asked for, its answer).
     *
     * @return array<string, mixed>
     */
    public static function resolved(ResolvedField $r, ?string $value, bool $withValue): array
    {
        $d = $r->definition;
        $out = [
            'id' => $d->id,
            'key' => $d->key,
            'label' => $d->label,
            'type' => $d->type,
            'required' => $r->required,
            'editable' => $r->editable,
            'masked' => $r->masked,
            'help_text' => $d->helpText,
            'section' => $d->section,
            // A choice that was taken away is kept for old answers to read; a form offers only the live ones.
            'options' => array_values(array_map(
                static fn (array $o): array => ['value' => $o['value'], 'label' => $o['label']],
                array_filter($d->options, static fn (array $o): bool => $o['active']),
            )),
            'number_min' => $d->numberMin,
            'number_max' => $d->numberMax,
            'preset' => $d->preset,
            'reason' => $r->reason,
        ];

        if ($withValue) {
            $out['value'] = self::shown($r, $value);
        }

        return $out;
    }

    /** The answer as this person may see it: a masked answer is replaced by the mask (or stays empty), never sent. */
    public static function shown(ResolvedField $r, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $r->masked ? self::MASK : $value;
    }

    /** `this` = made by the asking organisation; `group` = made by its parent for its branches; `platform` = offered to everybody (an older "on for everyone" field reads as one). */
    public static function owner(FieldDefinition $d, ?int $orgId): string
    {
        if ($d->scope === Scope::PLATFORM || $d->legacyCommonToAll) {
            return 'platform';
        }

        return $d->ownerOrgId !== null && $d->ownerOrgId === $orgId ? 'this' : 'group';
    }
}
