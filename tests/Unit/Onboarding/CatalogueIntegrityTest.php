<?php

namespace Tests\Unit\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;
use App\Support\RoleKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * THE CATALOGUE CHECKS ITSELF (Track C, CONTRACT.md sections 0, 3 and 9).
 *
 * It needs no dev database. Two committed snapshots stand in for it, both generated from dev by
 * `php Docs/platform-services/onboarding/_evidence/c/c_make_snapshots.php`:
 *   - schema-snapshot.json: every table the proofs read, with every column and its type, from information_schema;
 *   - links-snapshot.json:  every menu row (id, access_link, status).
 * A proof that names a column which is not in the snapshot, a gate link that is not a switched-on menu row, a copy line that breaks the house rules, a cycle in `after`, or a user
 * step that is proved by organisation data all fail here, before a person ever sees them.
 *
 * The checker itself is tested too (`test_the_checks_do_catch_a_bad_catalogue`): a check that cannot fail proves nothing.
 *
 * The one test that builds tables (the verify command) refuses to run on anything but the in-memory sqlite database of PHPUnit, and removes only the tables it made itself.
 */
class CatalogueIntegrityTest extends TestCase
{
    /**
     * The documentation file at `$relative` under platform-services/onboarding, found under WHICHEVER spelling git tracks it by.
     *
     * This repository tracks `Docs/` and `docs/` as two different folders (the same folder to Windows, two folders to the Linux CI runner). A hard-coded spelling made every
     * test that reads these files fail on the runner with "file not found" while passing on Windows (found on 21 Dec 2026 from the pull request's PHPUnit run: five extra
     * errors that this test had not shown locally). Some of these files are tracked under one spelling and some under the other, so each is looked up on its own.
     */
    private static function docs(string $relative): string
    {
        foreach (['docs', 'Docs'] as $folder) {
            $path = __DIR__ . '/../../../' . $folder . '/platform-services/onboarding/' . $relative;
            if (is_file($path)) {
                return $path;
            }
        }

        return __DIR__ . '/../../../docs/platform-services/onboarding/' . $relative;   // not found: the caller's file_get_contents then fails with this path in its message
    }

    /** Words a person must never read (CONTRACT.md section 0, item 6). */
    private const BANNED = ['cron', 'utc', 'payload', 'endpoint', 'json', 'slug', 'enum', 'scope', 'trigger', 'tenant', 'token', 'entity', 'entities'];

    /** Global tables with no organisation column; a proof must never count them (CONTRACT.md section 3). */
    private const GLOBAL_TABLES = ['s_jobrole', 'hrms_weekdays', 'document_type', 'crm_picklist_values', 'g2g_notification_template', 'task_management_workstreams', 'task_management_project_members'];

    /** Platform steps open a page whose address differs from the row that holds the right. */
    private const ACTION_EXCEPTIONS = ['platform.workflow' => '/platform-services/workflow', 'platform.audit' => '/platform-services/audit-log'];

    /** Setup steps that are only to LOOK at a screen (view right): carried over from the old dashboard checklist, where they were gated the same way. */
    private const SETUP_WITH_VIEW_GATE = ['organization.roles', 'competency.measure', 'competency.readiness'];

    /** The 13 steps of App\Services\Onboarding\NextStepsService and where each one lives now (null = rejected, see CATALOGUE.md). */
    private const OLD_KEYS = [
        'enable_modules' => null,
        'org_profile' => 'organization.profile',
        'standard_roles' => 'organization.roles',
        'centers' => 'organization.centers',
        'departments' => 'organization.departments',
        'people' => 'organization.people',
        'reporting_line' => 'organization.reporting_line',
        'capability_framework' => 'competency.good_looks_like',
        'measure_capability' => 'competency.measure',
        'readiness' => 'competency.readiness',
        'open_roles' => 'talent.open_role',
        'my_capability' => 'competency.my_ratings',
        'my_learning' => 'lms.finish_course',
    ];

    private CatalogueRegistry $catalogue;

    /** @var list<string> tables this test created (and is therefore the only thing allowed to drop) */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Describe the delegate marker column too (dev has it), whatever the test database looks like.
        app()->instance('group.marker_column', true);

        CatalogueRegistry::reset();
        $this->catalogue = CatalogueRegistry::default();
    }

    protected function tearDown(): void
    {
        $this->dropWhatWeCreated();
        CatalogueRegistry::reset();
        parent::tearDown();
    }

    // ─── shape ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_all_eight_journeys_exist_with_five_to_nine_steps_each(): void
    {
        $this->assertSame(CatalogueRegistry::MODULES, array_map(fn ($journey) => $journey->module, $this->catalogue->journeys()), 'every module has its journey, in the shown order');

        foreach ($this->catalogue->journeys() as $journey) {
            $this->assertGreaterThanOrEqual(5, count($journey->steps), "{$journey->module} has too few steps");
            $this->assertLessThanOrEqual(9, count($journey->steps), "{$journey->module} has too many steps");
        }

        $this->assertGreaterThan(40, count($this->catalogue->steps()));
    }

    public function test_step_keys_are_unique_and_belong_to_their_journey(): void
    {
        $seen = [];

        foreach ($this->catalogue->journeys() as $journey) {
            foreach ($journey->steps as $step) {
                $this->assertStringStartsWith($journey->module . '.', $step->key);
                $this->assertArrayNotHasKey($step->key, $seen, "{$step->key} is used twice");
                $seen[$step->key] = true;
            }
        }

        $this->assertCount(count($seen), $this->catalogue->steps());
    }

    public function test_prerequisites_exist_and_never_run_in_a_circle(): void
    {
        $this->assertSame([], $this->prerequisiteProblems($this->catalogue->steps()));
    }

    public function test_kinds_scopes_audiences_and_rights_are_valid(): void
    {
        foreach ($this->catalogue->steps() as $step) {
            $this->assertContains($step->kind, ['setup', 'use'], $step->key);
            $this->assertContains($step->scope, ['org', 'user'], $step->key);
            $this->assertContains($step->gate->right, ['view', 'add', 'edit'], $step->key);

            foreach ($step->audience as $role) {
                $this->assertTrue($role === '*' || in_array($role, RoleKey::ALL, true), "{$step->key}: '{$role}' is not a role key");
            }

            if ($step->kind === 'setup') {
                $this->assertNotSame(['*'], $step->audience, "{$step->key}: a setup step is for administrator and HR-like roles, not for everyone");

                if (! in_array($step->key, self::SETUP_WITH_VIEW_GATE, true)) {
                    $this->assertContains($step->gate->right, ['add', 'edit'], "{$step->key}: a setup step needs the right to add or edit");
                }
            }

            // A salesperson is an employee with CRM rights, never a role of her own.
            $this->assertNotContains('sales', $step->audience);
        }
    }

    public function test_a_personal_step_is_proved_by_the_persons_own_rows_or_by_hand_and_an_organisation_step_never_is(): void
    {
        foreach ($this->catalogue->steps() as $step) {
            if ($step->scope === 'user') {
                $this->assertTrue($step->proof->perUser() || $step->proof->isManual(), "{$step->key}: a personal step must read only the person's own rows, or be acknowledged by hand");
            } else {
                $this->assertFalse($step->proof->perUser(), "{$step->key}: an organisation step cannot be proved by one person's rows");
                $this->assertFalse($step->proof->isManual() && $step->kind === 'setup', "{$step->key}: a setup step must be proved by data");
            }
        }
    }

    public function test_the_steps_everything_hangs_on_cannot_be_skipped_and_a_proof_by_hand_cannot_be_skipped_either(): void
    {
        foreach (['organization.departments', 'organization.people', 'hrms.leave_types', 'lms.course', 'competency.competencies', 'task.project', 'talent.open_role'] as $key) {
            $this->assertFalse($this->catalogue->step($key)->skippable, "{$key} is a prerequisite of other steps and must not be skippable");
        }

        foreach ($this->catalogue->steps() as $step) {
            if ($step->proof->isManual()) {
                $this->assertFalse($step->skippable, $step->key);
            }
        }
    }

    // ─── copy ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_copy_follows_the_house_rules(): void
    {
        $problems = [];

        foreach ($this->catalogue->journeys() as $journey) {
            array_push($problems, ...$this->copyProblems("{$journey->module} (journey title)", $journey->title, 24, false));
            array_push($problems, ...$this->copyProblems("{$journey->module} (journey blurb)", $journey->blurb, 60, false));
        }

        foreach ($this->catalogue->steps() as $step) {
            array_push($problems, ...$this->stepCopyProblems($step));
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    // ─── proofs against the dev schema snapshot ────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_proof_table_and_column_exists_in_the_schema_snapshot(): void
    {
        $snapshot = $this->schemaSnapshot();
        $problems = [];

        foreach ($this->catalogue->steps() as $step) {
            array_push($problems, ...$this->missingFromSnapshot($step, $snapshot));
        }

        $this->assertSame([], $problems, "A proof names a table or column that dev does not have:\n" . implode("\n", $problems));
    }

    public function test_every_proof_table_carries_its_organisation_column_and_none_is_a_global_table(): void
    {
        $snapshot = $this->schemaSnapshot();

        foreach ($this->catalogue->steps() as $step) {
            foreach ($step->proof->describe() as $table => $columns) {
                $this->assertNotContains($table, self::GLOBAL_TABLES, "{$step->key}: {$table} has no organisation column and cannot be counted");

                $tenantColumns = array_values(array_filter($columns, fn (string $column) => str_ends_with($column, 'sub_institute_id')));
                $this->assertNotSame([], $tenantColumns, "{$step->key}: the proof on {$table} never filters by organisation");
                $this->assertArrayHasKey($tenantColumns[0], $snapshot['tables'][$table] ?? [], "{$step->key}: {$table} has no {$tenantColumns[0]} column");
            }
        }
    }

    public function test_every_gate_link_is_a_switched_on_menu_row_in_the_links_snapshot(): void
    {
        $rows = $this->linkRows();
        $problems = [];

        foreach ($this->catalogue->steps() as $step) {
            $problems = array_merge($problems, $this->gateProblems($step, $rows));
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_an_action_link_opens_the_screen_of_its_gate(): void
    {
        foreach ($this->catalogue->steps() as $step) {
            $path = explode('?', $step->actionLink, 2)[0];

            $this->assertStringStartsWith('/', $step->actionLink, $step->key);

            if (isset(self::ACTION_EXCEPTIONS[$step->key])) {
                $this->assertSame(self::ACTION_EXCEPTIONS[$step->key], $path, $step->key);

                continue;
            }

            $this->assertSame(explode('?', $step->gate->link, 2)[0], $path, "{$step->key}: the button must open the screen the right was checked on");
        }
    }

    // ─── the old checklist is carried over ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_old_dashboard_step_has_a_new_home_or_a_written_reason(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../../app/Services/Onboarding/NextStepsService.php');
        preg_match_all("/'key' => '([a-z_]+)'/", $source, $found);

        $this->assertEqualsCanonicalizing(array_keys(self::OLD_KEYS), array_values(array_unique($found[1])), 'NextStepsService changed: update OLD_KEYS and CATALOGUE.md');

        $doc = (string) file_get_contents(self::docs('CATALOGUE.md'));
        $this->assertNotSame('', $doc, 'CATALOGUE.md is missing');

        foreach (self::OLD_KEYS as $old => $new) {
            $this->assertStringContainsString("`{$old}`", $doc, "CATALOGUE.md does not mention the old step {$old}");

            if ($new !== null) {
                $this->assertNotNull($this->catalogue->step($new), "{$old} should live on as {$new}");
                $this->assertStringContainsString("`{$new}`", $doc, "CATALOGUE.md does not say that {$old} became {$new}");
            }
        }
    }

    public function test_the_document_lists_every_step_of_the_catalogue(): void
    {
        $doc = (string) file_get_contents(self::docs('CATALOGUE.md'));

        foreach (array_keys($this->catalogue->steps()) as $key) {
            $this->assertStringContainsString("`{$key}`", $doc, "CATALOGUE.md does not describe {$key}");
        }
    }

    // ─── the checks themselves can fail ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_checks_do_catch_a_bad_catalogue(): void
    {
        $snapshot = $this->schemaSnapshot();
        $rows = $this->linkRows();
        $good = $this->catalogue->step('hrms.leave_types');

        // A proof that reads a column dev does not have, and one that reads a table dev does not have.
        $badColumn = $this->variant($good, proof: Proof::rows('hrms_leave_types', 1, 'sub_institute_id', 'deleted_at', [['no_such_column', '=', 1]]));
        $this->assertSame(['hrms.leave_types: hrms_leave_types.no_such_column'], $this->missingFromSnapshot($badColumn, $snapshot));
        $this->assertSame(['hrms.leave_types: table no_such_table'], $this->missingFromSnapshot($this->variant($good, proof: Proof::rows('no_such_table')), $snapshot));

        // A gate that is not a menu row at all, and a gate that is switched off.
        $this->assertNotSame([], $this->gateProblems($this->variant($good, gate: Gate::add('/module/nowhere/at-all')), $rows));
        $off = array_map(fn (array $row) => $row['link'] === $good->gate->link ? [...$row, 'status' => 0] : $row, $rows);
        $this->assertNotSame([], $this->gateProblems($good, $off));

        // A circle of prerequisites, and a prerequisite nobody defines.
        $a = $this->variant($good, key: 'hrms.a', after: ['hrms.b']);
        $b = $this->variant($good, key: 'hrms.b', after: ['hrms.a']);
        $this->assertNotSame([], $this->prerequisiteProblems(['hrms.a' => $a, 'hrms.b' => $b]));
        $this->assertNotSame([], $this->prerequisiteProblems(['hrms.a' => $this->variant($good, key: 'hrms.a', after: ['hrms.ghost'])]));

        // Copy that breaks the rules: banned words, an exclamation mark, a table name, a missing full stop, and a title that is too long.
        $rude = $this->variant($good, title: 'Configure the tenant token now!', why: 'Sets the cron payload', doneWhen: 'A row exists in hrms_leave_types.');
        $this->assertGreaterThanOrEqual(6, count($this->stepCopyProblems($rude)));
        $this->assertNotSame([], $this->stepCopyProblems($this->variant($good, title: 'Add ' . str_repeat('x', 49))));
        $this->assertNotSame([], $this->copyProblems('t', 'Add Your Leave Types', 48, false), 'Title Case is not sentence case');
    }

    // ─── the command that asks a real database ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_verify_command_fails_on_an_empty_database_passes_on_a_complete_one_and_fails_again_when_something_is_missing(): void
    {
        $this->refuseAnythingButTheInMemoryDatabase();

        // 1. Nothing there: the menu table does not exist, so every gate is missing.
        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('GATE MISSING', $out);

        // 2. Everything there (hidden rights rows only for the platform journey): passes, with notes.
        $this->buildCompleteDatabase();
        [$code, $out] = $this->verify();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Problems: 0', $out);
        $this->assertStringContainsString('hidden rights row', $out);
        $this->assertStringContainsString('Steps checked: ' . count($this->catalogue->steps()), $out);

        // 3. One proof column missing.
        $this->buildCompleteDatabase(missing: ['hrms_leave_types' => 'status']);
        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('hrms_leave_types.status', $out);

        // 4. One proof table missing.
        $this->buildCompleteDatabase(withoutTable: 'lms_certificates');
        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('table lms_certificates', $out);

        // 5. A gate that is switched off (a module screen, not a platform one).
        $this->buildCompleteDatabase(switchedOff: '/module/hrit-solutions/leave-management/leave-configuration');
        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('GATE SWITCHED OFF', $out);
    }

    /** @return array{0: int, 1: string} the exit code and everything the command printed (the output can be read only once) */
    private function verify(): array
    {
        $code = Artisan::call('onboarding:verify-catalogue', ['--connection' => 'sqlite']);

        return [$code, Artisan::output()];
    }

    // ═══ helpers ═══════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** @return array{tables: array<string, array<string, string>>} */
    private function schemaSnapshot(): array
    {
        $json = json_decode((string) file_get_contents(self::docs('_evidence/c/schema-snapshot.json')), true);
        $this->assertIsArray($json['tables'] ?? null, 'schema-snapshot.json is missing or broken: run c_make_snapshots.php');

        return $json;
    }

    /** @return list<array{id: int, link: ?string, status: int}> */
    private function linkRows(): array
    {
        $json = json_decode((string) file_get_contents(self::docs('_evidence/c/links-snapshot.json')), true);
        $this->assertIsArray($json['rows'] ?? null, 'links-snapshot.json is missing or broken: run c_make_snapshots.php');

        return $json['rows'];
    }

    /** @return list<string> */
    private function missingFromSnapshot(Step $step, array $snapshot): array
    {
        $problems = [];

        foreach ($step->proof->describe() as $table => $columns) {
            if (! isset($snapshot['tables'][$table]) || $snapshot['tables'][$table] === []) {
                $problems[] = "{$step->key}: table {$table}";

                continue;
            }

            foreach ($columns as $column) {
                if (! array_key_exists($column, $snapshot['tables'][$table])) {
                    $problems[] = "{$step->key}: {$table}.{$column}";
                }
            }
        }

        return $problems;
    }

    /**
     * A gate must be a menu row that is switched on. The one exception is the platform journey, whose gates are hidden rights rows (status 0) that exist only to anchor rights.
     *
     * @param  list<array{id: int, link: ?string, status: int}>  $rows
     * @return list<string>
     */
    private function gateProblems(Step $step, array $rows): array
    {
        $matching = array_values(array_filter($rows, fn (array $row) => $row['link'] === $step->gate->link));

        if ($matching === []) {
            return ["{$step->key}: {$step->gate->link} is not a menu row"];
        }

        if (array_filter($matching, fn (array $row) => $row['status'] === 1) !== []) {
            return [];
        }

        return $step->module() === 'platform' ? [] : ["{$step->key}: {$step->gate->link} is switched off (status {$matching[0]['status']})"];
    }

    /**
     * @param  array<string, Step>  $steps
     * @return list<string>
     */
    private function prerequisiteProblems(array $steps): array
    {
        $problems = [];

        foreach ($steps as $step) {
            foreach ($step->after as $prerequisite) {
                if (! isset($steps[$prerequisite])) {
                    $problems[] = "{$step->key} comes after {$prerequisite}, which does not exist";
                }
            }
        }

        $state = [];
        $walk = function (string $key, array $path) use (&$walk, &$state, &$problems, $steps): void {
            if (! isset($steps[$key]) || ($state[$key] ?? 0) === 2) {
                return;
            }
            if (($state[$key] ?? 0) === 1) {
                $problems[] = 'prerequisites run in a circle: ' . implode(' > ', [...$path, $key]);

                return;
            }
            $state[$key] = 1;
            foreach ($steps[$key]->after as $prerequisite) {
                $walk($prerequisite, [...$path, $key]);
            }
            $state[$key] = 2;
        };

        foreach (array_keys($steps) as $key) {
            $walk($key, []);
        }

        return array_values(array_unique($problems));
    }

    /** @return list<string> */
    private function stepCopyProblems(Step $step): array
    {
        $problems = [
            ...$this->copyProblems("{$step->key} title", $step->title, 48, false),
            ...$this->copyProblems("{$step->key} why", $step->why, 110, true),
            ...$this->copyProblems("{$step->key} doneWhen", $step->doneWhen, 90, false),
            ...$this->copyProblems("{$step->key} action label", $step->actionLabel, 40, false),
        ];

        // Plain words: no mention of a table the proof reads. (A one-word table name such as `task` is an ordinary word and is left alone; the underscore check in
        // copyProblems() catches every other name from the database.)
        foreach ([$step->title, $step->why, $step->doneWhen, $step->actionLabel] as $text) {
            foreach (array_keys($step->proof->describe()) as $table) {
                if (str_contains($table, '_') && stripos($text, $table) !== false) {
                    $problems[] = "{$step->key}: the copy names the table {$table}";
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function copyProblems(string $label, string $text, int $max, bool $isSentence): array
    {
        $problems = [];

        if ($text === '' || $text !== trim($text)) {
            $problems[] = "{$label}: empty or padded";
        }
        if (mb_strlen($text) > $max) {
            $problems[] = "{$label}: " . mb_strlen($text) . " characters, at most {$max}";
        }
        if (preg_match('/\b(' . implode('|', self::BANNED) . ')s?\b/i', $text, $banned) === 1) {
            $problems[] = "{$label}: the word '{$banned[1]}' is banned in copy";
        }
        if (str_contains($text, '!')) {
            $problems[] = "{$label}: no exclamation marks";
        }
        if (preg_match('/[\x{1F000}-\x{1FFFF}\x{2190}-\x{21FF}\x{2600}-\x{27BF}\x{FE0F}]/u', $text) === 1) {
            $problems[] = "{$label}: no emoji or symbols";
        }
        if (preg_match('/[_`<>{}]/', $text) === 1) {
            $problems[] = "{$label}: looks like code or a name from the database";
        }
        if (preg_match('/\bNew\b/', $text) === 1) {
            $problems[] = "{$label}: no 'New' badges";
        }
        if ($isSentence ? ! str_ends_with($text, '.') : str_ends_with($text, '.')) {
            $problems[] = "{$label}: " . ($isSentence ? 'a sentence ends with a full stop' : 'a short string has no full stop');
        }
        if (preg_match('/^\p{Lu}/u', $text) !== 1) {
            $problems[] = "{$label}: starts with a capital letter";
        }

        // Sentence case: after the first word, a capital only for an acronym (HRMS, LMS, HR).
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_slice($words, 1) as $word) {
            if (preg_match('/^[A-Z][a-z]/', $word) === 1) {
                $problems[] = "{$label}: '{$word}' is not sentence case";
            }
        }

        return $problems;
    }

    /** A copy of a real step with a few parts swapped, to feed the checks something wrong. */
    private function variant(Step $step, ?string $key = null, ?string $title = null, ?string $why = null, ?string $doneWhen = null, ?Gate $gate = null, ?Proof $proof = null, ?array $after = null): Step
    {
        return new Step(
            $key ?? $step->key,
            $step->kind,
            $step->scope,
            $title ?? $step->title,
            $why ?? $step->why,
            $doneWhen ?? $step->doneWhen,
            $gate ?? $step->gate,
            $step->actionLabel,
            $step->actionLink,
            $step->audience,
            $proof ?? $step->proof,
            $after ?? $step->after,
            $step->skippable,
        );
    }

    /** The tests that build tables run only on PHPUnit's in-memory sqlite database: never on dev, never on a file. */
    private function refuseAnythingButTheInMemoryDatabase(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('This test builds tables and only runs on the in-memory sqlite database of PHPUnit.');
        }
    }

    /** Drops only what this test built (never a name it did not create itself). */
    private function dropWhatWeCreated(): void
    {
        foreach ($this->created as $table) {
            Schema::dropIfExists($table);
        }

        $this->created = [];
    }

    /**
     * Builds a database that has every menu row and every proof table of the catalogue (columns from the snapshot, all plain text), minus what the caller leaves out.
     *
     * @param  array<string, string>  $missing  table => column to leave out
     */
    private function buildCompleteDatabase(array $missing = [], ?string $withoutTable = null, ?string $switchedOff = null): void
    {
        $this->refuseAnythingButTheInMemoryDatabase();
        $this->dropWhatWeCreated();

        $snapshot = $this->schemaSnapshot();

        Schema::create('tblmenumaster_g2g', function ($table) {
            $table->bigIncrements('id');
            $table->string('access_link')->nullable();
            $table->integer('status')->default(1);
            $table->text('sub_institute_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        $this->created[] = 'tblmenumaster_g2g';

        foreach ($this->catalogue->steps() as $step) {
            $link = $step->gate->link;

            if (! DB::table('tblmenumaster_g2g')->where('access_link', $link)->exists()) {
                DB::table('tblmenumaster_g2g')->insert([
                    'access_link' => $link,
                    'status' => ($step->module() === 'platform' || $link === $switchedOff) ? 0 : 1,
                ]);
            }
        }

        foreach ($snapshot['tables'] as $table => $columns) {
            if ($table === $withoutTable) {
                continue;
            }

            Schema::create($table, function ($blueprint) use ($columns, $missing, $table) {
                foreach (array_keys($columns) as $column) {
                    if (($missing[$table] ?? null) === $column) {
                        continue;
                    }

                    $column === 'id' ? $blueprint->bigIncrements('id') : $blueprint->text($column)->nullable();
                }
            });
            $this->created[] = $table;
        }
    }
}
