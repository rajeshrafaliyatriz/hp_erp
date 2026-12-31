<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * The one way to "run an ESO". The My Tasks drawer, the job role agent and the engine agents all come through here, so a
 * procedure means the same thing wherever it is followed. The rules live in EsoTaskAgent.
 */
class EsoRunService
{
    private const LISTS = ['steps', 'inputs', 'outputs', 'required_controls', 'prohibited_actions', 'escalation_triggers'];

    public function __construct(private readonly EsoTaskAgent $agent = new EsoTaskAgent())
    {
    }

    /** The procedure of a job role duty, the Published one first, with the duty's execution mode and risk. */
    public function forDuty(int $inst, int $dutyId): ?array
    {
        $row = DB::table('eso')->where('sub_institute_id', $inst)->where('user_jobrole_task_id', $dutyId)->whereNull('deleted_at')
            ->orderByRaw("FIELD(status,'Published','Reviewed','Draft','Retired')")->first();

        return $row === null ? null : $this->decoded($inst, (array) $row);
    }

    public function get(int $inst, int $esoId): ?array
    {
        $row = DB::table('eso')->where('sub_institute_id', $inst)->where('id', $esoId)->whereNull('deleted_at')->first();

        return $row === null ? null : $this->decoded($inst, (array) $row);
    }

    /** @return list<array{id:int,title:string,task:string,jobrole:string,mode:?string}> the procedures an agent may follow */
    public function published(int $inst): array
    {
        return DB::table('eso as e')->leftJoin('s_user_jobrole_task as t', 't.id', '=', 'e.user_jobrole_task_id')
            ->where('e.sub_institute_id', $inst)->where('e.status', 'Published')->whereNull('e.deleted_at')->orderBy('e.title')->limit(100)
            ->get(['e.id', 'e.title', 'e.execution_mode', 't.task', 't.jobrole'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'title' => (string) $r->title, 'task' => (string) $r->task, 'jobrole' => (string) $r->jobrole, 'mode' => $r->execution_mode])
            ->all();
    }

    /**
     * The procedure a written requirement is about: only when it names the duty or the procedure title word for word.
     * Guessing would put the wrong procedure on somebody's work.
     */
    public function match(int $inst, string $requirement): ?array
    {
        $id = self::named($this->published($inst), $requirement);

        return $id === null ? null : $this->get($inst, $id);
    }

    /** Only what the person asked: the engine adds context before "Request: " and the job role's task list after it. */
    public static function asked(string $requirement): string
    {
        $parts = explode("\n\nRequest: ", $requirement);

        return explode("\nThe job role is \"", (string) end($parts))[0];
    }

    /** @param list<array{id:int,title:string,task:string}> $published */
    public static function named(array $published, string $requirement): ?int
    {
        $text = mb_strtolower($requirement);
        $found = [];
        foreach ($published as $p) {
            foreach ([$p['task'], $p['title']] as $name) {
                $name = mb_strtolower(trim($name, " \t\n."));
                if (mb_strlen($name) >= 12 && str_contains($text, $name)) {
                    $found[$p['id']] = true;
                }
            }
        }

        // Two procedures named is as unclear as none.
        return count($found) === 1 ? (int) array_key_first($found) : null;
    }

    /**
     * @param array<string,mixed> $task  id (0 when there is no assigned task), title, description, acceptance
     * @param array<mixed>        $facts
     * @return array<string,mixed>
     */
    public function run(array $eso, array $task, array $facts, string $note, int $inst, int $userId): array
    {
        return $this->agent->run($task, $eso, $eso['mode'], $eso['risk'], $facts, $note, $inst, $userId);
    }

    private function decoded(int $inst, array $eso): array
    {
        foreach (self::LISTS as $field) {
            $eso[$field] = json_decode((string) ($eso[$field] ?? ''), true) ?: [];
        }
        $execution = $eso['user_jobrole_task_id'] ? DB::table('jobrole_task_execution')->where('sub_institute_id', $inst)
            ->where('user_jobrole_task_id', $eso['user_jobrole_task_id'])->first(['execution_mode_target', 'risk_class']) : null;
        $eso['mode'] = $execution->execution_mode_target ?? $eso['execution_mode'] ?? null;
        $eso['risk'] = $execution->risk_class ?? null;

        return $eso;
    }
}
