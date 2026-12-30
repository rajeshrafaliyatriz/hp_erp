<?php

namespace App\Console\Commands;

use App\Services\Competency\CourseLinkAudit;
use App\Services\Platform\SchedulerGuards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repairs the broken links of `course_competency_map` (a course that is gone, deleted or another organisation's; the same for the competency). A DRY RUN unless --apply.
 *
 *   php artisan competency:repair-course-links                                 DRY RUN: every broken link of every organisation, ONE proposal each, a review sheet for a person; only SELECT is sent
 *   php artisan competency:repair-course-links --institute=6                   one organisation only
 *   php artisan competency:repair-course-links --institute=6 --apply           per organisation: a before-image of every row it will touch, then the changes in ONE transaction,
 *                                                                              then "broken after: N (needs a person: M)"
 *   php artisan competency:repair-course-links --rollback=<before-image.json>   what putting that organisation's rows back would do (dry run); add --apply to do it
 *   --out=<directory>                                                          where the review sheet, the summary and the before-images go (default storage/app/course-link-repair)
 *   --confirm-live                                                             required for --apply and --rollback on any database that is not positively the dev host (so the live one, under any name)
 *   A before-image remembers the host and database it was taken on, and --rollback refuses to put its rows anywhere else.
 *
 * WHAT IT DECIDES is CourseLinkAudit's, and nothing here is cleverer than that class: relink to the ONE live course (or competency) of the same organisation with the same title (code),
 * retire a link that can never be healthy, and hand anything with two candidates to a person. Healthy links are never touched.
 *
 * RETIRE = DELETE THE ROW, with the complete row saved first. The table has no status column, and eight readers count ANY row as "this competency has a course", so a marker nobody reads
 * would leave the broken link counting. The before-image is what makes the delete reversible: --rollback puts the row back with its id.
 *
 * IT RECORDS NO EVENT AND SENDS NOTHING. `competency.course_mapped` would enrol and notify the people waiting for a course; a repair of old rows must not do that. It never calls the event recorder, the
 * gap responder, a notifier, the course autopilot or an AI class. (The measurements derived from these links, `lms_course_competency_effectiveness`, are left as they are.)
 *
 * ONE TRANSACTION PER ORGANISATION: one organisation failing is reported and leaves every other organisation's work in place. A second run changes nothing (what was relinked is healthy, what was
 * retired is gone, and a link waiting for a person is never touched).
 */
class CompetencyRepairCourseLinksCommand extends Command
{
    public const FORMAT = 'competency-repair-course-links/1';

    private const TABLE = 'course_competency_map';

    protected $signature = 'competency:repair-course-links
        {--institute= : Only this organisation (default: every organisation that has a broken link)}
        {--apply : Write the changes (default: a dry run that writes nothing to the database)}
        {--rollback= : A before-image written by an earlier --apply: shows what putting its rows back would do; with --apply, does it}
        {--out= : Directory for the review sheet, the summary and the before-images (default storage/app/course-link-repair)}
        {--confirm-live : Needed with --apply or --rollback on any database that is not the dev host (the live one)}';

    protected $description = 'Dry run by default: the broken links between courses and competencies, one proposal each (relink, retire, or a person decides). --apply writes (before-image first); --rollback puts rows back.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rollback = $this->option('rollback');
        $rollback = is_string($rollback) && $rollback !== '' ? $rollback : null;

        // A database that is not POSITIVELY the dev one is never changed by accident: a write needs the extra word. A dry run is always allowed (it sends SELECT only).
        if (($apply || $rollback !== null) && ! $this->onDevHost() && ! $this->option('confirm-live')) {
            $this->error("The database host '" . $this->where()['host'] . "' is not the dev host. --apply and --rollback change any other database only with --confirm-live, and for the live one only when the owner has said go for this exact run. Nothing was changed.");

            return self::FAILURE;
        }

        foreach ([self::TABLE, 'sub_std_map', 'competency'] as $table) {
            if (SchedulerGuards::tableExists($table) !== true) {
                $this->error("The table {$table} is not on this database, so there is nothing to check. Nothing was changed.");

                return self::FAILURE;
            }
        }

        if ($rollback !== null) {
            return $this->rollback($rollback, $apply);
        }

        $institute = $this->option('institute');
        if ($institute !== null && $institute !== '' && (! ctype_digit((string) $institute) || (int) $institute <= 0)) {
            $this->error('--institute must be a whole number above 0 (an organisation id).');

            return self::FAILURE;
        }
        $institute = $institute === null || $institute === '' ? null : (int) $institute;

        $out = $this->outDirectory();
        if (! is_dir($out) && ! @mkdir($out, 0777, true) && ! is_dir($out)) {
            $this->error("Cannot create {$out}; nothing was changed.");

            return self::FAILURE;
        }

        $stamp = date('Ymd-His');
        $connection = (string) config('database.default');
        $plan = $this->plan($institute);

        $this->report($plan, $apply, $connection);
        $reviewPath = "{$out}/review-{$stamp}.md";
        file_put_contents($reviewPath, $this->reviewSheet($plan, $connection));

        $applied = [];
        $failed = [];

        if ($apply) {
            foreach ($plan as $organisation => $decisions) {
                $result = $this->applyOne((int) $organisation, $decisions, $out, $stamp, $connection);
                $applied[$organisation] = $result;
                if ($result['error'] !== null) {
                    $failed[] = (int) $organisation;
                }
            }
        }

        $summary = [
            'format' => self::FORMAT,
            'connection' => $connection,
            'mode' => $apply ? 'apply' : 'dry-run',
            'taken_at' => date('c'),
            'institute' => $institute,
            'institutes' => array_map(fn (array $decisions) => CourseLinkAudit::summarise($decisions), $plan),
            'review_sheet' => basename($reviewPath),
        ];

        if ($apply) {
            // Read again, from the database, what is still broken: only a link that waits for a person should be left.
            $after = $this->plan($institute);
            $broken = 0;
            $waiting = 0;
            foreach ($after as $decisions) {
                $s = CourseLinkAudit::summarise($decisions);
                $broken += $s['broken'];
                $waiting += $s['by_proposal'][CourseLinkAudit::NEEDS_PERSON];
            }
            $summary['applied'] = $applied;
            $summary['broken_after'] = $broken;
            $summary['needs_person_after'] = $waiting;
            $this->info("broken after: {$broken} (needs a person: {$waiting})");
        }

        file_put_contents("{$out}/summary-{$stamp}.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->line("Review sheet: {$reviewPath}");

        if ($failed !== []) {
            $this->error('Organisation(s) ' . implode(', ', $failed) . ' could not be changed and were left exactly as they were. The others were done.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ reading: one decision per link, per organisation

    /**
     * @return array<int, list<array<string, mixed>>> organisation id => its decisions, in id order (organisations in id order)
     */
    private function plan(?int $institute): array
    {
        $query = DB::table(self::TABLE . ' as m')
            ->leftJoin('sub_std_map as s', 's.id', '=', 'm.course_id')
            ->leftJoin('competency as c', 'c.id', '=', 'm.competency_id')
            ->orderBy('m.sub_institute_id')->orderBy('m.id')
            ->select([
                'm.id', 'm.sub_institute_id', 'm.course_id', 'm.competency_id',
                's.id as s_id', 's.sub_institute_id as s_org', 's.deleted_at as s_deleted_at', 's.display_name as s_title',
                'c.id as c_id', 'c.sub_institute_id as c_org', 'c.deleted_at as c_deleted_at', 'c.code as c_code',
            ]);
        if ($institute !== null) {
            $query->where('m.sub_institute_id', $institute);
        }

        $byOrganisation = [];
        foreach ($query->get() as $r) {
            $byOrganisation[(int) $r->sub_institute_id][] = [
                'id' => (int) $r->id,
                'sub_institute_id' => (int) $r->sub_institute_id,
                'course_id' => (int) $r->course_id,
                'competency_id' => (int) $r->competency_id,
                'course' => $r->s_id === null ? null : ['org' => $r->s_org === null ? null : (int) $r->s_org, 'deleted' => $r->s_deleted_at !== null, 'title' => $r->s_title],
                'competency' => $r->c_id === null ? null : ['org' => $r->c_org === null ? null : (int) $r->c_org, 'deleted' => $r->c_deleted_at !== null, 'code' => $r->c_code],
            ];
        }

        // The unique key is (course_id, competency_id) over the WHOLE table, so a pair held by any organisation's row is taken.
        $taken = [];
        foreach (DB::table(self::TABLE)->get(['course_id', 'competency_id']) as $pair) {
            $taken[(int) $pair->course_id . ':' . (int) $pair->competency_id] = true;
        }

        $plan = [];
        foreach ($byOrganisation as $organisation => $links) {
            $anyBroken = false;
            foreach ($links as $link) {
                if (CourseLinkAudit::classify($organisation, $link['course'], $link['competency']) !== [CourseLinkAudit::HEALTHY]) {
                    $anyBroken = true;
                    break;
                }
            }

            // The candidates are looked up only for an organisation that has something to repair.
            $plan[$organisation] = CourseLinkAudit::plan(
                $links,
                $anyBroken ? $this->liveCoursesByTitle($organisation) : [],
                $anyBroken ? $this->liveCompetenciesByCode($organisation) : [],
                $taken
            );
        }

        return $plan;
    }

    /** @return array<string, list<int>> */
    private function liveCoursesByTitle(int $organisation): array
    {
        $index = [];
        foreach (DB::table('sub_std_map')->where('sub_institute_id', $organisation)->whereNull('deleted_at')->get(['id', 'display_name']) as $course) {
            $key = CourseLinkAudit::normalise($course->display_name);
            if ($key !== '') {
                $index[$key][] = (int) $course->id;
            }
        }

        return $index;
    }

    /** @return array<string, list<int>> */
    private function liveCompetenciesByCode(int $organisation): array
    {
        $index = [];
        foreach (DB::table('competency')->where('sub_institute_id', $organisation)->whereNull('deleted_at')->get(['id', 'code']) as $competency) {
            $key = CourseLinkAudit::normalise($competency->code);
            if ($key !== '') {
                $index[$key][] = (int) $competency->id;
            }
        }

        return $index;
    }

    // ------------------------------------------------------------------ the report: a table on the screen, a sheet for a person

    /** @param array<int, list<array<string, mixed>>> $plan */
    private function report(array $plan, bool $apply, string $connection): void
    {
        $this->info(($apply ? 'APPLY' : 'DRY RUN') . " on connection '{$connection}'.");

        if ($plan === []) {
            $asked = $this->option('institute');
            $this->line('There are no course-to-competency links' . (is_string($asked) && $asked !== '' ? " in organisation {$asked}" : '') . '.');

            return;
        }

        $rows = [];
        foreach ($plan as $organisation => $decisions) {
            $s = CourseLinkAudit::summarise($decisions);
            $this->line(sprintf('Organisation %d: %d link(s), %d healthy, %d broken (%s)', $organisation, $s['links'], $s['healthy'], $s['broken'], $this->proposalCounts($s['by_proposal'])));
            foreach ($decisions as $d) {
                if ($d['proposal'] !== null) {
                    $rows[] = [$organisation, $d['id'], $d['course_id'], $d['competency_id'], implode(' + ', $d['classes']), $d['proposal'], $this->target($d)];
                }
            }
        }

        if ($rows !== []) {
            $this->table(['organisation', 'map id', 'course', 'competency', 'what is wrong', 'proposal', 'goes to'], $rows);
        }
    }

    /** "3 retire, 1 relink_course" - only the proposals that occur. */
    private function proposalCounts(array $byProposal): string
    {
        $parts = [];
        foreach ($byProposal as $proposal => $count) {
            if ($count > 0) {
                $parts[] = "{$count} {$proposal}";
            }
        }

        return $parts === [] ? 'nothing to do' : implode(', ', $parts);
    }

    /** Where a relinked link would point, or who must decide. */
    private function target(array $d): string
    {
        return match ($d['proposal']) {
            CourseLinkAudit::RELINK_COURSE, CourseLinkAudit::RELINK_COMPETENCY, CourseLinkAudit::RELINK_BOTH => trim(
                ($d['to_course_id'] !== null ? "course {$d['to_course_id']} " : '') . ($d['to_competency_id'] !== null ? "competency {$d['to_competency_id']}" : '')
            ),
            CourseLinkAudit::NEEDS_PERSON => 'a person: ' . implode(' / ', array_filter([
                $d['candidates']['course'] !== [] ? 'courses ' . implode(', ', $d['candidates']['course']) : null,
                $d['candidates']['competency'] !== [] ? 'competencies ' . implode(', ', $d['candidates']['competency']) : null,
            ])),
            default => '',
        };
    }

    /**
     * The sheet a person who knows the courses reads before anybody says go. The last column is theirs: it is left empty on purpose.
     *
     * @param  array<int, list<array<string, mixed>>>  $plan
     */
    private function reviewSheet(array $plan, string $connection): string
    {
        $cell = fn ($text) => str_replace(['|', "\r", "\n"], ['/', ' ', ' '], (string) $text);

        $lines = [
            '# Course-to-competency links: proposed repairs',
            '',
            "Taken on connection `{$connection}` at " . date('Y-m-d H:i') . '. Nothing in this sheet has been changed: it is a proposal. Healthy links are not listed.',
            '',
            'Words used below:',
            '- **relink_course / relink_competency / relink_both**: the link is kept and pointed at the one live course (or competency) of the same organisation with the same title (code).',
            '- **retire**: the link can never be healthy (the row it pointed at is gone, nothing matches, or the repaired link would already exist). The row is removed and saved first, so it can be put back.',
            '- **needs_person**: two or more candidates. Nothing is changed until a person chooses. Write the choice in the last column.',
            '',
        ];

        $broken = 0;
        foreach ($plan as $organisation => $decisions) {
            $rows = array_values(array_filter($decisions, fn (array $d) => $d['proposal'] !== null));
            if ($rows === []) {
                continue;
            }
            $broken += count($rows);
            $lines[] = "## Organisation {$organisation}";
            $lines[] = '';
            $lines[] = '| Organisation | Map id | Course id | Competency id | What is wrong | Proposal | Why | Your call |';
            $lines[] = '|---|---|---|---|---|---|---|---|';
            foreach ($rows as $d) {
                $proposal = $d['proposal'] . ($this->target($d) !== '' ? ' -> ' . $this->target($d) : '');
                $lines[] = sprintf('| %d | %d | %d | %d | %s | %s | %s |  |', $organisation, $d['id'], $d['course_id'], $d['competency_id'], $cell($d['problem']), $cell($proposal), $cell($d['why']));
            }
            $lines[] = '';
        }

        if ($broken === 0) {
            $lines[] = 'Every link is healthy. There is nothing to repair.';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ writing: one organisation, one transaction

    /**
     * @param  list<array<string, mixed>>  $decisions
     * @return array{institute:int, retired:int, relinked:int, skipped:int, before_image:?string, error:?string}
     */
    private function applyOne(int $organisation, array $decisions, string $out, string $stamp, string $connection): array
    {
        $result = ['institute' => $organisation, 'retired' => 0, 'relinked' => 0, 'skipped' => 0, 'before_image' => null, 'error' => null];

        $changes = array_values(array_filter($decisions, fn (array $d) => in_array($d['proposal'], CourseLinkAudit::CHANGING, true)));
        if ($changes === []) {
            $this->line("Organisation {$organisation}: nothing to change.");

            return $result;
        }

        // The complete row of everything this organisation will touch, read now and saved BEFORE the first change.
        $originals = [];
        foreach (DB::table(self::TABLE)->whereIn('id', array_column($changes, 'id'))->where('sub_institute_id', $organisation)->get() as $row) {
            $originals[(int) $row->id] = (array) $row;
        }

        $entries = [];
        foreach ($changes as $d) {
            if (! isset($originals[$d['id']])) {
                continue; // gone since the plan was read: nothing left to change
            }
            $entries[] = [
                'action' => $d['proposal'],
                'row' => $originals[$d['id']],
                'to' => $d['proposal'] === CourseLinkAudit::RETIRE ? null : [
                    'course_id' => $d['to_course_id'] ?? (int) $originals[$d['id']]['course_id'],
                    'competency_id' => $d['to_competency_id'] ?? (int) $originals[$d['id']]['competency_id'],
                ],
                'why' => $d['why'],
            ];
        }

        $path = "{$out}/before-image-org{$organisation}-{$stamp}.json";
        $image = ['format' => self::FORMAT, 'connection' => $connection, 'where' => $this->where(), 'institute' => $organisation, 'taken_at' => date('c'), 'rows' => $entries];
        if (file_put_contents($path, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
            $result['error'] = "the before-image {$path} could not be written";
            $this->error("Organisation {$organisation}: {$result['error']}. Nothing was changed.");

            return $result;
        }
        $result['before_image'] = basename($path);

        try {
            DB::transaction(function () use ($entries, &$result) {
                $now = now();
                foreach ($entries as $entry) {
                    // Each statement names the row as it was read, so a link somebody changed in the meantime is left alone (and counted) rather than overwritten.
                    $row = $entry['row'];
                    $as = DB::table(self::TABLE)->where('id', (int) $row['id'])->where('course_id', (int) $row['course_id'])->where('competency_id', (int) $row['competency_id']);

                    if ($entry['action'] === CourseLinkAudit::RETIRE) {
                        $result[$as->delete() > 0 ? 'retired' : 'skipped']++;
                    } else {
                        $result[$as->update(['course_id' => $entry['to']['course_id'], 'competency_id' => $entry['to']['competency_id'], 'updated_at' => $now]) > 0 ? 'relinked' : 'skipped']++;
                    }
                }
            });
        } catch (\Throwable $e) {
            $result['retired'] = $result['relinked'] = $result['skipped'] = 0;
            $result['error'] = $e->getMessage();
            // Nothing was changed, so an image of changes that did not happen would only confuse a later rollback.
            @unlink($path);
            $result['before_image'] = null;
            $this->error("Organisation {$organisation} failed and was left exactly as it was: {$e->getMessage()}");

            return $result;
        }

        $this->info("Organisation {$organisation}: {$result['relinked']} relinked, {$result['retired']} retired, {$result['skipped']} skipped (changed meanwhile). Before-image: {$path}");

        return $result;
    }

    // ------------------------------------------------------------------ putting the rows back

    private function rollback(string $path, bool $apply): int
    {
        if (! is_file($path)) {
            $this->error("No such before-image: {$path}");

            return self::FAILURE;
        }
        $image = json_decode((string) file_get_contents($path), true);
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ! is_array($image['rows'] ?? null)) {
            $this->error('This is not a before-image of this command.');

            return self::FAILURE;
        }

        // A before-image holds the ids of ONE database: replayed on another it would put rows there that never existed (review of 30 Dec 2026). Not even a dry run pretends otherwise.
        $took = is_array($image['where'] ?? null) ? $image['where'] : null;
        $here = $this->where();
        if ($took === null || (string) ($took['host'] ?? '') !== $here['host'] || (string) ($took['database'] ?? '') !== $here['database']) {
            $this->error('This before-image was taken on ' . ($took === null ? 'a database it does not name' : (string) ($took['host'] ?? '') . ' / ' . (string) ($took['database'] ?? '')) . ", and this is {$here['host']} / {$here['database']}. Its ids belong to that database only: run the rollback there. Nothing was changed.");

            return self::FAILURE;
        }

        $organisation = (int) ($image['institute'] ?? 0);
        $steps = [];
        foreach ($image['rows'] as $entry) {
            $steps[] = $this->rollbackStep($entry) + ['entry' => $entry];
        }

        $this->info(($apply ? 'ROLLBACK' : 'DRY RUN of the rollback') . " of organisation {$organisation}.");
        $this->table(['map id', 'was', 'restore to', 'result'], array_map(fn (array $s) => [
            (int) $s['entry']['row']['id'], $s['entry']['action'], "course {$s['entry']['row']['course_id']} / competency {$s['entry']['row']['competency_id']}", $s['restore'] ? 'will be put back' : 'skipped: ' . $s['why'],
        ], $steps));

        $restorable = array_values(array_filter($steps, fn (array $s) => $s['restore']));
        if (! $apply) {
            $this->line(count($restorable) . ' row(s) would be put back, ' . (count($steps) - count($restorable)) . ' skipped. Add --apply to do it.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($restorable) {
                foreach ($restorable as $step) {
                    $row = $step['entry']['row'];
                    if ($step['entry']['action'] === CourseLinkAudit::RETIRE) {
                        DB::table(self::TABLE)->insert($row);
                    } else {
                        DB::table(self::TABLE)->where('id', (int) $row['id'])->update([
                            'course_id' => (int) $row['course_id'], 'competency_id' => (int) $row['competency_id'], 'updated_at' => $row['updated_at'] ?? null,
                        ]);
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error("The rollback failed and changed nothing: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info('Restored ' . count($restorable) . ' row(s), skipped ' . (count($steps) - count($restorable)) . '.');

        return self::SUCCESS;
    }

    /**
     * Can this entry of a before-image be put back now? A retired row comes back unless its id or its pair is taken again; a relinked row goes back only while it still holds the ids the repair gave it.
     *
     * @return array{restore:bool, why:string}
     */
    private function rollbackStep(array $entry): array
    {
        $row = $entry['row'];
        $id = (int) $row['id'];

        if ($entry['action'] === CourseLinkAudit::RETIRE) {
            if (DB::table(self::TABLE)->where('id', $id)->exists()) {
                return ['restore' => false, 'why' => 'a link with this id exists already'];
            }
            if (DB::table(self::TABLE)->where('course_id', (int) $row['course_id'])->where('competency_id', (int) $row['competency_id'])->exists()) {
                return ['restore' => false, 'why' => 'the course and the competency are linked again'];
            }

            return ['restore' => true, 'why' => ''];
        }

        $now = DB::table(self::TABLE)->where('id', $id)->first();
        if ($now === null) {
            return ['restore' => false, 'why' => 'the link is gone'];
        }
        if ((int) $now->course_id !== (int) $entry['to']['course_id'] || (int) $now->competency_id !== (int) $entry['to']['competency_id']) {
            return ['restore' => false, 'why' => 'the link no longer holds the ids the repair gave it'];
        }
        if (DB::table(self::TABLE)->where('course_id', (int) $row['course_id'])->where('competency_id', (int) $row['competency_id'])->where('id', '<>', $id)->exists()) {
            return ['restore' => false, 'why' => 'the original course and competency are linked again by another row'];
        }

        return ['restore' => true, 'why' => ''];
    }

    // ------------------------------------------------------------------ small helpers

    /**
     * Is the default connection POSITIVELY the dev database (or the in-memory test one)? The same rule as the neighbouring data commands (capability:grant-folder-rights, the industry pack
     * commands): only the dev host is known to be safe, so every other host, the live one under any name (an alias, localhost, a server whose DB3_HOST is not set) needs --confirm-live.
     * The first version of this guard fired only when the host EQUALLED the `live` connection's, so it let a write through whenever that setting was missing (found by the independent review, 30 Dec 2026).
     */
    private function onDevHost(): bool
    {
        $config = (array) config('database.connections.' . config('database.default'), []);

        return in_array((string) ($config['driver'] ?? ''), ['mysql', 'mariadb'], true)
            ? (string) ($config['host'] ?? '') === ProductMasterCheckCommand::DEV_HOST
            : true;
    }

    /**
     * Which database this is, for the before-image and for its rollback: a before-image holds ids of ONE database, and putting its rows into another would invent links there.
     *
     * @return array{host: string, database: string}
     */
    private function where(): array
    {
        $config = (array) config('database.connections.' . config('database.default'), []);

        return ['host' => (string) ($config['host'] ?? ''), 'database' => (string) ($config['database'] ?? '')];
    }

    private function outDirectory(): string
    {
        $given = $this->option('out');
        if (! is_string($given) || $given === '') {
            return storage_path('app/course-link-repair');
        }

        // A relative path is relative to the application (where the owner runs artisan from), an absolute one is used as it is.
        return preg_match('#^([A-Za-z]:)?[\\\\/]#', $given) === 1 ? rtrim($given, '\\/') : base_path(trim($given, '\\/'));
    }
}
