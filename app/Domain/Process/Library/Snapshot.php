<?php

namespace App\Domain\Process\Library;

use Illuminate\Support\Facades\DB;

/**
 * What a published version holds, and how it is read back (Docs/platform-services/process-builder/CONTRACT.md section 3).
 *
 * THE SHAPE IS THE OLD `DepartmentProcessController::publish()`'S, EXACTLY: `{name, category, description, steps, edges}`, where `steps` and `edges` are the stored rows as the
 * database returns them (every column, `config` and `condition` still as their JSON text). The run engine, the old monitor view and the old restore all read this and nothing
 * else, and a run keeps executing the snapshot it started from for as long as it lives, so a version written here must be walkable by code that was written before this class
 * existed. A parity test starts and walks a process published through the new API with the OLD department run routes.
 *
 * Nothing is added to it and nothing is renamed. What is NOT in it (the place a process belongs to, who may start it) is the process row's business; a run copies what it needs
 * from the row when it starts.
 */
final class Snapshot
{
    /**
     * The JSON a version row stores, from the process row and its current steps and connections, read here, in order of creation (what the old code got from `->get()`).
     *
     * @return array{0: string, 1: int, 2: int}  the JSON, the number of steps, the number of connections
     */
    public static function encode(object $process): array
    {
        $steps = DB::table('department_process_steps')->where('process_id', $process->id)->orderBy('id')->get();
        $edges = DB::table('department_process_edges')->where('process_id', $process->id)->orderBy('id')->get();

        return [
            (string) json_encode([
                'name' => $process->name,
                'category' => $process->category,
                'description' => $process->description,
                'steps' => $steps,
                'edges' => $edges,
            ]),
            $steps->count(),
            $edges->count(),
        ];
    }

    /**
     * A version's snapshot as plain arrays, with `config` and `condition` decoded. A snapshot that cannot be read comes back empty, never as an error: an old version is
     * history, and a damaged one must not stop the page that lists the others.
     *
     * @return array{name: ?string, category: ?string, description: ?string, steps: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    public static function decode(?string $json): array
    {
        $data = json_decode((string) $json, true);
        $data = is_array($data) ? $data : [];

        $steps = [];
        foreach ((array) ($data['steps'] ?? []) as $step) {
            $step = (array) $step;
            $step['config'] = self::json($step['config'] ?? null);
            $steps[] = $step;
        }
        $edges = [];
        foreach ((array) ($data['edges'] ?? []) as $edge) {
            $edge = (array) $edge;
            $edge['condition'] = self::json($edge['condition'] ?? null);
            $edges[] = $edge;
        }

        return ['name' => $data['name'] ?? null, 'category' => $data['category'] ?? null, 'description' => $data['description'] ?? null, 'steps' => $steps, 'edges' => $edges];
    }

    /** @return array<string, mixed>|null */
    public static function json(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }
}
