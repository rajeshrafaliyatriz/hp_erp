<?php

namespace App\Domain\Process\Library;

use Illuminate\Support\Facades\DB;

/**
 * People's names, for the words on a screen ("Waiting on Ann Assignee"), read for a whole list with one query. Only people of the organisation are ever named: an id that
 * belongs to somebody else's organisation (or to nobody) simply has no name here.
 */
final class PersonNames
{
    /**
     * @param  iterable<int|string|null>  $ids
     * @return array<int, string>  user id => full name (first, middle, last; the user name when there is none)
     */
    public static function for(int $tenant, iterable $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            if ($id !== null && (int) $id > 0) {
                $wanted[(int) $id] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $names = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', array_keys($wanted))->get(['id', 'first_name', 'middle_name', 'last_name', 'user_name']) as $user) {
            $full = trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([$user->first_name, $user->middle_name, $user->last_name], fn ($part) => $part !== null && trim((string) $part) !== ''))) ?? '');
            $names[(int) $user->id] = $full !== '' ? $full : (string) $user->user_name;
        }

        return $names;
    }
}
