p = "C:/Users/MILAN/Downloads/hp_erp/app/Domain/Process/Legacy/LegacyMigrator.php"
raw = open(p, "rb").read()
crlf = b"\r\n" in raw
s = raw.decode("utf-8").replace("\r\n", "\n")

# 1. apply(): remember what this call wrote, name an ignored insert, and read everything back before the transaction ends
a = """            $done = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'task_links' => 0, 'already_there' => 0];

            foreach ($plan['processes'] as $p) {
                if ($p['exists'] || DB::table('department_processes')->insertOrIgnore([$p['process']]) === 0) {
                    $done['already_there']++;

                    continue;
                }
"""
b = """            $done = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'task_links' => 0, 'already_there' => 0];
            $created = [];
            $ignored = [];

            foreach ($plan['processes'] as $p) {
                if ($p['exists'] || DB::table('department_processes')->insertOrIgnore([$p['process']]) === 0) {
                    $done['already_there']++;
                    // "Already there" is only true if it IS there: an INSERT IGNORE that a server skipped for any other reason must not pass for it.
                    if (! $p['exists'] && ! DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $p['legacy_ref'])->exists()) {
                        $ignored[] = $p['legacy_ref'] . ': the insert was skipped and the process is not there';
                    }

                    continue;
                }
                $created[] = $p;
"""
assert s.count(a) == 1, "apply head"
s = s.replace(a, b)

a = """            $done['task_links'] += $this->linkNative($tenant, $plan['s2_links']);

            return $done;
        });
    }
"""
b = """            $done['task_links'] += $this->linkNative($tenant, $plan['s2_links']);

            // The plan says what SHOULD be there; read back what IS, inside the same transaction, so a difference undoes the whole organisation instead of leaving a quiet gap.
            $read = $this->readBack($tenant, $created, $plan['s2_links']);
            $differences = array_merge($ignored, $read['differences']);
            if ($differences !== []) {
                throw new \\RuntimeException('Read-back found ' . count($differences) . ' difference(s) between the plan and what was written: ' . implode(' | ', array_slice($differences, 0, 5)));
            }

            return $done + ['read_back_processes' => $read['counts']['processes'], 'read_back_steps' => $read['counts']['steps'], 'read_back_edges' => $read['counts']['edges'],
                'read_back_versions' => $read['counts']['versions'], 'read_back_runs' => $read['counts']['runs'], 'read_back_run_steps' => $read['counts']['run_steps'],
                'read_back_task_links' => $read['counts']['task_links'], 'read_back_differences' => 0];
        });
    }

    /**
     * Read what `apply()` wrote for these processes back from the database and compare it, field by field, with the plan. Counts alone would not do: on a non-strict server a value
     * can be cut or a row skipped with a warning, and the plan's own numbers would still add up.
     *
     * @param  list<array<string, mixed>>  $created  the plan entries this call wrote
     * @param  list<array<string, mixed>>  $nativeLinks  the links of native runs the plan wanted
     * @return array{counts: array<string, int>, differences: list<string>}
     */
    private function readBack(int $tenant, array $created, array $nativeLinks): array
    {
        $counts = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'task_links' => 0];
        $differences = [];
        $same = fn (mixed $a, mixed $b): bool => (string) $a === (string) $b;
        $linked = fn (int $taskId, int $stepId): bool => Schema::hasTable('task_links')
            && DB::table('task_links')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->where('source_type', self::SOURCE_TYPE)->where('source_id', $stepId)->exists();

        foreach ($created as $p) {
            $ref = (string) $p['legacy_ref'];
            $row = DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $ref)->first();
            if ($row === null) {
                $differences[] = "{$ref}: the process row is not there";

                continue;
            }
            $counts['processes']++;
            foreach (['name', 'status', 'current_version', 'scope_type', 'module_key', 'submodule_key', 'department_id', 'start_policy', 'is_template', 'created_by'] as $column) {
                if (! $same($row->{$column} ?? null, $p['process'][$column] ?? null)) {
                    $differences[] = "{$ref}: {$column} was written as '" . ($row->{$column} ?? '') . "', the plan said '" . ($p['process'][$column] ?? '') . "'";
                }
            }
            $id = (int) $row->id;

            $steps = DB::table('department_process_steps')->where('process_id', $id)->where('sub_institute_id', $tenant)->get()->keyBy('node_key');
            if ($steps->count() !== count($p['steps'])) {
                $differences[] = "{$ref}: " . $steps->count() . ' steps were written, the plan said ' . count($p['steps']);
            }
            foreach ($p['steps'] as $step) {
                $got = $steps->get($step['node_key']);
                if ($got === null) {
                    $differences[] = "{$ref}: step {$step['node_key']} is not there";

                    continue;
                }
                $counts['steps']++;
                foreach (['step_type', 'title', 'assignee_type', 'assignee_value'] as $column) {
                    if (! $same($got->{$column}, $step[$column])) {
                        $differences[] = "{$ref}: step {$step['node_key']} {$column} was written as '" . $got->{$column} . "', the plan said '" . $step[$column] . "'";
                    }
                }
            }

            $edges = DB::table('department_process_edges')->where('process_id', $id)->where('sub_institute_id', $tenant)->get()
                ->map(fn ($e) => $e->source_node_key . '>' . $e->target_node_key . '|' . ($e->label ?? ''))->sort()->values()->all();
            $planned = array_map(fn (array $e) => $e['source_node_key'] . '>' . $e['target_node_key'] . '|' . ($e['label'] ?? ''), $p['edges']);
            sort($planned);
            if ($edges !== $planned) {
                $differences[] = "{$ref}: the connections written (" . count($edges) . ') are not the connections planned (' . count($planned) . ')';
            } else {
                $counts['edges'] += count($edges);
            }

            $versions = DB::table('department_process_versions')->where('process_id', $id)->where('sub_institute_id', $tenant)->get();
            if ($p['version']) {
                $snapshot = $versions->count() === 1 ? json_decode((string) $versions[0]->snapshot, true) : null;
                if (! is_array($snapshot) || (int) $versions[0]->version_number !== 1 || count((array) ($snapshot['steps'] ?? [])) !== count($p['steps']) || count((array) ($snapshot['edges'] ?? [])) !== count($p['edges'])) {
                    $differences[] = "{$ref}: version 1 is not what the plan said (one readable snapshot with " . count($p['steps']) . ' steps and ' . count($p['edges']) . ' connections)';
                } else {
                    $counts['versions']++;
                }
            } elseif ($versions->isNotEmpty()) {
                $differences[] = "{$ref}: a version was written for a process the plan did not publish";
            }

            $run = DB::table('department_process_runs')->where('process_id', $id)->where('sub_institute_id', $tenant)->first();
            if ($p['run'] === null) {
                if ($run !== null) {
                    $differences[] = "{$ref}: a run was written that the plan did not have";
                }

                continue;
            }
            if ($run === null || ! $same($run->status, $p['run']['row']['status']) || ! $same($run->legacy_ref, $p['run']['row']['legacy_ref'])) {
                $differences[] = "{$ref}: the run is not there, or is not what the plan said";

                continue;
            }
            $counts['runs']++;
            $runSteps = DB::table('department_process_run_steps')->where('run_id', $run->id)->where('sub_institute_id', $tenant)->get()->keyBy('step_node_key');
            if ($runSteps->count() !== count($p['run']['steps'])) {
                $differences[] = "{$ref}: " . $runSteps->count() . ' run steps were written, the plan said ' . count($p['run']['steps']);
            }
            foreach ($p['run']['steps'] as $rs) {
                $got = $runSteps->get($rs['node_key']);
                if ($got === null) {
                    $differences[] = "{$ref}: run step {$rs['node_key']} is not there";

                    continue;
                }
                $counts['run_steps']++;
                foreach (['status', 'task_id', 'assignee_user_id'] as $column) {
                    if (! $same($got->{$column}, $rs[$column])) {
                        $differences[] = "{$ref}: run step {$rs['node_key']} {$column} was written as '" . $got->{$column} . "', the plan said '" . $rs[$column] . "'";
                    }
                }
                if (($got->due_at === null) !== ($rs['due_at'] === null)) {
                    $differences[] = "{$ref}: run step {$rs['node_key']} lost or gained a due time";
                }
                if ($rs['link'] && $rs['task_id'] !== null) {
                    $linked((int) $rs['task_id'], (int) $got->id) ? $counts['task_links']++ : $differences[] = "{$ref}: the task {$rs['task_id']} is not linked to its step";
                }
            }
        }

        foreach ($nativeLinks as $l) {
            $linked((int) $l['task_id'], (int) $l['run_step_id']) ? $counts['task_links']++ : $differences[] = 'native run step ' . $l['run_step_id'] . ': its task ' . $l['task_id'] . ' is not linked';
        }

        return ['counts' => $counts, 'differences' => $differences];
    }
"""
assert s.count(a) == 1, "apply tail"
s = s.replace(a, b)
if crlf:
    s = s.replace("\n", "\r\n")
open(p, "wb").write(s.encode("utf-8"))
print("ok", "crlf" if crlf else "lf")
