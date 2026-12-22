<?php

namespace App\Domain\MasterSetup;

/** One stored version of a policy, as read back. Immutable: a change is a new version. */
final class Version
{
    public const SET = 'set';

    /** "No policy of my own at this level": the scope falls back to the next wider one. */
    public const INHERIT = 'inherit';

    /**
     * @param  array<string, mixed>|null  $payload  null for an `inherit` version
     */
    public function __construct(
        public readonly int $id,
        public readonly int $tenant,
        public readonly string $area,
        public readonly string $scopeType,
        public readonly string $scopeId,
        public readonly int $versionNo,
        public readonly string $effectiveFrom,
        public readonly string $state,
        public readonly ?array $payload,
        public readonly int $schemaVersion,
        public readonly ?string $note,
        public readonly ?int $createdBy,
        public readonly ?string $createdAt,
    ) {
    }

    public function isSet(): bool
    {
        return $this->state === self::SET && $this->payload !== null;
    }

    public static function fromRow(object $row): self
    {
        $payload = null;
        if ($row->payload !== null && $row->payload !== '') {
            $decoded = json_decode((string) $row->payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }

        return new self(
            (int) $row->id,
            (int) $row->sub_institute_id,
            (string) $row->area_key,
            (string) $row->scope_type,
            (string) $row->scope_id,
            (int) $row->version_no,
            substr((string) $row->effective_from, 0, 10),
            (string) $row->state,
            $payload,
            (int) $row->schema_version,
            $row->change_note !== null ? (string) $row->change_note : null,
            $row->created_by !== null ? (int) $row->created_by : null,
            $row->created_at !== null ? (string) $row->created_at : null,
        );
    }

    /** @return array<string, mixed> the shape the API returns */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->versionNo,
            'scope_type' => $this->scopeType,
            'scope_id' => $this->scopeId,
            'effective_from' => $this->effectiveFrom,
            'state' => $this->state,
            'payload' => $this->payload,
            'note' => $this->note,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
        ];
    }
}
