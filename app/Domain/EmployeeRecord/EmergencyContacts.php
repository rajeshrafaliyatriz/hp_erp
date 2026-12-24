<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\ChangeSet;
use Illuminate\Support\Facades\DB;

/**
 * THE EMERGENCY CONTACTS OF AN EMPLOYEE (CONTRACT 2.1 and 4.2): who to call, up to five, one of them the main contact.
 *
 * One service reads and writes the table `employee_emergency_contacts`; every method takes the organisation and the person from a Grant (so it is the caller's own organisation, never one
 * named in a request) and refuses with a Refusal. A host that has not run the migration yet answers a read with an empty list and a write with one plain refusal (409), never a database error.
 *
 * The rules kept here, inside ONE transaction that first locks the person's row (so two saves at once cannot both pass the limit or both become the main contact):
 *   - at most five live contacts: the sixth is refused (409);
 *   - at most one main contact among the live ones, and exactly one when there is any: the first contact is the main contact; setting `is_primary` on one clears it on the others;
 *     taking `is_primary` away from the main contact hands it to the oldest other one (when there is none, the contact stays the main one); removing the main contact does the same;
 *   - the list is the main contact first, then oldest first;
 *   - a contact id that is not this person's, or is removed, is not found (404). A removal is a soft delete.
 *
 * Every write leaves ONE audit entry, in the same transaction, and the entry never holds the contact's name, number or address: the relationship and whether it is the main contact are the
 * details; a change says which kind of thing changed ("Name", "Phone number") with the value hidden (Catalogue/EmployeeRecord.php).
 */
final class EmergencyContacts
{
    public const MISSING = 'The emergency contact was not found.';

    /** @return list<array<string, mixed>> the person's live contacts, as the screen reads them (empty when this host has no table yet) */
    public function list(int $tenantId, int $personId): array
    {
        if (! RecordSchema::hasEmergencyContacts()) {
            return [];
        }

        return array_map(fn (object $row): array => $this->item($row), $this->live($tenantId, $personId)->get()->all());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> the new contact
     */
    public function add(Grant $grant, array $input): array
    {
        $this->mustBeReady();
        $data = EmergencyContactRules::check($input);

        return DB::transaction(function () use ($grant, $data): array {
            $this->lockPerson($grant);

            $live = $this->live($grant->tenantId, $grant->personId)->get();

            if ($live->count() >= Options::MAX_EMERGENCY_CONTACTS) {
                throw Refusal::limit(Options::MAX_EMERGENCY_CONTACTS, 'emergency contacts');
            }

            $primary = $live->isEmpty() || $data['is_primary'] === true;

            if ($primary) {
                $this->clearPrimary($grant);
            }

            $now = now();
            $id = (int) DB::table(RecordSchema::EMERGENCY_CONTACTS)->insertGetId([
                'sub_institute_id' => $grant->tenantId,
                'user_id' => $grant->personId,
                'full_name' => $data['full_name'],
                'relationship' => $data['relationship'],
                'relationship_other' => $data['relationship_other'],
                'phone_country_code' => $data['phone_country_code'],
                'phone_number' => $data['phone_number'],
                'alt_phone_country_code' => $data['alt_phone_country_code'],
                'alt_phone_number' => $data['alt_phone_number'],
                'email' => $data['email'],
                'is_primary' => $primary ? 1 : 0,
                'sort_order' => min(65535, (int) $live->max('sort_order') + 1),
                'created_by' => $grant->callerId,
                'updated_by' => $grant->callerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Audit::event('employee.emergency_contact_added')
                ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                ->with(['relationship' => Options::relationshipLabel($data['relationship']), 'is_primary' => $primary])
                ->idempotency('employee.emergency_contact_added:' . $id)
                ->write();

            return $this->item($this->find($grant, $id));
        });
    }

    /**
     * @param array<string, mixed> $input every key optional: a key that is left out keeps its stored value
     * @return array<string, mixed> the contact as it is now
     */
    public function update(Grant $grant, int $contactId, array $input): array
    {
        $this->mustBeReady();

        return DB::transaction(function () use ($grant, $contactId, $input): array {
            $this->lockPerson($grant);

            $stored = $this->find($grant, $contactId);

            if ($stored === null) {
                throw Refusal::notFound(self::MISSING);
            }

            $data = EmergencyContactRules::check($input, (array) $stored);
            $others = $this->live($grant->tenantId, $grant->personId)->where('id', '!=', $contactId)->get();
            $wasPrimary = (int) $stored->is_primary === 1;

            // The main contact: asked for -> it is this one and nobody else; taken away from the main contact -> the oldest other one, if there is one.
            $primary = array_key_exists('is_primary', $input) && $data['is_primary'] !== null ? $data['is_primary'] : $wasPrimary;
            $promote = null;

            if ($primary && ! $wasPrimary) {
                $this->clearPrimary($grant);
            } elseif (! $primary && $wasPrimary) {
                if ($others->isEmpty()) {
                    $primary = true;
                } else {
                    $promote = (int) $others->first()->id;
                }
            }

            $now = now();
            DB::table(RecordSchema::EMERGENCY_CONTACTS)->where('id', $contactId)->where('sub_institute_id', $grant->tenantId)->update([
                'full_name' => $data['full_name'],
                'relationship' => $data['relationship'],
                'relationship_other' => $data['relationship_other'],
                'phone_country_code' => $data['phone_country_code'],
                'phone_number' => $data['phone_number'],
                'alt_phone_country_code' => $data['alt_phone_country_code'],
                'alt_phone_number' => $data['alt_phone_number'],
                'email' => $data['email'],
                'is_primary' => $primary ? 1 : 0,
                'updated_by' => $grant->callerId,
                'updated_at' => $now,
            ]);

            if ($promote !== null) {
                DB::table(RecordSchema::EMERGENCY_CONTACTS)->where('id', $promote)->where('sub_institute_id', $grant->tenantId)->update(['is_primary' => 1, 'updated_by' => $grant->callerId, 'updated_at' => $now]);
            }

            $fresh = $this->find($grant, $contactId);
            $before = $this->shapeForAudit((array) $stored);
            $after = $this->shapeForAudit((array) $fresh);

            if (ChangeSet::build($before, $after, (array) AuditCatalogue::definition('employee.emergency_contact_changed')['fields']) !== []) {
                Audit::event('employee.emergency_contact_changed')
                    ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                    ->change($before, $after)
                    ->with(['relationship' => Options::relationshipLabel((string) $fresh->relationship), 'is_primary' => (int) $fresh->is_primary === 1])
                    ->write();
            }

            return $this->item($fresh);
        });
    }

    public function remove(Grant $grant, int $contactId): void
    {
        $this->mustBeReady();

        DB::transaction(function () use ($grant, $contactId): void {
            $this->lockPerson($grant);

            $stored = $this->find($grant, $contactId);

            if ($stored === null) {
                throw Refusal::notFound(self::MISSING);
            }

            $now = now();
            DB::table(RecordSchema::EMERGENCY_CONTACTS)->where('id', $contactId)->where('sub_institute_id', $grant->tenantId)->update([
                'is_primary' => 0, 'deleted_by' => $grant->callerId, 'deleted_at' => $now, 'updated_by' => $grant->callerId, 'updated_at' => $now,
            ]);

            if ((int) $stored->is_primary === 1) {
                $oldest = $this->live($grant->tenantId, $grant->personId)->first();

                if ($oldest !== null) {
                    DB::table(RecordSchema::EMERGENCY_CONTACTS)->where('id', $oldest->id)->where('sub_institute_id', $grant->tenantId)->update(['is_primary' => 1, 'updated_by' => $grant->callerId, 'updated_at' => $now]);
                }
            }

            Audit::event('employee.emergency_contact_removed')
                ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                ->with(['relationship' => Options::relationshipLabel((string) $stored->relationship), 'is_primary' => (int) $stored->is_primary === 1])
                ->idempotency('employee.emergency_contact_removed:' . $contactId)
                ->write();
        });
    }

    /** The query of a person's live contacts, in the order of the screen: the main contact first, then the oldest. */
    private function live(int $tenantId, int $personId)
    {
        return DB::table(RecordSchema::EMERGENCY_CONTACTS)
            ->where('sub_institute_id', $tenantId)
            ->where('user_id', $personId)
            ->whereNull('deleted_at')
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** One live contact of THIS person in THIS organisation, or null (another person's contact and a removed one are both null). */
    private function find(Grant $grant, int $contactId): ?object
    {
        if ($contactId <= 0) {
            return null;
        }

        return DB::table(RecordSchema::EMERGENCY_CONTACTS)
            ->where('id', $contactId)
            ->where('sub_institute_id', $grant->tenantId)
            ->where('user_id', $grant->personId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function clearPrimary(Grant $grant): void
    {
        DB::table(RecordSchema::EMERGENCY_CONTACTS)
            ->where('sub_institute_id', $grant->tenantId)
            ->where('user_id', $grant->personId)
            ->whereNull('deleted_at')
            ->where('is_primary', 1)
            ->update(['is_primary' => 0]);
    }

    /** Serialise the writes of one person: a second save waits for the first (MariaDB row lock; sqlite, which the tests use, runs one statement at a time anyway). */
    private function lockPerson(Grant $grant): void
    {
        DB::table('tbluser')->where('id', $grant->personId)->where('sub_institute_id', $grant->tenantId)->lockForUpdate()->value('id');
    }

    private function mustBeReady(): void
    {
        if (! RecordSchema::hasEmergencyContacts()) {
            throw Refusal::notReady();
        }
    }

    /** @return array<string, mixed> */
    private function item(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'full_name' => (string) $row->full_name,
            'relationship' => (string) $row->relationship,
            'relationship_label' => Options::relationshipLabel((string) $row->relationship) ?? ucfirst(str_replace('_', ' ', (string) $row->relationship)),
            'relationship_other' => $row->relationship_other !== null ? (string) $row->relationship_other : null,
            'phone_country_code' => (string) $row->phone_country_code,
            'phone_number' => (string) $row->phone_number,
            'alt_phone_country_code' => $row->alt_phone_country_code !== null ? (string) $row->alt_phone_country_code : null,
            'alt_phone_number' => $row->alt_phone_number !== null ? (string) $row->alt_phone_number : null,
            'email' => $row->email !== null ? (string) $row->email : null,
            'is_primary' => (int) $row->is_primary === 1,
        ];
    }

    /**
     * The contact as the audit entry compares it. The values of the personal fields are compared in memory only: the catalogue classes them `changed_only`, so what is stored is that they
     * changed, never what they were.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shapeForAudit(array $row): array
    {
        $alt = ($row['alt_phone_number'] ?? null) !== null ? trim(($row['alt_phone_country_code'] ?? '') . ' ' . $row['alt_phone_number']) : null;

        return [
            'full_name' => $row['full_name'] ?? null,
            'relationship' => $row['relationship'] ?? null,
            'relationship_other' => $row['relationship_other'] ?? null,
            'phone' => trim(($row['phone_country_code'] ?? '') . ' ' . ($row['phone_number'] ?? '')),
            'alt_phone' => $alt,
            'email' => $row['email'] ?? null,
            'is_primary' => (int) ($row['is_primary'] ?? 0) === 1,
        ];
    }
}
