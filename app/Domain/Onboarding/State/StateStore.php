<?php

namespace App\Domain\Onboarding\State;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * `g2g_onboarding_state`: the only thing Onboarding remembers, because it is the only thing data cannot prove (CONTRACT.md section 5).
 *
 *   skipped       somebody decided a step does not apply (an organisation step, `user_id` 0, or one person's own step), and why
 *   acknowledged  somebody read a step that data cannot prove
 *   seen          somebody opened a journey (step key `journey:<module>`)
 *
 * Every query names the organisation. The unique key (`sub_institute_id`, `user_id`, `step_key`) means a step has at most one state per person, and a write that loses a
 * race to the same write reads the winner's row instead of failing. Reopening deletes the row. This class does NOT decide whether a key is allowed: the service accepts
 * only keys the catalogue defines, before it gets here.
 */
final class StateStore
{
    public const SKIPPED = 'skipped';

    public const ACKNOWLEDGED = 'acknowledged';

    public const SEEN = 'seen';

    private const TABLE = 'g2g_onboarding_state';

    /** The key a "journey seen" row uses. */
    public static function journeyKey(string $module): string
    {
        return 'journey:' . $module;
    }

    /**
     * Every state row of these people (user id 0 is the organisation itself): user id => step key => row. One query.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<string, object>>
     */
    public function load(int $tenant, array $userIds): array
    {
        if ($tenant <= 0 || $userIds === []) {
            return [];
        }

        $out = [];

        foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereIn('user_id', array_values(array_unique($userIds)))->get() as $row) {
            $out[(int) $row->user_id][(string) $row->step_key] = $row;
        }

        return $out;
    }

    /** @return object|null the row now stored (created or changed) */
    public function put(int $tenant, int $userId, string $stepKey, string $status, ?string $note, int $actorId): ?object
    {
        $now = now();

        $existing = $this->find($tenant, $userId, $stepKey);

        if ($existing === null) {
            try {
                DB::table(self::TABLE)->insert([
                    'sub_institute_id' => $tenant, 'user_id' => $userId, 'step_key' => $stepKey, 'status' => $status,
                    'note' => $note, 'actor_id' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                ]);

                return $this->find($tenant, $userId, $stepKey);
            } catch (QueryException $e) {
                // The same write won a race: its row is the answer. Anything else is a real failure.
                $existing = $this->find($tenant, $userId, $stepKey);

                if ($existing === null) {
                    throw $e;
                }
            }
        }

        if ($existing->status !== $status || $existing->note !== $note) {
            DB::table(self::TABLE)->where('id', $existing->id)->where('sub_institute_id', $tenant)
                ->update(['status' => $status, 'note' => $note, 'actor_id' => $actorId, 'updated_at' => $now]);
        }

        return $this->find($tenant, $userId, $stepKey);
    }

    /** Delete a state (reopen). @return object|null the row that was removed, null when there was none */
    public function remove(int $tenant, int $userId, string $stepKey): ?object
    {
        $existing = $this->find($tenant, $userId, $stepKey);

        if ($existing === null) {
            return null;
        }

        DB::table(self::TABLE)->where('id', $existing->id)->where('sub_institute_id', $tenant)->delete();

        return $existing;
    }

    /**
     * Mark journeys as opened by this person. Idempotent: a journey already marked keeps its first row.
     *
     * @param  list<string>  $modules
     */
    public function markSeen(int $tenant, int $userId, array $modules): void
    {
        $now = now();

        foreach (array_values(array_unique($modules)) as $module) {
            $key = self::journeyKey($module);

            if ($this->find($tenant, $userId, $key) !== null) {
                continue;
            }

            try {
                DB::table(self::TABLE)->insert([
                    'sub_institute_id' => $tenant, 'user_id' => $userId, 'step_key' => $key, 'status' => self::SEEN,
                    'note' => null, 'actor_id' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (QueryException $e) {
                if ($this->find($tenant, $userId, $key) === null) {
                    throw $e;
                }
            }
        }
    }

    public function find(int $tenant, int $userId, string $stepKey): ?object
    {
        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('step_key', $stepKey)
            ->first();
    }
}
