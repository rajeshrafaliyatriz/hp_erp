<?php

namespace App\Domain\Onboarding\Proof;

use InvalidArgumentException;

/**
 * HOW "DONE" IS DECIDED (CONTRACT.md section 3).
 *
 * A proof reads real rows, at request time, and says whether a step is done. Nothing is remembered except what data cannot prove (a manual acknowledgement or a
 * skip, kept by the state store). The catalogue builds its proofs through the static factories below and never `new`s a subclass.
 *
 * Every proof also says what it READS (`describe()`): table => every column, so the catalogue integrity test and `onboarding:verify-catalogue` can check the lot
 * against a database and a renamed column fails a test instead of silently breaking a step.
 *
 * What binds every proof (and the tests that prove it): the organisation filter on every query; soft-deleted rows never count; group delegates are never
 * people; a per-user proof reads only the asking person's own rows.
 */
abstract class Proof
{
    /**
     * N or more rows of the organisation. `$where` is a list of `[column, operator, value]` triples, e.g. `[['status', '=', 1]]`. With `$userColumn` the proof
     * counts only the ASKING person's own rows (a per-user proof). `$noun` (optional, last) is what the count is called in the sentence the person reads: "department"
     * gives "3 departments", "person/people" writes both forms; without it the proof gives numbers only (`have` / `need`) and no sentence.
     *
     * @param  list<array{0: string, 1: string, 2: mixed}>  $where
     */
    public static function rows(string $table, int $min = 1, string $tenantColumn = 'sub_institute_id', ?string $softDelete = 'deleted_at', array $where = [], ?string $userColumn = null, ?string $noun = null): self
    {
        return new RowsProof($table, $min, $tenantColumn, $softDelete, $where, $userColumn, $noun);
    }

    /** The organisation's people: `tbluser` with status 1, not deleted, group delegates left out. */
    public static function people(int $min): self
    {
        return new PeopleProof($min, false);
    }

    /** As `people()`, but only those who have a reporting manager (`reporting_manager_id > 0`). */
    public static function peopleWithManager(int $min = 1): self
    {
        return new PeopleProof($min, true);
    }

    /**
     * A row of the organisation exists AND every listed column is non-blank. This is what beats the seeded-row false positive (a row that only exists because
     * provisioning created it, with its columns still empty). It says what is missing in words ("Still blank: address, industry", "Not started yet", "Filled in") and reports
     * no `have` / `need`. A column is named by its own name as plain words (`registered_address` -> "registered address", a trailing `_id` dropped); `$labels` (column => words,
     * optional, last) gives a column other words.
     *
     * @param  list<string>  $columns
     * @param  array<string, string>|null  $labels
     */
    public static function fields(string $table, array $columns, string $tenantColumn = 'sub_institute_id', ?string $softDelete = 'deleted_at', ?array $labels = null): self
    {
        return new FieldsProof($table, $columns, $tenantColumn, $softDelete, $labels);
    }

    /** An event of this type is on the organisation's event store (and, with `$byViewer`, was done by the asking person). */
    public static function event(string $type, bool $byViewer = false): self
    {
        return new EventProof($type, $byViewer);
    }

    /** Data cannot prove this step: only an explicit "acknowledge" completes it. */
    public static function manual(): self
    {
        return new ManualProof();
    }

    /** @param class-string<CustomProof> $class */
    public static function custom(string $class): self
    {
        return new CustomProofAdapter($class);
    }

    /** rows | people | fields | event | manual | custom */
    abstract public function type(): string;

    /** Look at the data and answer. Must filter by `$context->tenant` on every query. */
    abstract public function evaluate(ProofContext $context): ProofResult;

    /**
     * Every table the proof reads and every column it reads on it (the tenant column, the soft-delete column, the user column, the `where` columns, the `fields()`
     * columns). A proof that reads nothing (manual) returns [].
     *
     * @return array<string, list<string>>
     */
    abstract public function describe(): array;

    /** True when the answer depends on WHO is asking (their own rows). An organisation step may never carry such a proof. */
    public function perUser(): bool
    {
        return false;
    }

    /** True when only an explicit acknowledgement completes the step. */
    public function isManual(): bool
    {
        return false;
    }

    /** An identifier reaches the query builder, which quotes it: this only refuses what could never be a name. */
    protected static function identifier(string $name, string $what): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("A proof's {$what} must be a plain table or column name, got '{$name}'.");
        }

        return $name;
    }
}
