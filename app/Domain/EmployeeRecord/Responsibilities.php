<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\ChangeSet;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE LEVEL OF RESPONSIBILITY AND THE RESPONSIBILITIES OF AN EMPLOYEE (CONTRACT 2.2 and 4.3).
 *
 *   level         worked out from `tbluser.subject_ids` (see Levels); written as the LOWEST row id of the chosen level, or cleared with null
 *   responsibilities   up to twenty items, each a title with an optional text and one of the levels 1 to 7 (table `employee_responsibilities`)
 *
 * Every method takes the organisation and the person from a Grant and refuses with a Refusal. A host that has not run the migration yet answers a read with an empty list and an item write with
 * one plain refusal (409); the level needs no new table and works there. Writes run in one transaction that first locks the person's row, and leave ONE audit entry each, in the same transaction:
 * `employee.level_changed` carries the NAMES of the level before and after, never the row id; the responsibility entries carry the level and the title (work facts, not personal data).
 */
final class Responsibilities
{
    public const MISSING = 'The responsibility was not found.';

    /** The `data` of GET api/employee-record/{id}/responsibility. @return array<string, mixed> */
    public function read(Grant $grant): array
    {
        $levels = Levels::all();
        $names = array_column($levels, 'name', 'number');
        $stored = DB::table('tbluser')->where('id', $grant->personId)->where('sub_institute_id', $grant->tenantId)->value('subject_ids');

        return [
            'level' => Levels::fromStored($stored),
            'levels' => $levels,
            'items' => $this->items($grant->tenantId, $grant->personId, $names),
            // The level needs no new table, so an administrator or HR may always change it; an item write on a host without the table says so in one sentence (409).
            'can_edit' => $grant->canWrite(),
            'max' => Options::MAX_RESPONSIBILITIES,
        ];
    }

    /**
     * Set the level (1 to 7) or clear it (null). Returns the level as it is now.
     *
     * @return array{number: int, name: string, essence: ?string}|null
     */
    public function setLevel(Grant $grant, mixed $level): ?array
    {
        $number = null;

        if ($level !== null) {
            $number = ResponsibilityRules::level($level);

            if ($number === null) {
                throw new Refusal('Choose a level from 1 to 7, or clear it.', 422, ['level' => ['Choose a level from 1 to 7, or clear it.']]);
            }

            if (Levels::lowestRowId($number) === null) {
                throw new Refusal('That level of responsibility is not available on this server.', 422, ['level' => ['That level of responsibility is not available on this server.']]);
            }
        }

        return DB::transaction(function () use ($grant, $number): ?array {
            $stored = DB::table('tbluser')->where('id', $grant->personId)->where('sub_institute_id', $grant->tenantId)->lockForUpdate()->value('subject_ids');
            $before = Levels::fromStored($stored);
            $row = $number !== null ? Levels::lowestRowId($number) : null;
            $value = $row !== null ? (string) $row : null;

            if (trim((string) $stored) !== (string) $value) {
                DB::table('tbluser')->where('id', $grant->personId)->where('sub_institute_id', $grant->tenantId)->update([
                    'subject_ids' => $value, 'updated_by' => $grant->callerId, 'updated_at' => now(),
                ]);
            }

            // One entry when the LEVEL changed: storing the lowest row id over another row id of the same level is the same level.
            if (($before['number'] ?? null) !== $number) {
                Audit::event('employee.level_changed')
                    ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                    ->change(['level' => $before['name'] ?? null], ['level' => $number !== null ? Levels::name($number) : null])
                    ->write();
            }

            return Levels::fromStored($value);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> the new responsibility
     */
    public function add(Grant $grant, array $input): array
    {
        $this->mustBeReady();
        $data = ResponsibilityRules::check($input);

        return DB::transaction(function () use ($grant, $data): array {
            $this->lockPerson($grant);

            $live = $this->live($grant->tenantId, $grant->personId)->get();

            if ($live->count() >= Options::MAX_RESPONSIBILITIES) {
                throw Refusal::limit(Options::MAX_RESPONSIBILITIES, 'responsibilities');
            }

            $now = now();
            $id = (int) DB::table(RecordSchema::RESPONSIBILITIES)->insertGetId([
                'sub_institute_id' => $grant->tenantId,
                'user_id' => $grant->personId,
                'level' => $data['level'],
                'title' => $data['title'],
                'details' => $data['details'],
                'sort_order' => min(65535, (int) $live->max('sort_order') + 1),
                'created_by' => $grant->callerId,
                'updated_by' => $grant->callerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Audit::event('employee.responsibility_added')
                ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                ->with(['level' => $data['level'], 'title' => $data['title']])
                ->idempotency('employee.responsibility_added:' . $id)
                ->write();

            return $this->item($this->find($grant, $id), $this->names());
        });
    }

    /**
     * @param array<string, mixed> $input every key optional: a key that is left out keeps its stored value
     * @return array<string, mixed> the responsibility as it is now
     */
    public function update(Grant $grant, int $id, array $input): array
    {
        $this->mustBeReady();

        return DB::transaction(function () use ($grant, $id, $input): array {
            $this->lockPerson($grant);

            $stored = $this->find($grant, $id);

            if ($stored === null) {
                throw Refusal::notFound(self::MISSING);
            }

            $data = ResponsibilityRules::check($input, (array) $stored);

            DB::table(RecordSchema::RESPONSIBILITIES)->where('id', $id)->where('sub_institute_id', $grant->tenantId)->update([
                'level' => $data['level'], 'title' => $data['title'], 'details' => $data['details'], 'updated_by' => $grant->callerId, 'updated_at' => now(),
            ]);

            $fresh = $this->find($grant, $id);
            $before = ['title' => $stored->title, 'level' => (int) $stored->level, 'details' => $stored->details];
            $after = ['title' => $fresh->title, 'level' => (int) $fresh->level, 'details' => $fresh->details];

            if (ChangeSet::build($before, $after, (array) AuditCatalogue::definition('employee.responsibility_changed')['fields']) !== []) {
                Audit::event('employee.responsibility_changed')
                    ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                    ->change($before, $after)
                    ->with(['level' => (int) $fresh->level, 'title' => (string) $fresh->title])
                    ->write();
            }

            return $this->item($fresh, $this->names());
        });
    }

    public function remove(Grant $grant, int $id): void
    {
        $this->mustBeReady();

        DB::transaction(function () use ($grant, $id): void {
            $this->lockPerson($grant);

            $stored = $this->find($grant, $id);

            if ($stored === null) {
                throw Refusal::notFound(self::MISSING);
            }

            $now = now();
            DB::table(RecordSchema::RESPONSIBILITIES)->where('id', $id)->where('sub_institute_id', $grant->tenantId)->update([
                'deleted_by' => $grant->callerId, 'deleted_at' => $now, 'updated_by' => $grant->callerId, 'updated_at' => $now,
            ]);

            Audit::event('employee.responsibility_removed')
                ->tenant($grant->tenantId)->actor($grant->callerId)->subject('employee', $grant->personId)->subjectUser($grant->personId)
                ->with(['level' => (int) $stored->level, 'title' => (string) $stored->title])
                ->idempotency('employee.responsibility_removed:' . $id)
                ->write();
        });
    }

    /**
     * @param array<int, string> $names level number => level name
     * @return list<array<string, mixed>>
     */
    private function items(int $tenantId, int $personId, array $names): array
    {
        if (! RecordSchema::hasResponsibilities()) {
            return [];
        }

        return array_map(fn (object $row): array => $this->item($row, $names), $this->live($tenantId, $personId)->get()->all());
    }

    private function live(int $tenantId, int $personId)
    {
        return DB::table(RecordSchema::RESPONSIBILITIES)
            ->where('sub_institute_id', $tenantId)
            ->where('user_id', $personId)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    private function find(Grant $grant, int $id): ?object
    {
        if ($id <= 0) {
            return null;
        }

        return DB::table(RecordSchema::RESPONSIBILITIES)
            ->where('id', $id)
            ->where('sub_institute_id', $grant->tenantId)
            ->where('user_id', $grant->personId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function lockPerson(Grant $grant): void
    {
        DB::table('tbluser')->where('id', $grant->personId)->where('sub_institute_id', $grant->tenantId)->lockForUpdate()->value('id');
    }

    private function mustBeReady(): void
    {
        if (! RecordSchema::hasResponsibilities()) {
            throw Refusal::notReady();
        }
    }

    /** @return array<int, string> */
    private function names(): array
    {
        return array_column(Levels::all(), 'name', 'number');
    }

    /**
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function item(object $row, array $names): array
    {
        return [
            'id' => (int) $row->id,
            'level' => (int) $row->level,
            'level_name' => $names[(int) $row->level] ?? null,
            'title' => (string) $row->title,
            'details' => $row->details !== null ? (string) $row->details : null,
            'created_at' => $row->created_at !== null ? Carbon::parse($row->created_at)->toIso8601String() : null,
        ];
    }
}
