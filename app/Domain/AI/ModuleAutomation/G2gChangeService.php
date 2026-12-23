<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Approval-gated changes made by an active automation: set ONE column of this institute's rows to a value.
 *
 * Safety, in the order a change goes through:
 *   propose  - checked against the automation's own blueprint (table, column, tenant column, no id/system/secret columns)
 *   preview  - counts the rows it would touch (never more than MAX_ROWS) and shows ids only; nothing is written
 *   approve  - an administrator says yes, for exactly this preview; a new preview cancels the approval
 *   apply    - one transaction; the rows are re-checked against the preview; the old values are saved BEFORE the update
 *   undo     - puts the old values back, but only on rows still holding the value this change wrote
 * Every query is restricted to the institute's tenant column, so another institute's rows are never read or written.
 */
final class G2gChangeService
{
    public const MAX_ROWS = 200;
    private const PROTECTED = ['id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by'];
    private const SECRET = '/pass|token|secret|otp|api_key|salary|bank/i';

    public function __construct(private readonly G2gAutomationStore $store)
    {
    }

    /**
     * @param  array<int,array{column:string,op:string,value?:mixed}>  $where  op is "empty" or "eq"
     * @return array<string,mixed> the stored change
     */
    public function propose(string $automationId, string $table, string $column, mixed $value, array $where, AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $a = $this->automation($inst, $automationId);
        $def = $this->tableDef($a, $table);
        $tenant = (string) $def['tenant_column'];

        if (in_array($column, self::PROTECTED, true) || $column === $tenant || preg_match(self::SECRET, $column) === 1) {
            throw new InvalidArgumentException("The column '{$column}' cannot be changed by an automation.");
        }
        if (! in_array($column, (array) $def['columns'], true)) {
            throw new InvalidArgumentException("'{$column}' is not a column of {$table} that this automation knows.");
        }
        if (! is_scalar($value) && $value !== null || (is_string($value) && mb_strlen($value) > 255)) {
            throw new InvalidArgumentException('The new value must be a short text or number.');
        }
        if ($where === []) {
            throw new InvalidArgumentException('Say which rows to change (for example: where the field is empty). A change for every row is not allowed.');
        }
        $clean = [];
        foreach ($where as $w) {
            $c = (string) ($w['column'] ?? '');
            $op = (string) ($w['op'] ?? '');
            if (! in_array($c, (array) $def['columns'], true) || ! in_array($op, ['empty', 'eq'], true)) {
                throw new InvalidArgumentException('A condition must use a known column and be "empty" or "eq".');
            }
            if ($op === 'eq' && (! array_key_exists('value', $w) || (! is_scalar($w['value']) && $w['value'] !== null))) {
                throw new InvalidArgumentException('An "eq" condition needs a value.');
            }
            $clean[] = $op === 'eq' ? ['column' => $c, 'op' => 'eq', 'value' => $w['value']] : ['column' => $c, 'op' => 'empty'];
        }

        $change = [
            'id' => 'chg-' . bin2hex(random_bytes(4)),
            'table' => $table, 'column' => $column, 'value' => $value, 'where' => $clean,
            'status' => 'proposed', 'preview' => null, 'backup' => null,
            'created_by' => $scope->userId, 'created_at' => now()->toIso8601String(),
        ];
        $this->store->saveChanges($inst, $automationId, array_merge((array) ($a['changes'] ?? []), [$change]), $scope->userId, "change {$change['id']} proposed");

        return $change;
    }

    /** Counts the rows the change would touch. Writes nothing. @return array<string,mixed> */
    public function preview(string $automationId, string $changeId, AiRequestScope $scope): array
    {
        [$inst, $a, $c, $def] = $this->load($automationId, $changeId, $scope, ['proposed', 'approved']);
        $ids = $this->matching($def, $c, $inst, self::MAX_ROWS + 1);
        $over = count($ids) > self::MAX_ROWS;

        $c['preview'] = [
            'count' => min(count($ids), self::MAX_ROWS), 'too_many' => $over,
            'sample_ids' => array_slice($ids, 0, 10), 'fingerprint' => sha1(json_encode([$c['table'], $c['column'], $c['value'], $c['where'], $ids])),
            'at' => now()->toIso8601String(),
        ];
        $c['status'] = 'proposed';   // a new look at the rows cancels any earlier approval
        $this->put($inst, $a, $c, $scope->userId, "change {$c['id']} previewed");

        return $c['preview'];
    }

    /** @return array<string,mixed> */
    public function approve(string $automationId, string $changeId, AiRequestScope $scope): array
    {
        [$inst, $a, $c] = $this->load($automationId, $changeId, $scope, ['proposed']);
        $p = $c['preview'] ?? null;
        if ($p === null) {
            throw new RuntimeException('Preview the change first: you approve exactly the rows it shows.');
        }
        if (($p['too_many'] ?? false) || (int) $p['count'] < 1) {
            throw new RuntimeException($p['too_many'] ? 'This would touch more than ' . self::MAX_ROWS . ' rows. Narrow the condition.' : 'No rows match, so there is nothing to approve.');
        }
        $c['status'] = 'approved';
        $c['approved_by'] = $scope->userId;
        $this->put($inst, $a, $c, $scope->userId, "change {$c['id']} approved");

        return $c;
    }

    /** @return array<string,mixed> */
    public function apply(string $automationId, string $changeId, AiRequestScope $scope): array
    {
        [$inst, $a, $c, $def] = $this->load($automationId, $changeId, $scope, ['approved']);
        $tenant = (string) $def['tenant_column'];

        $c = DB::transaction(function () use ($c, $def, $inst, $tenant) {
            $ids = $this->matching($def, $c, $inst, self::MAX_ROWS + 1);
            $fp = sha1(json_encode([$c['table'], $c['column'], $c['value'], $c['where'], $ids]));
            if ($fp !== ($c['preview']['fingerprint'] ?? null)) {
                throw new RuntimeException('The rows changed since you previewed. Nothing was written; preview again.');
            }
            $old = DB::table($c['table'])->where($tenant, $inst)->whereIn('id', $ids)->pluck($c['column'], 'id')->all();
            $n = DB::table($c['table'])->where($tenant, $inst)->whereIn('id', $ids)->update([$c['column'] => $c['value']]);

            $c['backup'] = ['rows' => array_map(static fn ($id) => ['id' => $id, 'old' => $old[$id] ?? null], $ids)];
            $c['status'] = 'applied';
            $c['applied'] = ['count' => $n, 'at' => now()->toIso8601String()];

            return $c;
        });
        $this->put($inst, $a, $c, $scope->userId, "change {$c['id']} applied ({$c['applied']['count']} rows)");

        return $c;
    }

    /** @return array<string,mixed> */
    public function undo(string $automationId, string $changeId, AiRequestScope $scope): array
    {
        [$inst, $a, $c, $def] = $this->load($automationId, $changeId, $scope, ['applied']);
        $tenant = (string) $def['tenant_column'];
        $restored = 0;
        $skipped = 0;

        DB::transaction(function () use ($c, $inst, $tenant, &$restored, &$skipped) {
            foreach ((array) $c['backup']['rows'] as $row) {
                $q = DB::table($c['table'])->where($tenant, $inst)->where('id', $row['id']);
                $c['value'] === null ? $q->whereNull($c['column']) : $q->where($c['column'], $c['value']);
                $n = $q->update([$c['column'] => $row['old']]);
                $n > 0 ? $restored++ : $skipped++;
            }
        });
        $c['status'] = 'undone';
        $c['undone'] = ['restored' => $restored, 'skipped_because_edited_since' => $skipped, 'at' => now()->toIso8601String()];
        $this->put($inst, $a, $c, $scope->userId, "change {$c['id']} undone ({$restored} restored)");

        return $c;
    }

    // -- helpers -------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function automation(int $inst, string $id): array
    {
        $a = $this->store->find($inst, $id);
        if ($a === null) {
            throw new InvalidArgumentException('No such automation in this institute.');
        }
        if ($a['status'] !== 'active') {
            throw new RuntimeException('Switch the automation on before it can propose changes.');
        }

        return $a;
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function tableDef(array $a, string $table): array
    {
        foreach ((array) $a['blueprint']['tables'] as $t) {
            if ($t['name'] === $table) {
                if (($t['tenant_column'] ?? null) === null) {
                    throw new InvalidArgumentException("{$table} has no organisation column, so it cannot be changed safely.");
                }
                if (($t['access'] ?? 'read') !== 'read_write') {
                    throw new InvalidArgumentException("{$table} is not a table this module writes to.");
                }
                if (! Schema::hasTable($table)) {
                    throw new InvalidArgumentException("{$table} does not exist.");
                }

                return $t;
            }
        }
        throw new InvalidArgumentException("{$table} is not part of this automation.");
    }

    /** @param  array<int,string>  $statuses @return array{0:int,1:array<string,mixed>,2:array<string,mixed>,3:array<string,mixed>} */
    private function load(string $automationId, string $changeId, AiRequestScope $scope, array $statuses): array
    {
        $inst = $scope->selectedInstituteId;
        $a = $this->automation($inst, $automationId);
        foreach ((array) ($a['changes'] ?? []) as $c) {
            if ($c['id'] === $changeId) {
                if (! in_array($c['status'], $statuses, true)) {
                    throw new RuntimeException("This change is {$c['status']}; that step needs it to be " . implode(' or ', $statuses) . '.');
                }

                return [$inst, $a, $c, $this->tableDef($a, $c['table'])];
            }
        }
        throw new InvalidArgumentException('No such change in this automation.');
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $c */
    private function put(int $inst, array $a, array $c, int $userId, string $event): void
    {
        $all = array_map(static fn ($x) => $x['id'] === $c['id'] ? $c : $x, (array) $a['changes']);
        $this->store->saveChanges($inst, $a['id'], $all, $userId, $event);
    }

    /** @param array<string,mixed> $def @param array<string,mixed> $c @return array<int,int> */
    private function matching(array $def, array $c, int $inst, int $limit): array
    {
        $tenant = (string) $def['tenant_column'];
        $live = array_flip(Schema::getColumnListing($c['table']));
        if (! isset($live[$c['column']])) {
            throw new RuntimeException("{$c['column']} no longer exists in {$c['table']}.");
        }
        $q = DB::table($c['table'])->where($tenant, $inst);
        if (isset($live['deleted_at'])) {
            $q->whereNull('deleted_at');
        }
        foreach ($c['where'] as $w) {
            if (! isset($live[$w['column']])) {
                throw new RuntimeException("{$w['column']} no longer exists in {$c['table']}.");
            }
            if ($w['op'] === 'eq') {
                $w['value'] === null ? $q->whereNull($w['column']) : $q->where($w['column'], $w['value']);
            } else {
                $q->where(fn ($x) => $x->whereNull($w['column'])->orWhere($w['column'], ''));
            }
        }

        return $q->orderBy('id')->limit($limit)->pluck('id')->map(fn ($v) => (int) $v)->all();
    }
}
