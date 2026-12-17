<?php

namespace App\Services\Fields;

use App\Domain\Fields\FieldType;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Surface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/**
 * "Only the employees whose Blood group is O positive": narrows a LIST of records by what is typed into custom fields. A list screen's own controller makes one call, after its own
 * filters, and keeps its own query, its own paging and its own reply.
 *
 * The request carries `cf[<field id>]=<value>`. A pick-one or pick-several field may carry a list of values, which means "any of these"; a yes / no field takes yes, no, true, false, 1 or 0.
 * What each kind of field means as a filter: text, long text, phone and email "contains" (the box is a search, not an exact match); number "equals" (compared as a number, so 5 finds
 * 5.0); date "equals"; pick one "is one of"; pick several "has any of"; yes / no "is".
 *
 * What this guards, in the order it is asked:
 *
 *   1. The field must be one the resolver gives THIS person as a FILTER of this kind of record: this organisation's, an offered one this organisation switched on, active, allowed by the
 *      field's own role lists, and never a sensitive field the person sees only as "••••" (filtering would read the hidden answer out one guess at a time). Which field ids exist at all is
 *      never revealed: any other id, from any organisation, gets the same sentence.
 *   2. The person must be allowed to see the records of this kind in general (`ValueStore::resolve` gives a filter to nobody else). Somebody who may see only their own record could
 *      otherwise read their colleagues' answers by asking who matches.
 *   3. A request that names something the person may not filter by is REFUSED, never ignored. An ignored filter shows the whole list as though it were the answer, and a person believes it.
 *   4. Values are BOUND. The only names that reach the SQL are the registry's (the answers table's own columns and the caller's record-id column); nothing the request typed.
 *   5. Every condition carries the person's organisation and the kind of record, so an answer row that says otherwise (another organisation's, another kind of record's) never matches.
 *
 * Each condition is an EXISTS over the answers table: one lookup on the unique key (kind of record, record, field) per candidate row, so a list of a thousand people costs a thousand
 * index probes per condition and never joins or multiplies rows. A request with no `cf` does nothing at all, not even a query.
 */
final class ListFilter
{
    /** The request parameter. */
    public const PARAM = 'cf';

    /** The optional list sort parameter: `<field id>:asc` or `<field id>:desc`. */
    public const SORT_PARAM = 'cf_sort';

    /** Most conditions one request may carry (each is one lookup per row). */
    public const MAX_CONDITIONS = 5;

    /** Most values one pick-one or pick-several condition may carry. */
    public const MAX_VALUES = 20;

    /** The longest value a condition may carry (the longest answer a short field stores). */
    public const MAX_TEXT = 191;

    public function __construct(
        private readonly EntityRegistry $registry,
        private readonly ValueStore $values,
        private readonly ActorFactory $actors,
    ) {
    }

    /**
     * Narrows `$query` by the request's custom-field conditions.
     *
     * @param  Builder  $query  the list's query
     * @param  string  $entityKey  the kind of record the list is of (a registry key, e.g. `tbluser`)
     * @param  object  $user  the signed-in person (the token's owner)
     * @param  string  $recordColumn  the column of the list's query that holds the record id, written by the calling controller (e.g. `u.id`), never taken from a request
     *
     * @throws FieldRefusal a plain sentence (422) when a condition names a field this person may not filter by, or carries a value that field cannot hold
     */
    public function apply(Builder $query, string $entityKey, object $user, Request $request, string $recordColumn): void
    {
        $asked = $request->input(self::PARAM);

        if ($asked === null || $asked === '' || $asked === []) {
            return;
        }

        if (! is_array($asked)) {
            throw new FieldRefusal('The custom-field filter was not understood.');
        }

        $conditions = [];

        foreach ($asked as $key => $raw) {
            if (! is_int($key) && ! ctype_digit((string) $key)) {
                throw new FieldRefusal('The custom-field filter was not understood.');
            }

            $answers = $this->cleaned($raw);

            if ($answers !== []) {   // an empty box means "not filtering by this"
                $conditions[(int) $key] = $answers;
            }
        }

        if ($conditions === []) {
            return;
        }

        if (count($conditions) > self::MAX_CONDITIONS) {
            throw new FieldRefusal('Use at most ' . self::MAX_CONDITIONS . ' custom-field filters at a time.');
        }

        $entity = $this->registry->find($entityKey);
        $actor = $this->actors->forUser($user);

        if ($entity === null || ! $entity->hasSurface(Surface::FILTER) || $actor->orgId === null) {
            throw new FieldRefusal('This list cannot be filtered by custom fields.');
        }

        $allowed = [];

        foreach ($this->values->resolve($entity, $actor, Surface::FILTER) as $field) {
            $allowed[$field->definition->id] = $field;
        }

        foreach ($conditions as $fieldId => $answers) {
            $field = $allowed[$fieldId] ?? null;

            if ($field === null) {
                throw FieldRefusal::field(self::PARAM . '.' . $fieldId, 'That custom field cannot be used to filter this list. Reload the page and try again.');
            }

            [$sql, $bindings] = $this->condition($field, $answers);
            $orgId = $actor->orgId;

            $query->whereExists(function (Builder $answer) use ($entity, $orgId, $fieldId, $recordColumn, $sql, $bindings): void {
                $answer->selectRaw('1')
                    ->from(FieldRepository::VALUES . ' as cfv')
                    ->where('cfv.record_table', $entity->table)
                    ->where('cfv.sub_institute_id', $orgId)
                    ->where('cfv.field_id', $fieldId)
                    ->whereColumn('cfv.record_id', $recordColumn)
                    ->whereRaw($sql, $bindings);
            });
        }
    }

    /**
     * Orders a list by one custom field the actor may see on the list surface.
     * The field id is checked against the resolver; only the fixed SQL type and
     * direction fragments are interpolated, while the record, tenant and field
     * values stay bindings.
     */
    public function applySort(Builder $query, string $entityKey, object $user, Request $request, string $recordColumn): void
    {
        $raw = $request->input(self::SORT_PARAM);

        if ($raw === null || $raw === '') {
            return;
        }

        if (! is_string($raw) || ! preg_match('/^(\d+):(asc|desc)$/D', trim($raw), $match)) {
            throw new FieldRefusal('The custom-field sort was not understood.');
        }

        $fieldId = (int) $match[1];
        $direction = $match[2] === 'desc' ? 'DESC' : 'ASC';
        $entity = $this->registry->find($entityKey);
        $actor = $this->actors->forUser($user);

        if ($entity === null || ! $entity->hasSurface(Surface::LIST) || $actor->orgId === null) {
            throw new FieldRefusal('This list cannot be sorted by custom fields.');
        }

        $field = null;

        foreach ($this->values->resolve($entity, $actor, Surface::LIST) as $candidate) {
            if ($candidate->definition->id === $fieldId) {
                $field = $candidate;
                break;
            }
        }

        if ($field === null || $field->masked) {
            throw FieldRefusal::field(self::SORT_PARAM, 'That custom field cannot be used to sort this list. Reload the page and try again.');
        }

        $type = $field->definition->type;
        $cast = $type === FieldType::NUMBER ? 'DECIMAL(30, 10)' : null;
        $value = '(SELECT cfv.value FROM ' . FieldRepository::VALUES . ' as cfv'
            . ' WHERE cfv.record_table = ?'
            . ' AND cfv.sub_institute_id = ?'
            . ' AND cfv.field_id = ?'
            . ' AND cfv.record_id = ' . $recordColumn
            . ' LIMIT 1)';

        $expression = $cast === null
            ? $value
            : 'CAST(' . $value . ' AS ' . $cast . ')';

        $query->orderByRaw($expression . ' ' . $direction, [$entity->table, $actor->orgId, $fieldId]);
    }

    /**
     * The values of one condition as trimmed, non-empty, distinct text.
     *
     * @return list<string>
     */
    private function cleaned(mixed $raw): array
    {
        $out = [];

        foreach (is_array($raw) ? $raw : [$raw] as $one) {
            if (is_bool($one)) {
                $one = $one ? '1' : '0';
            }

            if (! is_scalar($one)) {
                throw new FieldRefusal('The custom-field filter was not understood.');
            }

            $text = trim((string) $one);

            if ($text === '') {
                continue;
            }

            if (mb_strlen($text) > self::MAX_TEXT) {
                throw new FieldRefusal('A custom-field filter value can be at most ' . self::MAX_TEXT . ' characters.');
            }

            $out[$text] = $text;
        }

        if (count($out) > self::MAX_VALUES) {
            throw new FieldRefusal('A custom-field filter can name at most ' . self::MAX_VALUES . ' values.');
        }

        return array_values($out);
    }

    /**
     * The SQL (over the answer row `cfv`) and its bound values for one field's condition.
     *
     * @param  non-empty-list<string>  $answers
     * @return array{0: string, 1: list<string>}
     */
    private function condition(ResolvedField $field, array $answers): array
    {
        $type = $field->definition->type;
        $name = $field->definition->label;

        if ($type === FieldType::DROPDOWN || $type === FieldType::CHECKBOX) {
            return ['cfv.value IN (' . implode(', ', array_fill(0, count($answers), '?')) . ')', $answers];
        }

        if ($type === FieldType::PICKMANY) {
            // Stored as `|a|b|`, so `|a|` never finds `|ab|`.
            return [
                '(' . implode(' OR ', array_fill(0, count($answers), "cfv.value LIKE ? ESCAPE '!'")) . ')',
                array_map(static fn (string $answer): string => '%|' . self::like($answer) . '|%', $answers),
            ];
        }

        if (count($answers) > 1) {
            throw FieldRefusal::field(self::PARAM . '.' . $field->definition->id, "\"{$name}\" can be filtered by one value at a time.");
        }

        $one = $answers[0];

        return match ($type) {
            FieldType::NUMBER => $this->number($field, $one),
            FieldType::DATE => $this->date($field, $one),
            FieldType::YESNO => $this->yesNo($field, $one),
            default => ["cfv.value LIKE ? ESCAPE '!'", ['%' . self::like($one) . '%']],   // text, long text, phone, email (and the legacy file name): "contains"
        };
    }

    /** @return array{0: string, 1: list<string>} */
    private function number(ResolvedField $field, string $answer): array
    {
        if (! preg_match('/^-?\d{1,20}(\.\d{1,10})?$/', $answer)) {
            throw FieldRefusal::field(self::PARAM . '.' . $field->definition->id, "Enter a number to filter \"{$field->definition->label}\" by.");
        }

        return ['CAST(cfv.value AS DECIMAL(30, 10)) = CAST(? AS DECIMAL(30, 10))', [$answer]];
    }

    /** @return array{0: string, 1: list<string>} */
    private function date(ResolvedField $field, string $answer): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $answer);

        if ($date === false || $date->format('Y-m-d') !== $answer) {
            throw FieldRefusal::field(self::PARAM . '.' . $field->definition->id, "Pick a date to filter \"{$field->definition->label}\" by.");
        }

        return ['cfv.value = ?', [$answer]];
    }

    /** @return array{0: string, 1: list<string>} */
    private function yesNo(ResolvedField $field, string $answer): array
    {
        $word = match (strtolower($answer)) {
            'yes', 'true', '1' => 'yes',
            'no', 'false', '0' => 'no',
            default => null,
        };

        if ($word === null) {
            throw FieldRefusal::field(self::PARAM . '.' . $field->definition->id, "Choose yes or no to filter \"{$field->definition->label}\" by.");
        }

        return ['cfv.value = ?', [$word]];
    }

    /** A value made safe to sit inside a LIKE pattern whose escape character is `!`: the wildcards are letters, not wildcards. */
    private static function like(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }
}
