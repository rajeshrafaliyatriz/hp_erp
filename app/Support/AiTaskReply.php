<?php

namespace App\Support;

/**
 * What a model's reply may become: DATA, read as JSON and checked field by field. Never code.
 *
 * `AJAXController::AIassignTask` used to run the reply through `eval()` as a PHP array. The reply is built from task and skill titles that people of an organisation can edit, so a
 * title that talks to the model was a way to run code on the server (S1, 30 Dec 2026). This class is the whole of what the reply is allowed to be: four task types, each a short
 * list of `{task, skills[]}`, with a cap on how many and how long. Anything else is dropped, and a reply that is not JSON is an empty answer.
 */
final class AiTaskReply
{
    public const TYPES = ['Daily Task', 'Weekly Task', 'Monthly Task', 'Yearly Task'];

    public const MAX_TASKS = 100;

    public const MAX_TASK_CHARS = 255;

    public const MAX_SKILLS = 10;

    public const MAX_SKILL_CHARS = 100;

    /**
     * @return array<string, list<array{task: string, skills: list<string>}>> the type (as written in TYPES) => its tasks; empty when the reply is not usable
     */
    public static function parse(string $reply): array
    {
        $clean = trim($reply);
        // a fenced block (```json ... ```) is how models often wrap JSON
        $clean = preg_replace('/^```[A-Za-z]*\s*|\s*```$/', '', $clean) ?? '';
        $data = json_decode(trim($clean), true, 6);
        if (! \is_array($data)) {
            return [];
        }

        $byLower = [];
        foreach (self::TYPES as $type) {
            $byLower[mb_strtolower($type)] = $type;
        }

        $out = [];
        $count = 0;
        foreach ($data as $type => $items) {
            $key = mb_strtolower(trim((string) $type));
            if (! isset($byLower[$key]) || ! \is_array($items) || ! array_is_list($items)) {
                continue;
            }
            foreach ($items as $item) {
                if ($count >= self::MAX_TASKS) {
                    break 2;
                }
                if (! \is_array($item) || ! \is_string($item['task'] ?? null)) {
                    continue;
                }
                $task = self::text($item['task'], self::MAX_TASK_CHARS);
                if ($task === '') {
                    continue;
                }
                $skills = [];
                if (\is_array($item['skills'] ?? null)) {
                    foreach (array_slice(array_values($item['skills']), 0, self::MAX_SKILLS) as $skill) {
                        $skill = \is_string($skill) ? self::text($skill, self::MAX_SKILL_CHARS) : '';
                        if ($skill !== '') {
                            $skills[] = $skill;
                        }
                    }
                }
                $out[$byLower[$key]][] = ['task' => $task, 'skills' => $skills];
                $count++;
            }
        }

        return $out;
    }

    /** One line of plain words: no tags, runs of spaces made one, cut to the limit. */
    private static function text(string $value, int $max): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));

        return mb_substr($value, 0, $max);
    }
}
