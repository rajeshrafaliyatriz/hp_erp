<?php

namespace App\Domain\Onboarding\Proof;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * N or more rows of the organisation in one table. With a user column it counts only the asking person's rows; `evaluateMany()` then answers for many people with ONE
 * GROUP BY query (the People view), instead of one query per person.
 */
final class RowsProof extends Proof implements BatchProof
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like', 'in', 'not in'];

    /**
     * @param  list<array{0: string, 1: string, 2: mixed}>  $where
     */
    public function __construct(
        private readonly string $table,
        private readonly int $min,
        private readonly string $tenantColumn,
        private readonly ?string $softDelete,
        private readonly array $where,
        private readonly ?string $userColumn,
        private readonly ?string $noun = null,
    ) {
        self::identifier($table, 'table');
        self::identifier($tenantColumn, 'tenant column');

        if ($softDelete !== null) {
            self::identifier($softDelete, 'soft-delete column');
        }
        if ($userColumn !== null) {
            self::identifier($userColumn, 'user column');
        }
        if ($min < 1) {
            throw new InvalidArgumentException('A rows proof needs a minimum of at least 1.');
        }

        foreach ($where as $triple) {
            if (! is_array($triple) || count($triple) !== 3) {
                throw new InvalidArgumentException("A rows proof's where clause is a list of [column, operator, value] triples.");
            }

            [$column, $operator] = array_values($triple);
            self::identifier((string) $column, 'where column');

            if (! in_array(strtolower((string) $operator), self::OPERATORS, true)) {
                throw new InvalidArgumentException("A rows proof cannot use the operator '{$operator}'.");
            }
        }
    }

    public function type(): string
    {
        return 'rows';
    }

    public function perUser(): bool
    {
        return $this->userColumn !== null;
    }

    public function describe(): array
    {
        $columns = array_filter([$this->tenantColumn, $this->softDelete, $this->userColumn]);

        foreach ($this->where as $triple) {
            $columns[] = (string) array_values($triple)[0];
        }

        return [$this->table => array_values(array_unique($columns))];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        if ($context->tenant <= 0 || ($this->userColumn !== null && $context->userId <= 0)) {
            return $this->result(0);
        }

        $query = $this->base($context->tenant);

        if ($this->userColumn !== null) {
            $query->where($this->userColumn, $context->userId);
        }

        return $this->result((int) $query->count());
    }

    /** @return array<int, ProofResult> user id => result, one query for all of them */
    public function evaluateMany(int $tenant, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($userIds === []) {
            return [];
        }
        if ($this->userColumn === null) {
            return array_fill_keys($userIds, $this->evaluate(new ProofContext($tenant)));
        }

        $counts = $tenant <= 0 ? [] : $this->base($tenant)
            ->whereIn($this->userColumn, $userIds)
            ->groupBy($this->userColumn)
            ->selectRaw($this->wrap($this->userColumn) . ' as person, COUNT(*) as n')
            ->pluck('n', 'person')
            ->all();

        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = $this->result((int) ($counts[$id] ?? 0));
        }

        return $out;
    }

    private function base(int $tenant): Builder
    {
        $query = DB::table($this->table)->where($this->tenantColumn, $tenant);

        if ($this->softDelete !== null) {
            $query->whereNull($this->softDelete);
        }

        foreach ($this->where as $triple) {
            [$column, $operator, $value] = array_values($triple);
            $operator = strtolower((string) $operator);

            if ($value === null) {
                in_array($operator, ['!=', '<>', 'not like', 'not in'], true) ? $query->whereNotNull($column) : $query->whereNull($column);
            } elseif ($operator === 'in') {
                $query->whereIn($column, (array) $value);
            } elseif ($operator === 'not in') {
                $query->whereNotIn($column, (array) $value);
            } else {
                $query->where($column, $operator, $value);
            }
        }

        return $query;
    }

    private function wrap(string $column): string
    {
        return DB::table($this->table)->getGrammar()->wrap($column);
    }

    private function result(int $have): ProofResult
    {
        if ($this->noun === null) {
            return ProofResult::numbers($have, $this->min);
        }

        return ProofResult::counted($have, $this->min, ...Nouns::forms($this->noun));
    }
}
