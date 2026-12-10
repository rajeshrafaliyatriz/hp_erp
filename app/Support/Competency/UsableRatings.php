<?php

namespace App\Support\Competency;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * "MAY THIS RATING COUNT?" - THE ONE RULE EVERY READER OF `competency_kasba_rating` ASKS (X1, 7 Dec 2026).
 *
 * A rating can be marked as TEST DATA (the column `is_test_data`, with who / when / why beside it): 24 ratings of "1" written in 15 seconds by an account that never logged in, and
 * 10 ratings an administrator test account gave itself, make three people look weak on live organisation 6 (TE5-PROPOSALS section 1). They must stop counting and must stay on file.
 * This class is the single answer every reader shares, the pattern of UsableCompetencies (FO11): a rating COUNTS unless it is marked.
 *
 * WHAT IT NEVER DOES
 *   - It deletes and rewrites nothing. A marked rating keeps its value, its source, its assessor and its date; it is simply not read by the engine, the screens, the counts and the
 *     dashboards while it is marked, and counts again the moment the mark is taken off (the mark command has a rollback). Only RatingWriter writes the table and it writes the mark.
 *   - It does not change a query when there is nothing to hide. scope() asks ONCE per connection whether the column exists (information_schema, the only portable question on the live
 *     MariaDB 10.1: Schema::hasColumn() throws there) and, when it does not, returns the query untouched: a back end deployed BEFORE the migration reads exactly as it always did. With
 *     the column there and nothing marked the added condition is true for every row, so the answer cannot differ either.
 *   - It does not throw. A column that cannot be looked up reads as "not there", the same stance as UsableCompetencies::hiddenReasons().
 *   - It never filters by organisation: a mark is on one row, and the readers already filter by `sub_institute_id`.
 *
 * ON A JOIN. The readers that LEFT JOIN the rating table (My capability, the rating screen, the radar, the roll-up) must put the condition in the join's ON clause, never in WHERE: in
 * WHERE it would turn the left join into an inner one and drop every item the person has not been rated on. scope($join, 'r') does exactly that, because a JoinClause is a query builder.
 * A marked rating therefore comes back as "not rated yet", which is what the engine says about it.
 *
 * The condition is `COALESCE(<alias>.is_test_data, 0) = 0`: valid on MariaDB 10.1 and sqlite, and a NULL (a column somebody added by hand without the default) reads as "not marked".
 */
final class UsableRatings
{
    public const TABLE = 'competency_kasba_rating';

    /** The one column the readers test. 1 = marked as test data. */
    public const FLAG = 'is_test_data';

    /** The three columns that say who marked it, when and why. They hold NULL while the flag is 0. */
    public const MARKERS = ['test_marked_at', 'test_marked_by', 'test_reason'];

    /** @var WeakMap<ConnectionInterface, list<string>>|null the columns found on each connection, kept only once the flag column was found (a column does not disappear) */
    private static ?WeakMap $found = null;

    /* ── does the schema have it? ───────────────────────────────────────────── */

    /**
     * Which of the four columns the rating table has on this connection (default: the default connection). Empty when the table or the lookup is not there.
     *
     * @return list<string>
     */
    public static function columns(?ConnectionInterface $connection = null): array
    {
        $connection ??= DB::connection();
        self::$found ??= new WeakMap();

        if (isset(self::$found[$connection])) {
            return self::$found[$connection];
        }

        $wanted = [self::FLAG, ...self::MARKERS];

        try {
            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $rows = $connection->select(
                    'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?, ?, ?)',
                    [self::TABLE, ...$wanted]
                );
                $found = array_map(fn ($row) => strtolower((string) ($row->c ?? $row->COLUMN_NAME ?? '')), $rows);
            } else {
                $schema = $connection->getSchemaBuilder();
                $found = array_values(array_filter($wanted, fn (string $column) => $schema->hasColumn(self::TABLE, $column)));
            }
        } catch (\Throwable) {
            return [];
        }

        $found = array_values(array_intersect($wanted, $found));

        if (in_array(self::FLAG, $found, true)) {
            self::$found[$connection] = $found;
        }

        return $found;
    }

    /** Does this connection have the flag column? (When not, nothing in this class changes any query.) */
    public static function present(?ConnectionInterface $connection = null): bool
    {
        return in_array(self::FLAG, self::columns($connection), true);
    }

    /** Forget what was found (a test that adds or drops the columns in the middle of its run; a migration run inside a long-lived process). */
    public static function forget(): void
    {
        self::$found = null;
    }

    /* ── the rule, with no database ─────────────────────────────────────────── */

    /** Is this rating row (an object or an array carrying the flag) marked as test data? A row that does not carry the flag is not. */
    public static function isMarked(object|array|null $row): bool
    {
        if ($row === null) {
            return false;
        }

        $value = is_array($row) ? ($row[self::FLAG] ?? null) : ($row->{self::FLAG} ?? null);

        return $value !== null && (int) $value !== 0;
    }

    /**
     * The values that take a mark off a row, for the columns this connection has: the flag back to 0 and the three marker columns to NULL. [] when the flag column is not there.
     *
     * @return array<string, int|null>
     */
    public static function clearValues(?ConnectionInterface $connection = null): array
    {
        $present = self::columns($connection);
        if (!in_array(self::FLAG, $present, true)) {
            return [];
        }

        $values = [self::FLAG => 0];
        foreach (self::MARKERS as $column) {
            if (in_array($column, $present, true)) {
                $values[$column] = null;
            }
        }

        return $values;
    }

    /* ── the rule, against the database ─────────────────────────────────────── */

    /**
     * The query scope: leave out the marked ratings. $alias is the table's alias in the query when it has one ('r'), null for the bare table. Works on a query builder, an Eloquent builder and
     * a join clause (inside the closure of join / leftJoin, where it adds to the ON clause). When the column is not there the query is returned untouched.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Query\JoinClause|EloquentBuilder  $query
     * @return \Illuminate\Database\Query\Builder|\Illuminate\Database\Query\JoinClause|EloquentBuilder
     */
    public static function scope($query, ?string $alias = null)
    {
        $builder = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        if (!self::present($builder->getConnection())) {
            return $query;
        }

        $column = $builder->getGrammar()->wrap(($alias !== null && $alias !== '' ? $alias . '.' : '') . self::FLAG);
        $query->whereRaw('COALESCE(' . $column . ', 0) = 0');

        return $query;
    }

    /**
     * The same rule for the HISTORY readers: leave out the history line that wrote a rating which is marked as test data now. A history line says what a rating was changed from and to; the
     * line of a marked rating is part of the same test data (24 lines on live organisation 6, measured: each has the same person, item and timestamp as its rating). The line stays on file.
     * $alias is the history table's alias in the query ('h'), or null for the bare `competency_rating_history`. When the flag column is not there the query is untouched.
     *
     * Matches on organisation + person + item + the exact moment (rated_at = changed_at: RatingWriter writes both from one clock reading). A line of an earlier, real rating on the same
     * item has another moment and stays. Valid on MariaDB 10.1 (a correlated NOT EXISTS).
     *
     * @param  \Illuminate\Database\Query\Builder|EloquentBuilder  $query
     * @return \Illuminate\Database\Query\Builder|EloquentBuilder
     */
    public static function scopeHistory($query, ?string $alias = null)
    {
        $builder = $query instanceof EloquentBuilder ? $query->getQuery() : $query;

        if (!self::present($builder->getConnection())) {
            return $query;
        }

        $h = $alias !== null && $alias !== '' ? $alias : 'competency_rating_history';

        return $query->whereNotExists(function ($marked) use ($h) {
            $marked->selectRaw('1')->from(self::TABLE . ' as ut')
                ->whereColumn('ut.sub_institute_id', $h . '.sub_institute_id')
                ->whereColumn('ut.user_id', $h . '.user_id')
                ->whereColumn('ut.kasba_item_id', $h . '.kasba_item_id')
                ->whereColumn('ut.rated_at', $h . '.changed_at')
                ->where('ut.' . self::FLAG, '!=', 0);
        });
    }

    /**
     * The same rule as a fragment of raw SQL, for the one reader that is a hand-written sub-select: ' AND COALESCE(r.is_test_data, 0) = 0', or '' when the column is not there.
     * (Unquoted names: the alias is the caller's own literal, never a request value.)
     */
    public static function andSql(string $alias = '', ?ConnectionInterface $connection = null): string
    {
        if (!self::present($connection)) {
            return '';
        }

        return ' AND COALESCE(' . ($alias !== '' ? $alias . '.' : '') . self::FLAG . ', 0) = 0';
    }
}
