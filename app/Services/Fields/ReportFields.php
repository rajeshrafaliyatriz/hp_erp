<?php

namespace App\Services\Fields;

use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\FieldResolver;

/**
 * The custom fields an organisation may put in a REPORT, by the same rules as its screens (the report builder used to ask the table itself, and so knew only the organisation's own
 * fields and the old "on for everyone" flag: a field the organisation had switched on from the platform's offer, or inherited from its group, was on every form and in no report).
 *
 * A report cannot ask who is reading it, so a field limited to some roles and a field marked sensitive are left out (`FieldResolver::forReport`). Hidden and removed fields are left out
 * as they are everywhere. This only decides WHICH fields exist for the organisation; the report engine still reads the answers with the organisation's own id on every row.
 */
final class ReportFields
{
    public function __construct(
        private readonly EntityRegistry $registry,
        private readonly FieldRepository $fields,
        private readonly ActorFactory $actors,
    ) {
    }

    /**
     * The fields of a record table for this organisation, in order; or null when the report should go on asking the table itself (the table is not a kind of record that carries custom
     * fields, or the new field tables are not on this host yet: code can reach a host before its migration).
     *
     * @return list<FieldDefinition>|null
     */
    public function for(string $table, int $orgId): ?array
    {
        $entity = $this->registry->findByTable($table);

        if ($entity === null || ! FieldSchema::editorReady()) {
            return null;
        }

        $parent = $this->actors->parentOf($orgId);

        return FieldResolver::forReport($this->fields->candidates($entity, $orgId, $parent), $orgId, $parent, $this->fields->orgStates($orgId));
    }
}
