<?php

namespace App\Domain\Onboarding\Proof;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A row of the organisation exists AND every listed column holds something. A row that exists only because provisioning seeded it (`org_details` with its columns
 * still empty) does not count, which is the whole point of this proof over a plain row count.
 *
 * "Holds something" is `TRIM(CAST(column AS CHAR)) <> ''`, which reads the same on MariaDB and on sqlite and is false for NULL, '' and blank-only text.
 *
 * WHAT IT SAYS ABOUT ITSELF. A person reading "Found 0 of 1" learns nothing (the 1 is a table row), so this proof never reports `have` / `need`; it reports a sentence:
 *   done                      "Filled in"
 *   a row exists, not done    "Still blank: address, industry"   (the blank columns of the row that is closest to complete, in the order the step lists them)
 *   no row at all             "Not started yet"
 * A column is named by its own name with underscores turned into spaces and a trailing " id" dropped (`registered_address` -> "registered address"), unless the journey gives
 * it a word of its own (`$labels`, column => label).
 */
final class FieldsProof extends Proof
{
    /** How many rows are looked at to say what is still blank (a table that holds many rows per organisation is not a profile). */
    private const LOOK_AT = 25;

    /** @var array<string, string> */
    private readonly array $labels;

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>|null  $labels  column => the words a person reads for it
     */
    public function __construct(
        private readonly string $table,
        private readonly array $columns,
        private readonly string $tenantColumn,
        private readonly ?string $softDelete,
        ?array $labels = null,
    ) {
        self::identifier($table, 'table');
        self::identifier($tenantColumn, 'tenant column');

        if ($columns === []) {
            throw new InvalidArgumentException('A fields proof needs at least one column.');
        }
        foreach ($columns as $column) {
            self::identifier((string) $column, 'column');
        }
        if ($softDelete !== null) {
            self::identifier($softDelete, 'soft-delete column');
        }
        foreach ($labels ?? [] as $column => $label) {
            if (! in_array($column, $columns, true) || ! is_string($label) || trim($label) === '') {
                throw new InvalidArgumentException("A fields proof's labels name a listed column and give it words, got '{$column}'.");
            }
        }

        $this->labels = array_map('trim', $labels ?? []);
    }

    public function type(): string
    {
        return 'fields';
    }

    public function describe(): array
    {
        return [$this->table => array_values(array_unique(array_filter([$this->tenantColumn, $this->softDelete, ...$this->columns])))];
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        if ($context->tenant <= 0) {
            return new ProofResult(false, 'Not started yet');
        }

        $filled = $this->base($context->tenant);
        $grammar = $filled->getGrammar();

        foreach ($this->columns as $column) {
            $filled->whereRaw("TRIM(CAST({$grammar->wrap($column)} AS CHAR)) <> ''");
        }

        if ($filled->exists()) {
            return new ProofResult(true, 'Filled in');
        }

        $rows = $this->base($context->tenant)->limit(self::LOOK_AT)->get($this->columns);

        if ($rows->isEmpty()) {
            return new ProofResult(false, 'Not started yet');
        }

        // the row closest to complete says what is missing: a second, half-filled row does not hide that the first one lacks only one thing
        $fewest = null;
        foreach ($rows as $row) {
            $blank = array_values(array_filter($this->columns, fn (string $column) => trim((string) ($row->{$column} ?? '')) === ''));

            if ($fewest === null || count($blank) < count($fewest)) {
                $fewest = $blank;
            }
        }

        return new ProofResult(false, 'Still blank: ' . implode(', ', array_map(fn (string $column) => $this->label($column), $fewest ?? $this->columns)));
    }

    /** The words for a column: the journey's own, else the column name as plain words. */
    public function label(string $column): string
    {
        if (isset($this->labels[$column])) {
            return $this->labels[$column];
        }

        $words = str_replace('_', ' ', (string) preg_replace('/_id$/', '', $column));

        return trim($words) === '' ? $column : $words;
    }

    private function base(int $tenant): Builder
    {
        $query = DB::table($this->table)->where($this->tenantColumn, $tenant);

        if ($this->softDelete !== null) {
            $query->whereNull($this->softDelete);
        }

        return $query;
    }
}
