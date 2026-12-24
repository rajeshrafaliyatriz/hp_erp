<?php

namespace App\Domain\MasterSetup;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE ONLY WRITER AND READER OF `g2g_ms_policy_version`.
 *
 * Append-only by construction: this class has no update and no delete, and `PolicyStoreTest` fails if a statement that changes or removes a row of the table appears anywhere in `app/`.
 * A "change" is a new version. The version in force on date D for a scope is the one with the highest `version_no` among those whose `effective_from` is on or before D, so a version saved
 * for a future date does nothing until that day, and a later save always wins over an earlier one once both are in force.
 *
 * Every method takes the organisation as its first argument and puts it in every query: nothing here can read or write another organisation's rows.
 */
final class PolicyStore
{
    public const TABLE = 'g2g_ms_policy_version';

    /** A payload is a handful of numbers per leave type; a megabyte means something is wrong, and live truncates silently (non-strict MariaDB 10.1). */
    private const MAX_PAYLOAD_BYTES = 65535;

    /**
     * Save a new version.
     *
     * @param  array<string, mixed>|null  $payload  required for `set`, must be null for `inherit`
     * @param  string  $today  today in the ORGANISATION's timezone (Y-m-d): a version may start today or later, never in the past, so a change cannot rewrite what already happened
     *
     * @throws PolicyException
     */
    public function append(
        int $tenant,
        string $area,
        string $scopeType,
        string $scopeId,
        string $state,
        ?array $payload,
        string $effectiveFrom,
        string $today,
        ?string $note,
        ?int $actorId,
        int $schemaVersion = 1,
    ): Version {
        if ($tenant <= 0) {
            throw PolicyException::invalid('There is no organisation to save this for.');
        }
        if (! Scope::isValid($scopeType) || Scope::normaliseId($scopeType, $scopeId) !== $scopeId) {
            throw PolicyException::invalid('This policy cannot be given to that.');
        }
        if (! in_array($state, [Version::SET, Version::INHERIT], true)) {
            throw PolicyException::invalid('Unknown state.');
        }
        if ($state === Version::SET && $payload === null) {
            throw PolicyException::invalid('There is nothing to save.');
        }
        if ($state === Version::INHERIT && ($payload !== null || $scopeType === Scope::ORGANISATION)) {
            throw PolicyException::invalid('The whole organisation has no wider policy to fall back to.');
        }
        if (! self::isDate($effectiveFrom) || ! self::isDate($today)) {
            throw PolicyException::invalid('Choose a valid date.', ['effective_from' => 'Choose a valid date.']);
        }
        if ($effectiveFrom < $today) {
            throw new PolicyException('retroactive', 'A change can start today or later. It cannot change days that have already passed.', ['effective_from' => 'Choose today or a later date.']);
        }

        $json = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false || ($json !== null && strlen($json) > self::MAX_PAYLOAD_BYTES)) {
            throw PolicyException::invalid('This policy is too large to save.');
        }

        $note = $note === null ? null : mb_substr(trim(strip_tags($note)), 0, 255);

        // Two people saving the same scope at the same moment both compute the same next number; the unique index lets one win, the other asks again.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($tenant, $area, $scopeType, $scopeId, $state, $json, $effectiveFrom, $note, $actorId, $schemaVersion) {
                    $next = 1 + (int) ($this->scope($tenant, $area, $scopeType, $scopeId)->lockForUpdate()->max('version_no') ?? 0);

                    $id = DB::table(self::TABLE)->insertGetId([
                        'sub_institute_id' => $tenant,
                        'area_key' => $area,
                        'scope_type' => $scopeType,
                        'scope_id' => $scopeId,
                        'version_no' => $next,
                        'effective_from' => $effectiveFrom,
                        'state' => $state,
                        'payload' => $json,
                        'schema_version' => $schemaVersion,
                        'change_note' => $note === '' ? null : $note,
                        'created_by' => $actorId,
                        'created_at' => now()->format('Y-m-d H:i:s'),
                    ]);

                    return Version::fromRow(DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->first());
                });
            } catch (QueryException $e) {
                if ($attempt === 2 || ! self::isDuplicateKey($e)) {
                    throw $e;
                }
            }
        }

        throw PolicyException::invalid('Could not save. Please try again.');
    }

    /** The version in force on `$asOf` for one scope, or null (nothing saved yet, or everything saved starts later). */
    public function inForce(int $tenant, string $area, string $scopeType, string $scopeId, string $asOf): ?Version
    {
        $row = $this->scope($tenant, $area, $scopeType, $scopeId)
            ->where('effective_from', '<=', $asOf)
            ->orderByDesc('version_no')
            ->first();

        return $row ? Version::fromRow($row) : null;
    }

    /** The newest version saved for one scope even if it has not started yet ("scheduled from ..."), or null. */
    public function latest(int $tenant, string $area, string $scopeType, string $scopeId): ?Version
    {
        $row = $this->scope($tenant, $area, $scopeType, $scopeId)->orderByDesc('version_no')->first();

        return $row ? Version::fromRow($row) : null;
    }

    /**
     * Every scope of an area that has anything saved, each with the version in force on `$asOf` (null while only future versions exist) and the newest version.
     *
     * @return list<array{scope_type: string, scope_id: string, in_force: ?Version, latest: Version}>
     */
    public function scopesOf(int $tenant, string $area, string $asOf): array
    {
        $rows = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('area_key', $area)->orderByDesc('version_no')->get();

        $latest = [];
        $inForce = [];
        foreach ($rows as $row) {
            $key = $row->scope_type . "\0" . $row->scope_id;
            $latest[$key] ??= Version::fromRow($row);
            if (! isset($inForce[$key]) && substr((string) $row->effective_from, 0, 10) <= $asOf) {
                $inForce[$key] = Version::fromRow($row);
            }
        }

        $out = [];
        foreach ($latest as $key => $newest) {
            $out[] = ['scope_type' => $newest->scopeType, 'scope_id' => $newest->scopeId, 'in_force' => $inForce[$key] ?? null, 'latest' => $newest];
        }

        return $out;
    }

    /**
     * The in-force version of every scope of an area, in one query, for resolving many people at once.
     *
     * @return array<string, Version>  keyed "scope_type\0scope_id"
     */
    public function allInForce(int $tenant, string $area, string $asOf): array
    {
        $out = [];
        foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('area_key', $area)->where('effective_from', '<=', $asOf)->orderByDesc('version_no')->get() as $row) {
            $key = $row->scope_type . "\0" . $row->scope_id;
            $out[$key] ??= Version::fromRow($row);
        }

        return $out;
    }

    /**
     * The dates (Y-m-d) on which ANY version of an area, at any level, starts within `(after, upTo]`: the only dates on which anyone's policy can change. Ascending, unique.
     *
     * @return list<string>
     */
    public function startDates(int $tenant, string $area, string $after, string $upTo): array
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('area_key', $area)
            ->where('effective_from', '>', $after)->where('effective_from', '<=', $upTo)
            ->distinct()->orderBy('effective_from')->pluck('effective_from')
            ->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all();
    }

    /**
     * The organisations that have saved ANY version of an area for the whole organisation, in id order. It is the one question that crosses organisations: a sweep that runs for every organisation
     * at once (the weekly deal check, the task mirror's reconcile) needs to know which of them follow words of their own, so it asks each of those and treats every other as unconfigured. It
     * returns ids only, never a payload.
     *
     * @return list<int>
     */
    public function organisationsWith(string $area): array
    {
        return DB::table(self::TABLE)->where('area_key', $area)->where('scope_type', Scope::ORGANISATION)->where('scope_id', '')
            ->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Every version saved for one scope, newest first (the history drawer).
     *
     * @return list<Version>
     */
    public function history(int $tenant, string $area, string $scopeType, string $scopeId, int $limit = 50): array
    {
        return $this->scope($tenant, $area, $scopeType, $scopeId)->orderByDesc('version_no')->limit(max(1, min($limit, 200)))->get()
            ->map(fn ($row) => Version::fromRow($row))->all();
    }

    private function scope(int $tenant, string $area, string $scopeType, string $scopeId)
    {
        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('area_key', $area)
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId);
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    /** MySQL / MariaDB 1062, sqlite 19 (UNIQUE constraint failed). */
    private static function isDuplicateKey(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[1] ?? '');

        return $code === '1062' || $code === '19' || str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry');
    }
}
