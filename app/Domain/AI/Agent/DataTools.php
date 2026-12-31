<?php

namespace App\Domain\AI\Agent;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The organisation's own records as agent tools, the same for every product and every module: find, describe, read, and,
 * after a yes, change. A change is a direct update of a few rows: it does not run a screen's follow-up steps, so money,
 * marks, accounts and permissions are never changed this way. The old values are returned with the result (there is no undo button).
 */
final class DataTools
{
    public const MAX_ROWS = 50;
    private const NEVER_CHANGE = '/fee|pay|salar|invoice|receipt|account|ledger|wallet|bank|mark|result|grade|score|tbluser|tblstudent$|right|permission|role|profile|menu|institute|client|academic_year|audit|log|token|setting|^ai_|^dev_|^workflow|^platform/i';
    private const FIXED = '/^(id|sub_institute_id|syear|term_id|created_at|updated_at|deleted_at|created_by|updated_by)$|_id$/i';

    /** @return list<Tool> */
    public static function tools(OrgDataReader $data, object $scope, bool $changes): array
    {
        $inst = (int) $scope->selectedInstituteId;
        $where = [['column' => '', 'op' => '=|!=|>|>=|<|<=|like|empty|not_empty', 'value' => '']];
        $tools = [
            new Tool('data.find_tables', 'Find which tables of this organisation hold something (any module).', ['words' => 'string, in English'], false,
                static fn (array $a): array => ['tables' => $data->find((string) ($a['words'] ?? ''))]),
            new Tool('data.describe', 'The columns of a table and how many records this organisation has.', ['table' => 'string'], false,
                static fn (array $a): array => $data->describe((string) ($a['table'] ?? ''), $inst)),
            new Tool('data.read', 'Read, filter, count or group this organisation\'s records.', ['table' => 'string', 'columns' => ['string'], 'where' => $where, 'group_by' => 'string', 'order_by' => 'string', 'desc' => true], false,
                static fn (array $a): array => $data->read($a, $inst)),
        ];
        if (! $changes) {
            return $tools;
        }
        $tools[] = new Tool(
            'data.change',
            'Change values of a few existing records (at most ' . self::MAX_ROWS . '). "where" says exactly which; "set" is column => new value. Never for money, marks, accounts or permissions.',
            ['table' => 'string', 'where' => [['column' => '', 'value' => '']], 'set' => ['column' => 'value']],
            true,
            static fn (array $a, array $prepared): array => self::apply($data, $inst, $a, $prepared),
            static fn (array $a): array => self::preview($data, $inst, $a),
        );

        return $tools;
    }

    private static function idColumn(array $columns): ?string
    {
        return array_values(preg_grep('/^id$/i', $columns))[0] ?? null;
    }

    /** @return array{preview:array<string,mixed>, ids:list<int|string>} */
    private static function preview(OrgDataReader $data, int $inst, array $a): array
    {
        $table = (string) ($a['table'] ?? '');
        if (! $data->readable($table) || preg_match(self::NEVER_CHANGE, $table) === 1) {
            throw new InvalidArgumentException("\"{$table}\" cannot be changed this way. Use the screen that manages it.");
        }
        $columns = $data->columns($table);
        $set = (array) ($a['set'] ?? []);
        $id = self::idColumn($columns);
        if ($id === null || $set === []) {
            throw new InvalidArgumentException('Say which values to set; the table must have an id.');
        }
        foreach ($set as $c => $v) {
            if (! in_array($c, $columns, true) || preg_match(self::FIXED, (string) $c) === 1 || (! is_scalar($v) && $v !== null) || mb_strlen((string) $v) > 500) {
                throw new InvalidArgumentException("The column \"{$c}\" cannot be set.");
            }
        }
        $query = $data->scoped($table, $inst);
        $filters = 0;
        foreach ((array) ($a['where'] ?? []) as $w) {
            $c = (string) ($w['column'] ?? '');
            if (! in_array($c, $columns, true) || ! is_scalar($w['value'] ?? null)) {
                throw new InvalidArgumentException('Each condition needs a column of this table and one value.');
            }
            $query->where($c, $w['value']);
            $filters++;
        }
        if ($filters === 0) {
            throw new InvalidArgumentException('Say exactly which records; a change to every record is not allowed.');
        }
        $rows = $query->limit(self::MAX_ROWS + 1)->get(array_values(array_unique([$id, ...array_keys($set)])))->map(static fn ($r) => (array) $r)->all();
        if ($rows === [] || count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException($rows === [] ? 'No record matches.' : 'More than ' . self::MAX_ROWS . ' records match. Narrow it down.');
        }

        return [
            'preview' => ['table' => $table, 'records' => count($rows), 'now' => array_slice($rows, 0, 10), 'will_become' => $set,
                'note' => 'This updates the records directly; automatic follow-ups of the screen do not run.'],
            'ids' => array_column($rows, $id),
        ];
    }

    private static function apply(OrgDataReader $data, int $inst, array $a, array $prepared): array
    {
        $table = (string) $a['table'];
        $set = (array) $a['set'];

        return DB::transaction(static function () use ($data, $inst, $table, $set, $prepared) {
            // Exactly the records the person was shown, still in this organisation.
            $id = (string) self::idColumn($data->columns($table));
            $before = $data->scoped($table, $inst)->whereIn($id, $prepared['ids'])->lockForUpdate()->get(array_values(array_unique([$id, ...array_keys($set)])))->map(static fn ($r) => (array) $r)->all();
            $changed = $data->scoped($table, $inst)->whereIn($id, $prepared['ids'])->update($set);

            return ['changed' => $changed, 'table' => $table, 'previous_values' => $before];
        });
    }
}
