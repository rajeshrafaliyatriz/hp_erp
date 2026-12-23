<?php

namespace App\Domain\AI\ModuleAutomation;

/**
 * One generated automation can serve SEVERAL requirements ("jobs") of the same module, so a new requirement never needs a new agent set.
 *
 * A job is a complete blueprint of its own (agents, tables, operations, output target, instruction) plus `job_id` / `job_title`. The
 * automation's blueprint mirrors its first job at the top level (so everything that reads a single blueprint keeps working) and adds
 * `jobs` with every job. Adding a job never changes an existing job: it is appended unchanged, and each run executes exactly one job,
 * through the same shared agents and tools.
 */
final class AutomationJobs
{
    /** @param array<string, mixed> $bp @return array<int, array<string, mixed>> every job as a full blueprint */
    public static function jobsOf(array $bp): array
    {
        if (is_array($bp['jobs'] ?? null) && $bp['jobs'] !== []) {
            return array_values($bp['jobs']);
        }
        $single = $bp;
        unset($single['jobs']);

        return [$single + ['job_id' => 'job1', 'job_title' => self::title((string) ($bp['instruction'] ?? ''))] ];
    }

    /** The blueprint a run executes: the chosen job (the first when none is named), carrying the automation's module and proposal id. */
    public static function resolve(array $bp, ?string $jobId): ?array
    {
        $jobs = self::jobsOf($bp);
        $job = $jobs[0];
        if ($jobId !== null && $jobId !== '') {
            $job = null;
            foreach ($jobs as $j) {
                if (($j['job_id'] ?? null) === $jobId) {
                    $job = $j;
                }
            }
            if ($job === null) {
                return null;
            }
        }

        return $job + ['module' => $bp['module'] ?? null, 'proposal' => $bp['proposal'] ?? ($job['proposal'] ?? null)];
    }

    /** @param array<string, mixed> $existing @param array<string, mixed> $newJob @return array<string, mixed> the automation with the new job appended */
    public static function add(array $existing, array $newJob): array
    {
        $jobs = self::jobsOf($existing);
        $n = 0;
        foreach ($jobs as $j) {
            $n = max($n, (int) preg_replace('/\D/', '', (string) ($j['job_id'] ?? 'job0')));
        }
        $newJob['job_id'] = 'job' . ($n + 1);
        $newJob['job_title'] ??= self::title((string) ($newJob['instruction'] ?? ''));
        $jobs[] = $newJob;

        return self::assemble($existing, $jobs);
    }

    /** @return array<string, mixed> the automation with one job replaced (every other job is kept exactly as it was) */
    public static function replace(array $existing, string $jobId, array $newJob): array
    {
        $jobs = self::jobsOf($existing);
        $found = false;
        foreach ($jobs as $i => $j) {
            if (($j['job_id'] ?? null) === $jobId) {
                $jobs[$i] = ['job_id' => $jobId, 'job_title' => self::title((string) ($newJob['instruction'] ?? ''))] + $newJob;
                $found = true;
            }
        }
        if (! $found) {
            throw new \RuntimeException('That requirement is not part of this automation.');
        }

        return self::assemble($existing, $jobs);
    }

    /** @param array<int, array<string, mixed>> $jobs @return array<string, mixed> */
    private static function assemble(array $existing, array $jobs): array
    {
        $top = $jobs[0];
        $longest = $top['agents'];
        $tables = [];
        foreach ($jobs as $j) {
            if (count((array) $j['agents']) > count((array) $longest)) {
                $longest = $j['agents'];
            }
            foreach ((array) ($j['tables'] ?? []) as $t) {
                $tables[$t['name']] = $t;
            }
        }
        // Registry rows are the shared agents: the longest chain covers every job's stages (their keys are the same by role).
        $top['agents'] = $longest;
        $top['tables'] = array_values($tables);
        $top['jobs'] = $jobs;
        foreach (['proposal', 'status'] as $keep) {
            if (isset($existing[$keep])) {
                $top[$keep] = $existing[$keep];
            }
        }

        return $top;
    }

    /**
     * Does an automation of this module already do the requirement? Decided on the validated operations (tables, conditions, change),
     * not on words: `covered` = an identical job exists, `extend` = the module has an automation that does something else, `new` = none.
     *
     * @param  array<string, mixed>|null  $existingBp  the module's active/paused automation, if any
     * @param  array<string, mixed>|null  $newOps  the validated operations of the new requirement (null = generic report)
     * @return array<string, mixed>
     */
    public static function match(?array $existingBp, ?array $newOps, string $instruction): array
    {
        if ($existingBp === null) {
            return ['kind' => 'new'];
        }
        $sig = self::signature($newOps, $instruction);
        $list = [];
        foreach (self::jobsOf($existingBp) as $j) {
            $row = ['id' => $j['job_id'] ?? 'job1', 'title' => $j['job_title'] ?? self::title((string) ($j['instruction'] ?? '')), 'instruction' => (string) ($j['instruction'] ?? '')];
            if (self::signature(is_array($j['operations'] ?? null) ? $j['operations'] : null, (string) ($j['instruction'] ?? '')) === $sig) {
                return ['kind' => 'covered', 'job' => $row];
            }
            $list[] = $row;
        }
        $mine = $newOps === null ? [] : array_map(static fn ($s) => (string) $s['table'], (array) $newOps['sources']);
        $theirs = [];
        foreach (self::jobsOf($existingBp) as $j) {
            foreach ((array) ($j['agents'][0]['reads'] ?? []) as $t) {   // what the job's reader reads, whether or not it has precise operations
                $theirs[] = (string) $t;
            }
        }

        return ['kind' => 'extend', 'jobs' => $list, 'shared_tables' => array_values(array_intersect($mine, $theirs))];
    }

    /** What the requirement DOES, independent of wording and of how the result is displayed. */
    private static function signature(?array $ops, string $instruction): string
    {
        if ($ops === null) {
            $t = BlueprintPlanner::tokens($instruction);
            sort($t);

            return 'generic:' . implode(' ', $t);
        }
        $sources = [];
        foreach ((array) $ops['sources'] as $s) {
            $where = array_map(static fn ($c) => [(string) $c['column'], (string) $c['op'], $c['value'] ?? null, $c['other'] ?? null], (array) $s['where']);
            usort($where, static fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            $sources[(string) $s['table']] = $where;
        }
        ksort($sources);
        $action = $ops['action'] ?? null;
        if (is_array($action)) {
            ksort($action);
            foreach (['set', 'map'] as $k) {
                if (isset($action[$k]) && is_array($action[$k])) {
                    ksort($action[$k]);
                }
            }
            if (isset($action['unique_by'])) {
                sort($action['unique_by']);
            }
        }

        return 'ops:' . sha1(json_encode([$sources, $action]));
    }

    public static function title(string $instruction): string
    {
        $t = trim(preg_replace('/\s+/', ' ', $instruction) ?? '');

        return mb_strlen($t) > 70 ? rtrim(mb_substr($t, 0, 67)) . '...' : $t;
    }
}
