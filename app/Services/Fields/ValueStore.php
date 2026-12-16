<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\FieldResolver;
use App\Domain\Fields\GuardValidation;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Surface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reading and writing the ANSWERS to custom fields (CONTRACT.md sections 3, 4, 5, 9). Definitions are `FieldService`'s.
 *
 * THE RULES, IN THE ORDER A CALL MEETS THEM
 * 1. R5: the organisation is the token owner's (`Actor::orgId`); an account with none gets nothing.
 * 2. R3: a record is real and belongs to THAT organisation (`RecordLocator`), or it is "no such record": the same answer for a deleted record, another organisation's record and a number
 *    that was never used, so the caller learns nothing.
 * 3. The record's own rule (`RecordPolicy`): may this person see it / change it. Never the Platform Services rights: those decide who may EDIT FIELD SETTINGS, which is a different
 *    question (an HR person fills in an employee's fields without being allowed anywhere near Field settings).
 * 4. The field's own rule: only a field the resolver gave this person on this screen can be read or written (`FieldResolver`: scope, state, role lists, sensitivity).
 * 5. The answer's own rule: type, choices, limits, formats and "required" (`GuardValidation` over `AnswerValidator`).
 *
 * Every read of an answer carries the organisation, so a field id guessed from another organisation reads nothing.
 */
final class ValueStore
{
    /** Most ids one list read answers for (a Directory page is far smaller; this only stops a request naming a whole table). */
    public const MAX_IDS = 500;

    public function __construct(
        private readonly FieldRepository $fields,
        private readonly ActorFactory $actors,
        private readonly RecordLocator $records,
        private readonly PolicyFactory $policies,
        private readonly FieldRights $rights,
        private readonly FieldAudit $audit,
    ) {
    }

    /**
     * The fields this person sees on one screen of this kind of record, in order.
     *
     * @return list<ResolvedField>
     */
    public function resolve(Entity $entity, Actor $actor, string $surface): array
    {
        if ($actor->orgId === null) {
            return [];
        }

        // A filter narrows a LIST by what is in other people's answers, so it is offered only to somebody who may see the records of this kind in general: a person who may see only their own
        // record would otherwise read their colleagues' answers by asking who matches. Record 0 asks the policy that general question; a rule that can only answer for one real record
        // refuses it, which is the safe side.
        if ($surface === Surface::FILTER && ! $this->policies->for($entity)->canView($actor, $actor->orgId, 0)) {
            return [];
        }

        $parent = $this->actors->parentOf($actor->orgId);

        return FieldResolver::resolve(
            $this->fields->candidates($entity, $actor->orgId, $parent),
            $actor->orgId,
            $parent,
            $this->fields->orgStates($actor->orgId),
            $surface,
            $actor,
        );
    }

    /**
     * `GET /resolve/{entity}/{surface}?record=`: the fields of a screen for this person, with the record's answers when one is asked for.
     *
     * @return array<string, mixed>
     */
    public function form(Entity $entity, Actor $actor, string $surface, ?int $recordId): array
    {
        if (! Surface::isValid($surface) || ! $entity->hasSurface($surface)) {
            throw FieldRefusal::notFound('That screen has no custom fields.');
        }

        $withRecord = $recordId !== null && $recordId > 0 && $surface !== Surface::CREATE;
        $org = $withRecord ? $this->requireRecord($entity, $actor, (int) $recordId, $surface === Surface::EDIT ? 'edit' : 'view') : null;
        $resolved = $this->resolve($entity, $actor, $surface);
        $values = $withRecord ? ($this->read($entity, (int) $org, [(int) $recordId], $resolved)[(int) $recordId] ?? []) : [];

        return [
            'entity' => $entity->key,
            'surface' => $surface,
            // May this person change the fields of this kind of record (Field settings)? A form uses it to offer "Add or change custom fields" only to somebody who can, without a second
            // request that would be refused (and logged as an error) for everybody else.
            'can_manage' => $this->rights->allows($actor, 'edit', $entity),
            // May this person see the records of this kind in general, not only their own? A list shows custom columns and filters only to somebody who may: for anybody else a column would be empty
            // for everybody but themself, and a filter would be refused. Record 0 asks the policy that general question (see ListFilter and `RecordPolicy`).
            'can_view_all' => $this->policies->for($entity)->canView($actor, (int) $actor->orgId, 0),
            'fields' => array_map(static fn (ResolvedField $r): array => FieldPresenter::resolved($r, $values[$r->definition->id] ?? null, $withRecord), $resolved),
        ];
    }

    /**
     * `GET /values/{entity}/{id}`: one record's answers, as this person may see them.
     *
     * @return array<string, mixed>
     */
    public function record(Entity $entity, Actor $actor, int $recordId): array
    {
        $org = $this->requireRecord($entity, $actor, $recordId, 'view');
        $resolved = $this->resolve($entity, $actor, Surface::DETAIL);
        $values = $this->read($entity, $org, [$recordId], $resolved)[$recordId] ?? [];
        $out = [];

        foreach ($resolved as $r) {
            $out[(string) $r->definition->id] = FieldPresenter::shown($r, $values[$r->definition->id] ?? null);
        }

        return ['fields' => $this->columns($resolved), 'values' => $out === [] ? new \stdClass() : $out];
    }

    /**
     * `GET /values/{entity}?ids=1,2,3`: the answers of a LIST of records in one call (a Directory page). Only records that are real and the person may see are answered for; the rest are
     * simply absent from the reply.
     *
     * `$only` narrows the answer to those fields (a screen that shows three columns asks for three, not for all forty): it can only ever take away from what the person may see, never add to it,
     * and an empty list means "every field".
     *
     * @param  list<int>  $ids
     * @param  list<int>  $only
     * @return array<string, mixed>
     */
    public function batch(Entity $entity, Actor $actor, array $ids, array $only = []): array
    {
        $org = $this->requireOrg($actor);
        $resolved = $this->resolve($entity, $actor, Surface::LIST);

        if ($only !== []) {
            $resolved = array_values(array_filter($resolved, static fn (ResolvedField $r): bool => in_array($r->definition->id, $only, true)));
        }

        $policy = $this->policies->for($entity);
        $visible = array_values(array_filter(
            $this->records->idsInOrg($entity, $org, array_slice($ids, 0, self::MAX_IDS)),
            static fn (int $id): bool => $policy->canView($actor, $org, $id),
        ));
        $found = $this->read($entity, $org, $visible, $resolved);
        $values = [];

        foreach ($visible as $id) {
            $row = [];

            foreach ($resolved as $r) {
                $row[(string) $r->definition->id] = FieldPresenter::shown($r, $found[$id][$r->definition->id] ?? null);
            }

            $values[(string) $id] = $row === [] ? new \stdClass() : $row;
        }

        return ['fields' => $this->columns($resolved), 'values' => $values === [] ? new \stdClass() : $values];
    }

    /**
     * `POST /values/{entity}/{id}`: saves the answers of one existing record.
     *
     * A field left out is left alone. An answer that cannot be saved is reported and the others are still saved ("a stale form naming a field somebody hid a minute ago should save the
     * rest"); the caller turns "every answer was refused" into a 422.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array{saved: int, ignored: list<int>, invalid: array<int, string>, warnings: list<string>}
     */
    public function save(Entity $entity, Actor $actor, int $recordId, array $answers): array
    {
        $org = $this->requireRecord($entity, $actor, $recordId, 'edit');
        $check = $this->validate($entity, $actor, Surface::EDIT, $answers, $recordId);

        return [
            'saved' => $this->persist($entity, $actor, $org, $recordId, $check['clean']),
            'ignored' => $check['ignored'],
            'invalid' => $check['errors'],
            'warnings' => [],
        ];
    }

    /**
     * The guard's first half: what may be saved, what is refused and what is not this person's to write, for answers that arrive WITH a host's own save. Writes nothing.
     *
     * On an EDIT of a known record (`$recordId`), an answer that is exactly what is already saved is set aside before anything is checked, and so is an empty answer to a field that
     * holds nothing: an edit form re-sends every field it shows, and (1) an old answer must never be refused for no fault of the person editing (the choice it used may have been taken
     * away since, a limit tightened, a format made stricter), (2) a record saved before a "required" rule existed is not stopped from an unrelated edit by a field it never had (decision
     * D6: a required field applies to new records and to changes, not retroactively), and (3) no empty row is written for every field nobody touched. Only a CHANGED answer is judged by
     * today's rules: clearing a value that exists is a change, and a required field refuses it.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array{errors: array<int, string>, ignored: list<int>, clean: array<int, ?string>}
     */
    public function validate(Entity $entity, Actor $actor, string $surface, array $answers, ?int $recordId = null): array
    {
        $resolved = $this->resolve($entity, $actor, $surface);

        if ($surface === Surface::EDIT && $recordId !== null && $recordId > 0 && $answers !== [] && $actor->orgId !== null) {
            $stored = $this->read($entity, $actor->orgId, [$recordId], $resolved)[$recordId] ?? [];

            foreach ($answers as $key => $answer) {
                $fieldId = is_int($key) ? $key : (ctype_digit((string) $key) ? (int) $key : null);

                if ($fieldId === null || (! is_scalar($answer) && $answer !== null)) {
                    continue;   // not a field id, or a list (a pick-several answer is compared by the validator, not as text)
                }

                $was = trim((string) ($stored[$fieldId] ?? ''));
                $now = trim((string) ($answer ?? ''));

                if ($now === $was) {
                    unset($answers[$key]);
                }
            }
        }

        return GuardValidation::check($resolved, $answers, $surface);
    }

    /**
     * The guard's second half, after the host answered 2xx: proves the record is the actor's organisation's and that the person may change it, then writes `$clean`.
     *
     * `$created` is true when the host has just MADE the record in this very request (a create route): the host has already decided that this person may make it, and a person who
     * applied for leave, or who may add a lead but not edit one, must still be able to fill in the fields of what they just made. So the right to EDIT is not asked again; what is asked is
     * that the record is in the person's organisation and that it has no answers yet (a record that has some is not new, and is judged as an edit, so a create route that answered with an
     * old record cannot be used to write into it).
     *
     * @param  array<int, ?string>  $clean
     */
    public function persistForRecord(Entity $entity, Actor $actor, int $recordId, array $clean, bool $created = false): int
    {
        if ($created) {
            $org = $this->requireOrg($actor);

            if ($this->records->orgOf($entity, $recordId) === $org && ! $this->records->hasAnswers($entity, $recordId, $org)) {
                return $this->persist($entity, $actor, $org, $recordId, $clean);
            }
        }

        $org = $this->requireRecord($entity, $actor, $recordId, 'edit');

        return $this->persist($entity, $actor, $org, $recordId, $clean);
    }

    /** The record's organisation, once the record is proven real and this person is allowed the verb on it; otherwise a refusal that reveals nothing about other organisations. */
    public function requireRecord(Entity $entity, Actor $actor, int $recordId, string $verb): int
    {
        $org = $this->requireOrg($actor);

        if ($this->records->orgOf($entity, $recordId) !== $org) {
            throw FieldRefusal::notFound('That record no longer exists.');
        }

        $policy = $this->policies->for($entity);
        $allowed = $verb === 'edit' ? $policy->canEdit($actor, $org, $recordId) : $policy->canView($actor, $org, $recordId);

        if (! $allowed) {
            throw FieldRefusal::forbidden($verb === 'edit'
                ? 'Your role may not change this ' . mb_strtolower($entity->label) . '.'
                : 'Your role may not see this ' . mb_strtolower($entity->label) . '.');
        }

        return $org;
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────────── internals

    private function requireOrg(Actor $actor): int
    {
        if ($actor->orgId === null) {
            throw FieldRefusal::forbidden('Your account is not part of an organisation.');
        }

        return $actor->orgId;
    }

    /**
     * The saved answers of these records for these fields, THIS organisation's only.
     *
     * @param  list<int>  $recordIds
     * @param  list<ResolvedField>  $resolved
     * @return array<int, array<int, ?string>> record id => field id => answer
     */
    private function read(Entity $entity, int $org, array $recordIds, array $resolved): array
    {
        $fieldIds = array_map(static fn (ResolvedField $r): int => $r->definition->id, $resolved);

        if ($recordIds === [] || $fieldIds === [] || ! FieldSchema::hasTable(FieldRepository::VALUES)) {
            return [];
        }

        $out = [];

        foreach (DB::table(FieldRepository::VALUES)
            ->where('record_table', $entity->table)
            ->where('sub_institute_id', $org)
            ->whereIn('record_id', $recordIds)
            ->whereIn('field_id', $fieldIds)
            ->get(['record_id', 'field_id', 'value']) as $row) {
            $out[(int) $row->record_id][(int) $row->field_id] = $row->value === null ? null : (string) $row->value;
        }

        return $out;
    }

    /**
     * @param  list<ResolvedField>  $resolved
     * @return list<array{id: int, key: string, label: string, type: string}>
     */
    private function columns(array $resolved): array
    {
        return array_map(static fn (ResolvedField $r): array => [
            'id' => $r->definition->id,
            'key' => $r->definition->key,
            'label' => $r->definition->label,
            'type' => $r->definition->type,
        ], $resolved);
    }

    /**
     * Writes cleaned answers: field id => canonical text (null clears). Every row carries the record's organisation. One row per (record, field): an existing row is updated in place, so
     * "created" stays the first time and a retry is harmless.
     *
     * @param  array<int, ?string>  $clean
     */
    private function persist(Entity $entity, Actor $actor, int $org, int $recordId, array $clean): int
    {
        if ($clean === []) {
            return 0;
        }

        // The answers and their audit rows are one unit: a rollback leaves neither.
        return DB::transaction(function () use ($entity, $actor, $org, $recordId, $clean): int {
            // What is saved for these fields right now, so the Audit Log can say what each answer was BEFORE.
            $before = [];

            foreach (DB::table(FieldRepository::VALUES)
                ->where('record_table', $entity->table)
                ->where('sub_institute_id', $org)
                ->where('record_id', $recordId)
                ->whereIn('field_id', array_keys($clean))
                ->get(['field_id', 'value']) as $row) {
                $before[(int) $row->field_id] = $row->value === null ? null : (string) $row->value;
            }

            $written = 0;

            foreach ($clean as $fieldId => $value) {
                $this->put($entity->table, $recordId, (int) $fieldId, $org, $value, $actor->userId);
                $written++;
            }

            $this->audit->answers($entity, $actor, $org, $recordId, $before, $clean);

            return $written;
        });
    }

    private function put(string $table, int $recordId, int $fieldId, int $org, ?string $value, int $userId): void
    {
        $now = now();
        $where = ['record_table' => $table, 'record_id' => $recordId, 'field_id' => $fieldId];
        $update = ['sub_institute_id' => $org, 'value' => $value, 'updated_by' => $userId, 'updated_at' => $now];

        if (DB::table(FieldRepository::VALUES)->where($where)->exists()) {
            DB::table(FieldRepository::VALUES)->where($where)->update($update);

            return;
        }

        try {
            DB::table(FieldRepository::VALUES)->insert($where + $update + ['created_at' => $now]);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            // Two saves raced to make the row (the unique key held): the other one won, this one is just the update.
            DB::table(FieldRepository::VALUES)->where($where)->update($update);
        }
    }
}
