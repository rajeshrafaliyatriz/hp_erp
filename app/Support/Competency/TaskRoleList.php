<?php

namespace App\Support\Competency;

/**
 * The role list on the Task Competencies tab: THIS ORGANISATION'S roles first, then the rest of the catalogue (QF6, 5 Dec 2026). Pure - no database.
 *
 * WHY. The tab's role list is the GLOBAL task catalogue (`s_jobrole_task`: 2,761 role names from every industry, no tenant column), shown A-Z and cut to the first 200
 * until you type. Measured in the browser on 5 Dec (dev, tenant 6): nothing typed -> 200 roles starting "1st Assistant Cameraman", "2D Artist", "2nd / 3rd / 4th Officer";
 * "Full Stack Developer" is number 999 and was not among them, so an administrator concluded it was missing (owner point 16).
 *
 * THE RULE. A catalogue role is "mine" when its name equals (ignoring case and surrounding spaces) the name of one of the organisation's own job roles
 * (`s_user_jobrole`, not deleted). Mine come first, A-Z; every other catalogue role follows, A-Z. Nothing is removed and nothing is added: the list is the same set of
 * roles in a more useful order, each now carrying a `mine` flag the screen can show.
 */
final class TaskRoleList
{
    /**
     * @param  list<array{jobrole: string, task_count: int}>  $catalogue
     * @param  list<string>  $ownRoleNames  names of the organisation's own job roles
     * @return list<array{jobrole: string, task_count: int, mine: bool}>
     */
    public static function order(array $catalogue, array $ownRoleNames): array
    {
        $own = [];
        foreach ($ownRoleNames as $name) {
            $key = self::key($name);
            if ($key !== '') {
                $own[$key] = true;
            }
        }

        $mine = [];
        $rest = [];
        foreach ($catalogue as $row) {
            $entry = ['jobrole' => (string) $row['jobrole'], 'task_count' => (int) $row['task_count'], 'mine' => isset($own[self::key($row['jobrole'])])];
            if ($entry['mine']) {
                $mine[] = $entry;
            } else {
                $rest[] = $entry;
            }
        }

        $byName = fn (array $a, array $b) => strcasecmp($a['jobrole'], $b['jobrole']);
        usort($mine, $byName);
        usort($rest, $byName);

        return array_merge($mine, $rest);
    }

    private static function key(mixed $name): string
    {
        return mb_strtolower(trim((string) $name));
    }
}
