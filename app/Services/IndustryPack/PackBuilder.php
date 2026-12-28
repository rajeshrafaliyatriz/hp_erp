<?php

namespace App\Services\IndustryPack;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * BUILDS AN INDUSTRY PACK FROM THE GLOBAL CATALOGUE (industry packs, step 1).
 *
 * ── WHAT IT READS, AND WHAT IT NEVER TOUCHES ───────────────────────────────
 *
 * Only the platform catalogue, which has no organisation in it: `s_industries` (the 43 industries and their
 * departments), `s_jobrole`, `s_jobrole_task`, `s_jobrole_skills`, `master_skills`. It never reads a tenant table, so
 * a pack cannot inherit one organisation's habits (the first catalogue copy joined another tenant's free-text
 * `industries` column and that is one reason it was removed).
 *
 * ── THE CLEANING RULES ARE THE POINT ───────────────────────────────────────
 *
 * Every rule below answers a defect that was MEASURED on the catalogue on 26 Dec 2026 (db3, 128.199.17.97):
 *
 *   - 467 roles of type E have no sector, no track and no tasks.
 *   - Some tracks are the literal "None"; 3 `s_industries` rows have the department "None".
 *   - 2,686 tasks repeat the text of another task of the same role; some tasks have no role row at all.
 *   - A role's name is how its tasks and skills are found in a tenant (`s_user_jobrole_task.jobrole` is TEXT), so
 *     two roles with one name inside one organisation would silently share each other's tasks. The catalogue does
 *     hold the same title under two tracks ("Head of Software Engineering" in two departments): they become ONE role,
 *     the first department wins, and the tasks and skills of both are kept on it (dropping the second would have
 *     lost 105 distinct IT tasks).
 *   - A "department" such as "Infrastructure / Software and Applications / Operations and Support" is how the
 *     catalogue marks a role that belongs to several tracks. It is not a department; the role goes to the first one
 *     named. A department with nobody in it is left out (that clutter is what the first catalogue copy produced).
 *   - The catalogue spells two industries two ways: "Education" (the list) is the sector "Early Childhood", and the
 *     skills of "Information Technology" sit under "Infocomm Technology".
 *
 * A row that fails a rule is NOT silently dropped: it is counted under its reason with a few examples, and the report
 * the command writes lists them, so the owner reads what is missing before anything is published.
 *
 * ── PURE UNTIL persist() ───────────────────────────────────────────────────
 *
 * build() reads and returns arrays; only persist() writes, one transaction per pack, and a published pack is never
 * written again (a rebuild is a new version).
 */
final class PackBuilder
{
    /**
     * Catalogue sectors that hold the roles and tasks of an industry besides its own name.
     *
     * "Education" is the list's name for the three early-childhood departments, whose roles the catalogue files under the sector
     * "Early Childhood". The owner (26 Dec 2026) also joined "Training and Adult Education" to it, so a school or college gets the
     * roles of both; that industry keeps its own pack too.
     */
    public const ROLE_SECTOR_ALIASES = [
        'Education' => ['Early Childhood', 'Training and Adult Education'],
    ];

    /** `s_jobrole_skills.sector` spells some industries differently again. */
    public const SKILL_SECTOR_ALIASES = [
        'Information Technology' => ['Infocomm Technology'],
        'Education' => ['Early Childhood', 'Training and Adult Education'],
    ];

    /** Other entries of `s_industries` whose departments belong to the same pack. */
    public const DEPARTMENT_INDUSTRY_ALIASES = [
        'Education' => ['Training and Adult Education'],
    ];

    /** The KASBA dimensions a curated item can have; the same five as `competency_kasba_item.kasba_type`. */
    public const KASBA_TYPES = ['skill', 'knowledge', 'ability', 'attitude', 'behaviour'];

    /** A role whose name matches this gets the rule's `senior_level` instead of its `level` (when a curated requirement says so). */
    private const SENIOR_ROLE = '(senior|principal|lead|manager|director|head|chief)';

    /** Values that stand for "no value" in the catalogue. */
    private const PLACEHOLDERS = ['', 'none', 'n/a', 'na', 'nil', 'null', '-'];

    private const EXAMPLES = 5;

    /** The columns of `industry_packs` that count what a pack holds, keyed by the component name the draft uses. */
    private const COUNT_COLUMNS = [
        'departments' => 'departments_count',
        'roles' => 'roles_count',
        'tasks' => 'tasks_count',
        'skills' => 'skills_count',
        'role_skills' => 'role_skills_count',
        'items' => 'items_count',
        'competencies' => 'competencies_count',
        'competency_items' => 'competency_items_count',
        'role_competencies' => 'role_competencies_count',
        'taxonomy' => 'taxonomy_count',
        'frameworks' => 'frameworks_count',
        'levels' => 'levels_count',
    ];

    /** Pack table for each component (the competency levels have no count column of their own). */
    private const TABLES = [
        'departments' => 'industry_pack_departments',
        'roles' => 'industry_pack_roles',
        'tasks' => 'industry_pack_tasks',
        'skills' => 'industry_pack_skills',
        'role_skills' => 'industry_pack_role_skills',
        'items' => 'industry_pack_items',
        'competencies' => 'industry_pack_competencies',
        'competency_items' => 'industry_pack_competency_items',
        'competency_levels' => 'industry_pack_competency_levels',
        'role_competencies' => 'industry_pack_role_competencies',
        'taxonomy' => 'industry_pack_taxonomy',
        'frameworks' => 'industry_pack_frameworks',
        'framework_items' => 'industry_pack_framework_items',
        'levels' => 'industry_pack_levels',
    ];

    private readonly string $curationDir;

    public function __construct(private readonly ?string $connection = null, ?string $curationDir = null)
    {
        $this->curationDir = $curationDir ?? database_path('industry-packs/curation');
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    /**
     * The 43 industries of the list, in alphabetical order.
     *
     * @return list<string>
     */
    public function industries(): array
    {
        $names = [];

        foreach ($this->db()->table('s_industries')->pluck('industries') as $name) {
            $name = self::clean($name);

            if (! self::isPlaceholder($name)) {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * What the catalogue holds for one industry, cleaned, plus a report of everything left out and why.
     *
     * @return array{
     *   industry:string,
     *   departments:list<array<string,mixed>>, roles:list<array<string,mixed>>, tasks:list<array<string,mixed>>,
     *   skills:list<array<string,mixed>>, role_skills:list<array<string,mixed>>,
     *   items:list<array<string,mixed>>, competencies:list<array<string,mixed>>, competency_items:list<array<string,mixed>>,
     *   competency_levels:list<array<string,mixed>>, role_competencies:list<array<string,mixed>>,
     *   content_hash:string,
     *   report:array{counts:array<string,array{source:int,included:int}>, exclusions:list<array{component:string,reason:string,count:int,examples:list<string>}>, notes:list<string>}
     * }
     */
    public function build(string $industry): array
    {
        $industry = self::clean($industry);
        $db = $this->db();

        $exclusions = [];
        $notes = [];
        $roleSectors = array_merge([$industry], self::ROLE_SECTOR_ALIASES[$industry] ?? []);
        $skillSectors = array_merge([$industry], self::SKILL_SECTOR_ALIASES[$industry] ?? []);

        // ── 1. DEPARTMENTS: the list is the source, never a role's own text ──────────────────────────
        $listed = [];     // normalised name => name, every real entry of the industry in the list
        $rowsOfList = [];
        $departmentSource = 0;

        $listIndustries = array_merge([$industry], self::DEPARTMENT_INDUSTRY_ALIASES[$industry] ?? []);

        foreach ($db->table('s_industries')->whereIn('industries', $listIndustries)->orderBy('id')->get(['department', 'sub_department']) as $row) {
            $departmentSource++;
            $name = self::clean($row->department);
            $track = self::clean($row->sub_department);

            if (self::isPlaceholder($name)) {
                self::exclude($exclusions, 'departments', 'department is empty or "None" in s_industries', $track !== '' ? $track : '(blank)');

                continue;
            }

            $listed[self::norm($name)] ??= $name;
            $rowsOfList[] = [$name, $track];
        }

        // A "department" that is a list of other departments is how the catalogue marks a role of several tracks. It is not a
        // department: the role goes to the first one named.
        $departments = [];
        $departmentByTrack = [];
        $composites = [];

        foreach ($rowsOfList as [$name, $track]) {
            $first = self::compositeFirstPart($name, $listed);

            if ($first !== null) {
                $composites[$name] = $first;

                continue;
            }

            $ref = self::departmentRef($name);
            $departments[$ref] ??= ['ref' => $ref, 'name' => $name, 'sort_order' => 0];

            foreach (array_unique([$track, $name]) as $key) {
                if (! self::isPlaceholder($key)) {
                    $departmentByTrack[self::norm($key)] = $ref;
                }
            }
        }

        foreach ($composites as $name => $first) {
            self::exclude($exclusions, 'departments', 'a list of other departments, not a department (its roles go to the first one named)', $name);
            $departmentByTrack[self::norm($name)] = self::departmentRef($first);
        }

        // ── 2. ROLES: unique by name, because a tenant finds a role's tasks and skills by its NAME ──
        $byName = [];     // normalised name => ['excluded' => ?string, 'ref' => ?string]
        $roles = [];      // normalised name => role row
        $roleSource = 0;

        foreach ($db->table('s_jobrole')->whereIn('sector', $roleSectors)->orderBy('id')->get() as $row) {
            $roleSource++;
            $name = self::clean($row->jobrole);
            $track = self::clean($row->track);
            $nameKey = self::norm($name);
            $label = $name . ($track !== '' ? ' / ' . $track : '');
            $reason = null;

            if ($name === '') {
                $reason = 'role has no name';
            } elseif (($row->type ?? null) === 'E') {
                $reason = 'type E (employer-coded title, no sector or track)';
            } elseif (($row->status ?? 'Active') === 'Inactive') {
                $reason = 'inactive in the catalogue';
            } elseif (self::isPlaceholder($track)) {
                $reason = 'track is empty or "None" (no department)';
            } elseif (! isset($departmentByTrack[self::norm($track)])) {
                $reason = 'track is not a department of this industry in s_industries';
            }

            if ($reason !== null) {
                self::exclude($exclusions, 'roles', $reason, $label);
                $byName[$nameKey] ??= ['excluded' => $reason, 'ref' => null];

                continue;
            }

            if (isset($byName[$nameKey]) && $byName[$nameKey]['excluded'] === null) {
                // The same title in a second department: ONE role, the first department wins, the other's tasks and skills join it.
                self::exclude($exclusions, 'roles', 'merged into the role of the same name in another department (its tasks and skills are kept on that role)', $label);

                continue;
            }

            $byName[$nameKey] = ['excluded' => null, 'ref' => 'r' . $row->id];
            $roles[$nameKey] = [
                'ref' => 'r' . $row->id,
                'department_ref' => $departmentByTrack[self::norm($track)],
                'jobrole' => $name,
                'track' => $track,
                'jobrole_category' => self::nullable($row->jobrole_category),
                'description' => self::nullableText($row->description),
                'performance_expectation' => self::nullableText($row->performance_expectation),
                'related_jobrole' => self::nullableText($row->related_jobrole),
                'education' => self::nullable($row->education),
                'experience' => self::nullable($row->experience),
                'training' => self::nullable($row->training),
                'catalogue_jobrole_id' => (int) $row->id,
            ];
        }

        // ── 3. TASKS, found by the role's name ────────────────────────────────────────────────────────
        $sector50 = array_map(static fn (string $s) => mb_substr($s, 0, 50), $roleSectors);
        $tasks = [];
        $taskSource = 0;
        $seenTask = [];

        foreach ($db->table('s_jobrole_task')->whereIn('sector', $sector50)->orderBy('id')->get() as $row) {
            $taskSource++;
            $text = self::clean($row->task);
            $nameKey = self::norm($row->jobrole);
            $label = self::clean($row->jobrole) . ': ' . mb_substr($text, 0, 60);

            if ($text === '') {
                self::exclude($exclusions, 'tasks', 'task text is empty', $label);

                continue;
            }

            if (! isset($byName[$nameKey])) {
                self::exclude($exclusions, 'tasks', 'orphan: the catalogue has no role of this name for this industry', $label);

                continue;
            }

            if ($byName[$nameKey]['excluded'] !== null) {
                self::exclude($exclusions, 'tasks', 'its role was left out (' . $byName[$nameKey]['excluded'] . ')', $label);

                continue;
            }

            $dedupe = $byName[$nameKey]['ref'] . '|' . self::norm($text);

            if (isset($seenTask[$dedupe])) {
                self::exclude($exclusions, 'tasks', 'same text as another task of the same role', $label);

                continue;
            }

            $seenTask[$dedupe] = true;
            $tasks[] = [
                'role_ref' => $byName[$nameKey]['ref'],
                'critical_work_function' => self::nullable($row->critical_work_function),
                'task' => $text,
                'task_type' => self::nullable($row->task_type),
                'sector' => self::nullable($row->sector),
                'track' => self::nullable($row->track),
                'catalogue_task_id' => (int) $row->id,
            ];
        }

        // A role nobody described is not a starter role: it is left out once its (zero) tasks are known.
        $withTasks = [];

        foreach ($tasks as $task) {
            $withTasks[$task['role_ref']] = true;
        }

        foreach ($roles as $nameKey => $role) {
            if (! isset($withTasks[$role['ref']])) {
                self::exclude($exclusions, 'roles', 'no task left after cleaning', $role['jobrole'] . ' / ' . $role['track']);
                $byName[$nameKey] = ['excluded' => 'no task left after cleaning', 'ref' => null];
                unset($roles[$nameKey]);
            }
        }

        // A department nobody sits in is clutter: only departments that hold a role of the pack are kept.
        $used = [];

        foreach ($roles as $role) {
            $used[$role['department_ref']] = true;
        }

        foreach ($departments as $ref => $department) {
            if (! isset($used[$ref])) {
                self::exclude($exclusions, 'departments', 'no role of the pack sits in it', $department['name']);
                unset($departments[$ref]);
            }
        }

        uasort($departments, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
        $order = 0;

        foreach ($departments as &$department) {
            $department['sort_order'] = ++$order;
        }

        unset($department);

        // Names with a " / " that are NOT a list of the industry's own departments stay one department each ("Aircraft Engine / Component
        // Maintenance"); the report names them so a person can check the wording.
        $slashed = array_values(array_filter(array_column($departments, 'name'), static fn (string $n) => str_contains($n, ' / ')));

        if ($slashed !== []) {
            $notes[] = count($slashed) . ' department name(s) contain " / " and are kept as one department each, because their parts are not departments of their own: ' . implode('; ', $slashed) . '.';
        }

        // ── 4. ROLE-SKILL LINKS, then the SKILL LIBRARY they use (matched by TITLE: the codes are per level) ─
        $roleSkills = [];
        $roleSkillSource = 0;
        $seenLink = [];   // role ref | skill title => index in $roleSkills

        foreach ($db->table('s_jobrole_skills')->whereIn('sector', $skillSectors)->orderBy('id')->get() as $row) {
            $roleSkillSource++;
            $skill = self::clean($row->skill);
            $roleName = self::clean($row->jobrole);
            $nameKey = self::norm($roleName);
            $label = $roleName . ': ' . $skill;

            if ($skill === '') {
                self::exclude($exclusions, 'role_skills', 'skill name is empty', $label);

                continue;
            }

            if (! isset($roles[$nameKey])) {
                self::exclude($exclusions, 'role_skills', 'no role of this name in the pack', $label);

                continue;
            }

            $level = self::nullable($row->proficiency_level);
            $link = [
                'role_ref' => $roles[$nameKey]['ref'],
                'skill_ref' => null,
                'skill' => $skill,
                'skill_code' => self::nullable($row->skill_code),
                'type' => self::nullable($row->type),
                'proficiency_level' => $level,
                'sector' => self::nullable($row->sector),
                'track' => self::nullable($row->track),
            ];
            $dedupe = $link['role_ref'] . '|' . self::norm($skill);

            // ONE link per role and skill. The catalogue lists a skill again for the same role at another level (a role that stands for several roles of the same title, a second code
            // of the same title): the copy would show the skill twice. The highest number wins, the way the product's own reference table keeps it (uq_rsr, level 6 counts as 5); a
            // number beats a word or nothing, and between two equal ones the first stays.
            if (isset($seenLink[$dedupe])) {
                $at = $seenLink[$dedupe];

                if (self::levelRank($level) > self::levelRank($roleSkills[$at]['proficiency_level'])) {
                    $roleSkills[$at] = $link;
                }

                self::exclude($exclusions, 'role_skills', 'same skill already linked to the role (one link per role and skill, at its highest level)', $label);

                continue;
            }

            $seenLink[$dedupe] = count($roleSkills);
            $roleSkills[] = $link;
        }

        $textLevels = count(array_filter($roleSkills, static fn (array $l) => $l['proficiency_level'] !== null && ! ctype_digit((string) $l['proficiency_level'])));

        $titles = [];

        foreach ($roleSkills as $link) {
            $titles[self::norm($link['skill'])] = $link['skill'];
        }

        $library = $this->skillLibrary(array_values($titles));
        $skills = [];
        $skillNotInMaster = 0;

        foreach ($titles as $normTitle => $title) {
            $master = $library[$normTitle] ?? null;

            if ($master === null) {
                $skillNotInMaster++;
            }

            $skills[$normTitle] = [
                'ref' => $master !== null ? 's' . $master->id : 'x_' . substr(md5($normTitle), 0, 12),
                'title' => $title,
                'skill_code' => $master !== null ? self::nullable($master->skill_code) : null,
                'category' => $master !== null ? self::nullable($master->category) : null,
                'sub_category' => $master !== null ? self::nullable($master->sub_category) : null,
                'micro_category' => $master !== null ? self::nullable($master->micro_category) : null,
                'description' => $master !== null ? self::nullableText($master->description) : null,
                'catalogue_skill_id' => $master !== null ? (int) $master->id : null,
            ];
        }

        foreach ($roleSkills as &$link) {
            $link['skill_ref'] = $skills[self::norm($link['skill'])]['ref'];
        }

        unset($link);

        if ($skillNotInMaster > 0) {
            $notes[] = $skillNotInMaster . ' skill title(s) are not in master_skills: kept with the title only, no category or description.';
        }

        if ($textLevels > 0) {
            $notes[] = $textLevels . ' role-skill link(s) carry a word for a level (Basic / Intermediate / Advanced), not a number 1-6: they are kept as written; the copy never guesses a number for them.';
        }

        // ── 5. AUTHORED CONTENT: KASBA items, competencies, what each role requires ─────────────────
        // Only an industry with a reviewed curation file has any. The file, not an organisation, is the source.
        $curated = $this->curated($industry, $roles, $exclusions, $notes);

        $draft = [
            'industry' => $industry,
            'source_note' => $curated['source_note'],
            'departments' => array_values($departments),
            'roles' => array_values($roles),
            'tasks' => $tasks,
            'skills' => array_values($skills),
            'role_skills' => $roleSkills,
            'items' => $curated['items'],
            'competencies' => $curated['competencies'],
            'competency_items' => $curated['competency_items'],
            'competency_levels' => $curated['competency_levels'],
            'role_competencies' => $curated['role_competencies'],
            'taxonomy' => $curated['taxonomy'],
            'frameworks' => $curated['frameworks'],
            'framework_items' => $curated['framework_items'],
            // The standard proficiency text is the same for every industry: it travels with each pack so a pack is complete by itself.
            'levels' => $this->standardLevels(),
        ];

        $draft['content_hash'] = self::hash($draft);
        $draft['report'] = [
            'counts' => [
                'departments' => ['source' => $departmentSource, 'included' => count($draft['departments'])],
                'roles' => ['source' => $roleSource, 'included' => count($draft['roles'])],
                'tasks' => ['source' => $taskSource, 'included' => count($draft['tasks'])],
                'role_skills' => ['source' => $roleSkillSource, 'included' => count($draft['role_skills'])],
                'skills' => ['source' => count($titles), 'included' => count($draft['skills'])],
                'competencies' => ['source' => $curated['source_competencies'], 'included' => count($draft['competencies'])],
                'items' => ['source' => $curated['source_items'], 'included' => count($draft['items'])],
                'role_competencies' => ['source' => $curated['source_requirements'], 'included' => count($draft['role_competencies'])],
                'taxonomy' => ['source' => count($draft['taxonomy']), 'included' => count($draft['taxonomy'])],
                'frameworks' => ['source' => $curated['source_frameworks'], 'included' => count($draft['frameworks'])],
                'levels' => ['source' => count($draft['levels']), 'included' => count($draft['levels'])],
            ],
            'exclusions' => array_values($exclusions),
            'notes' => $notes,
        ];

        return $draft;
    }

    /**
     * Reads `<curation dir>/<industry slug>.json` and turns it into pack rows, or returns empty content when there is no file.
     *
     * The file is written by a person (or frozen from a reviewed set); this method trusts nothing in it. A competency with no usable
     * KASBA item is left out because the product cannot rate it (it would vanish from every rating list); a requirement that names a
     * role the pack does not hold is dropped and counted. A file that is not valid JSON stops the build: a silent empty pack would
     * look like "this industry has no competencies".
     *
     * Role requirements are given either by exact role name (`role`) or by rule (`match` / `exclude` regular expressions, matched
     * case-insensitively against the role names of THIS pack, with `level` and an optional `senior_level` for roles whose name says
     * senior, principal, lead, manager, director, head or chief).
     *
     * @param  array<string, array<string,mixed>>  $roles  the pack's roles, keyed by normalised name
     * @param  array<string, array<string,mixed>>  $exclusions
     * @param  list<string>  $notes
     * @return array{source_note:?string, items:list<array<string,mixed>>, competencies:list<array<string,mixed>>, competency_items:list<array<string,mixed>>, competency_levels:list<array<string,mixed>>, role_competencies:list<array<string,mixed>>, source_competencies:int, source_items:int, source_requirements:int}
     */
    private function curated(string $industry, array $roles, array &$exclusions, array &$notes): array
    {
        $empty = [
            'source_note' => null, 'items' => [], 'competencies' => [], 'competency_items' => [], 'competency_levels' => [], 'role_competencies' => [],
            'source_competencies' => 0, 'source_items' => 0, 'source_requirements' => 0,
            'taxonomy' => [], 'frameworks' => [], 'framework_items' => [], 'source_frameworks' => 0,
        ];
        $path = rtrim($this->curationDir, '/\\') . DIRECTORY_SEPARATOR . Str::slug($industry) . '.json';

        if (! is_file($path)) {
            return $empty;
        }

        try {
            $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("The curation file {$path} is not valid JSON: " . $e->getMessage());
        }

        if (! is_array($file) || ! is_array($file['competencies'] ?? null)) {
            throw new \RuntimeException("The curation file {$path} has no \"competencies\" list.");
        }

        $out = $empty;
        $out['source_note'] = isset($file['source_note']) ? mb_substr(trim((string) $file['source_note']), 0, 255) : null;
        $items = [];
        $seenCode = [];
        $roleByName = [];

        foreach ($roles as $nameKey => $role) {
            $roleByName[$nameKey] = $role;
        }

        $need = [];   // role ref => competency code => ['level' => int, 'mandatory' => bool, 'days' => ?int]
        $taxonomy = [];   // ref => the group or category row

        foreach ($file['competencies'] as $c) {
            $out['source_competencies']++;
            $code = trim((string) ($c['code'] ?? ''));
            $name = self::clean($c['name'] ?? '');
            $label = $code !== '' ? $code : '(no code)';

            if ($code === '' || mb_strlen($code) > 64 || $name === '' || mb_strlen($name) > 191) {
                self::exclude($exclusions, 'competencies', 'code or name is missing or too long', $label);

                continue;
            }

            if (isset($seenCode[mb_strtolower($code)])) {
                self::exclude($exclusions, 'competencies', 'the same code appears twice in the curation file', $code);

                continue;
            }

            $usable = [];
            $seenItem = [];

            foreach ((array) ($c['items'] ?? []) as $item) {
                $out['source_items']++;
                $type = strtolower(trim((string) ($item['type'] ?? '')));
                $text = self::clean($item['label'] ?? '');

                if (! in_array($type, self::KASBA_TYPES, true) || $text === '') {
                    self::exclude($exclusions, 'items', 'item has no label or an unknown KASBA type', $code . ': ' . ($text !== '' ? $text : '(blank)'));

                    continue;
                }

                if (mb_strlen($text) > 191) {
                    self::exclude($exclusions, 'items', 'item label is longer than 191 characters', $code . ': ' . mb_substr($text, 0, 60));

                    continue;
                }

                // The same words twice in one competency are one item (the product allows an item once per competency).
                if (isset($seenItem[$type . '|' . self::norm($text)])) {
                    continue;
                }

                $seenItem[$type . '|' . self::norm($text)] = true;
                $usable[] = ['type' => $type, 'label' => $text, 'weight' => isset($item['weight']) ? max(0.0, min(999.0, (float) $item['weight'])) : 1.0];
            }

            if ($usable === []) {
                self::exclude($exclusions, 'competencies', 'no usable KASBA item (the product cannot rate a competency without one)', $code);

                continue;
            }

            $seenCode[mb_strtolower($code)] = true;
            $type = self::nullable(strtolower((string) ($c['competency_type'] ?? '')));
            $out['competencies'][] = [
                'code' => $code,
                'name' => $name,
                'description' => self::nullableText($c['description'] ?? null),
                'competency_type' => $type,
                'criticality' => self::nullable($c['criticality'] ?? null),
                'requires_assessment' => (int) (! empty($c['requires_assessment'])),
                'taxonomy_ref' => $this->taxonomyFor($type, $c['category'] ?? null, $taxonomy),
            ];

            foreach ($usable as $u) {
                $ref = 'i_' . substr(md5($u['type'] . '|' . self::norm($u['label'])), 0, 14);

                if (! isset($items[$ref])) {
                    $items[$ref] = ['ref' => $ref, 'kasba_type' => $u['type'], 'title' => $u['label'], 'category' => null, 'sub_category' => null, 'description' => null];
                }

                $out['competency_items'][] = ['competency_code' => $code, 'kasba_type' => $u['type'], 'item_ref' => $ref, 'item_label' => $u['label'], 'weight' => $u['weight']];
            }

            foreach ((array) ($c['levels'] ?? []) as $lv) {
                $n = (int) ($lv['level'] ?? 0);

                if ($n >= 1 && $n <= 5) {
                    $out['competency_levels'][] = ['competency_code' => $code, 'level' => $n, 'descriptor' => self::nullableText($lv['descriptor'] ?? null), 'indicators' => self::nullableText($lv['indicators'] ?? null)];
                }
            }

            foreach ((array) ($c['roles'] ?? []) as $rule) {
                $out['source_requirements']++;
                $level = isset($rule['level']) ? max(1, min(5, (int) $rule['level'])) : 3;
                $mandatory = ! array_key_exists('mandatory', $rule) || (bool) $rule['mandatory'];
                $days = isset($rule['remediation_days']) ? max(0, min(32767, (int) $rule['remediation_days'])) : null;
                $hits = [];

                if (isset($rule['role'])) {
                    $key = self::norm($rule['role']);

                    if (isset($roleByName[$key])) {
                        $hits[] = [$roleByName[$key]['ref'], $level];
                    } else {
                        self::exclude($exclusions, 'role_competencies', 'the role named by the requirement is not in the pack', $code . ' -> ' . self::clean($rule['role']));
                    }
                } elseif (isset($rule['match'])) {
                    $match = '~' . str_replace('~', '\~', (string) $rule['match']) . '~iu';
                    $skip = isset($rule['exclude']) && $rule['exclude'] !== '' ? '~' . str_replace('~', '\~', (string) $rule['exclude']) . '~iu' : null;
                    $senior = '~' . self::SENIOR_ROLE . '~iu';
                    $seniorLevel = isset($rule['senior_level']) ? max(1, min(5, (int) $rule['senior_level'])) : $level;

                    if (@preg_match($match, '') === false || ($skip !== null && @preg_match($skip, '') === false)) {
                        throw new \RuntimeException("The curation file {$path} has an invalid role pattern for {$code}.");
                    }

                    foreach ($roleByName as $role) {
                        $roleName = (string) $role['jobrole'];

                        if (preg_match($match, $roleName) === 1 && ($skip === null || preg_match($skip, $roleName) !== 1)) {
                            $hits[] = [$role['ref'], preg_match($senior, $roleName) === 1 ? $seniorLevel : $level];
                        }
                    }

                    if ($hits === []) {
                        self::exclude($exclusions, 'role_competencies', 'the role pattern matches no role of the pack', $code . ' ~ ' . mb_substr((string) $rule['match'], 0, 50));
                    }
                }

                foreach ($hits as [$ref, $lv]) {
                    $current = $need[$ref][$code] ?? null;
                    $need[$ref][$code] = [
                        'level' => max($lv, $current['level'] ?? 0),
                        'mandatory' => $mandatory || ($current['mandatory'] ?? false),
                        'days' => $days ?? ($current['days'] ?? null),
                    ];
                }
            }
        }


        // ── frameworks: named bundles of the competencies above, optionally for one role of the pack ────
        $assigned = [];
        $frameworkNames = [];

        foreach ((array) ($file['frameworks'] ?? []) as $f) {
            $out['source_frameworks']++;
            $fname = self::clean($f['name'] ?? '');

            if ($fname === '' || mb_strlen($fname) > 191) {
                self::exclude($exclusions, 'frameworks', 'framework has no name or the name is too long', $fname !== '' ? mb_substr($fname, 0, 60) : '(no name)');

                continue;
            }

            if (isset($frameworkNames[self::norm($fname)])) {
                self::exclude($exclusions, 'frameworks', 'the same framework name appears twice in the curation file', $fname);

                continue;
            }

            $members = [];

            foreach ((array) ($f['competencies'] ?? []) as $m) {
                $mcode = trim((string) ($m['code'] ?? ''));
                $mkey = mb_strtolower($mcode);

                if (! isset($seenCode[$mkey])) {
                    self::exclude($exclusions, 'frameworks', 'a member is not a competency of this pack', $fname . ' -> ' . $mcode);

                    continue;
                }

                if (isset($assigned[$mkey])) {
                    self::exclude($exclusions, 'frameworks', 'a competency can belong to only one framework: it is already in another', $fname . ' -> ' . $mcode);

                    continue;
                }

                $assigned[$mkey] = true;
                $members[] = ['competency_code' => $mcode, 'required_proficiency' => isset($m['level']) && $m['level'] !== null ? max(1, min(5, (int) $m['level'])) : null];
            }

            if ($members === []) {
                self::exclude($exclusions, 'frameworks', 'no member left', $fname);

                continue;
            }

            $frameworkNames[self::norm($fname)] = true;
            $fref = 'f_' . substr(md5(self::norm($fname)), 0, 14);
            $jobrole = self::nullable($f['jobrole'] ?? null);
            $out['frameworks'][] = [
                'ref' => $fref, 'name' => $fname, 'description' => self::nullableText($f['description'] ?? null), 'version' => mb_substr(self::clean($f['version'] ?? '1.0'), 0, 30) ?: '1.0',
                'jobrole' => $jobrole, 'role_ref' => $jobrole !== null && isset($roleByName[self::norm($jobrole)]) ? $roleByName[self::norm($jobrole)]['ref'] : null,
                'sort_order' => count($out['frameworks']) + 1,
            ];

            foreach ($members as $member) {
                $out['framework_items'][] = ['framework_ref' => $fref] + $member;
            }
        }

        $out['taxonomy'] = array_values($taxonomy);

        foreach ($need as $roleRef => $byCode) {
            foreach ($byCode as $code => $n) {
                $out['role_competencies'][] = [
                    'role_ref' => $roleRef, 'competency_code' => $code, 'required_proficiency' => $n['level'],
                    'is_mandatory' => $n['mandatory'] ? 1 : 0, 'remediation_days' => $n['days'],
                ];
            }
        }

        $out['items'] = array_values($items);

        if ($out['competencies'] !== []) {
            $notes[] = count($out['competencies']) . ' competencies with ' . count($out['items']) . ' distinct KASBA items come from the curation file, not from the catalogue.' . ($out['source_note'] ? ' ' . $out['source_note'] : '');
        }

        return $out;
    }

    /**
     * Writes a draft as a new DRAFT pack version, in one transaction. Returns the pack id, or null when the latest version
     * of this industry already has exactly this content (a re-run changes nothing).
     *
     * @param  array<string,mixed>  $draft  what build() returned
     */
    public function persist(array $draft, ?int $actorId = null, ?string $note = null, bool $publish = false): ?int
    {
        $db = $this->db();
        $industry = (string) $draft['industry'];

        $latest = $db->table('industry_packs')->where('industry', $industry)->orderByDesc('version')->first(['id', 'version', 'status', 'content_hash']);

        if ($latest !== null && $latest->content_hash === $draft['content_hash']) {
            if ($publish && $latest->status === 'draft') {
                $db->table('industry_packs')->where('id', $latest->id)->update(['status' => 'published', 'published_at' => now(), 'updated_at' => now()]);
            }

            return null;
        }

        return $db->transaction(function () use ($db, $draft, $industry, $latest, $actorId, $note, $publish) {
            $now = now();
            $counts = [];

            foreach (self::COUNT_COLUMNS as $component => $column) {
                $counts[$column] = count($draft[$component] ?? []);
            }

            // The number beside the "Proficiency levels" tick is the five levels of the scale; the twenty knowledge, ability, attitude and behaviour descriptors travel with them.
            $counts['levels_count'] = count(array_filter($draft['levels'] ?? [], static fn (array $l) => $l['scale'] === 'org'));

            $packId = (int) $db->table('industry_packs')->insertGetId(array_merge($counts, [
                'industry' => $industry,
                'version' => $latest !== null ? ((int) $latest->version) + 1 : 1,
                'status' => $publish ? 'published' : 'draft',
                'source_note' => $note,
                'content_hash' => $draft['content_hash'],
                'built_by' => $actorId,
                'built_at' => $now,
                'published_at' => $publish ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]));

            foreach (self::TABLES as $component => $table) {
                $rows = array_map(static fn (array $row) => array_merge(['pack_id' => $packId], $row), $draft[$component] ?? []);

                foreach (array_chunk($rows, 500) as $chunk) {
                    $db->table($table)->insert($chunk);
                }
            }

            return $packId;
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $titles
     * @return array<string, object>  the master_skills row of each normalised title (the lowest id wins)
     */
    private function skillLibrary(array $titles): array
    {
        $found = [];

        foreach (array_chunk($titles, 500) as $chunk) {
            foreach ($this->db()->table('master_skills')->whereIn('title', $chunk)->orderBy('id')->get() as $row) {
                $found[self::norm($row->title)] ??= $row;
            }
        }

        return $found;
    }

    /** One line per reason, with a few examples; the report prints them. */
    private static function exclude(array &$exclusions, string $component, string $reason, string $example): void
    {
        $key = $component . '|' . $reason;
        $exclusions[$key] ??= ['component' => $component, 'reason' => $reason, 'count' => 0, 'examples' => []];
        $exclusions[$key]['count']++;

        if (count($exclusions[$key]['examples']) < self::EXAMPLES) {
            $exclusions[$key]['examples'][] = $example;
        }
    }

    /**
     * The first part of a "department" that is really a list of other departments of the same industry ("A / B / C" where A, B
     * and C are each a department of their own), or null when the name is not such a list.
     *
     * @param  array<string,string>  $listed  normalised name => name of every entry of the industry in the list
     */
    private static function compositeFirstPart(string $name, array $listed): ?string
    {
        if (! str_contains($name, ' / ')) {
            return null;
        }

        $parts = array_map(static fn (string $p) => trim($p), explode(' / ', $name));

        // The list keeps a department in varchar(191): a name that long was CUT, and what follows its last " / " is a fragment ("... / Liq").
        if (mb_strlen($name) >= 190) {
            array_pop($parts);
        }

        foreach ($parts as $part) {
            if ($part === '' || ! isset($listed[self::norm($part)])) {
                return null;
            }
        }

        return count($parts) >= 2 ? $listed[self::norm($parts[0])] : null;
    }


    /**
     * The category a competency is filed under, adding its group and the category to $taxonomy. The GROUP is the competency's type, written the way the Competency Library writes a group
     * (first letter capital; behavior and behavioral are Behavioural, as CompetencyTaxonomySeed merges them), so a later `capability:taxonomy-seed` finds the same group and adds nothing.
     * A competency with no type, or a type that only says how it arrived ("migrated"), is not filed. A competency with no category goes to "General", the category the seed uses.
     *
     * @param  array<string, array<string,mixed>>  $taxonomy
     */
    private function taxonomyFor(?string $type, mixed $category, array &$taxonomy): ?string
    {
        if ($type === null || in_array(mb_strtolower($type), \App\Services\Competency\CompetencyTaxonomySeed::MARKERS, true)) {
            return null;
        }

        $folded = \App\Services\Competency\CompetencyTaxonomySeed::SPELLINGS[mb_strtolower($type)] ?? mb_strtolower($type);
        $group = mb_strtoupper(mb_substr($folded, 0, 1)) . mb_substr($folded, 1);
        $groupRef = 'tg_' . substr(md5(self::norm($group)), 0, 14);

        if (! isset($taxonomy[$groupRef])) {
            $taxonomy[$groupRef] = ['ref' => $groupRef, 'parent_ref' => null, 'name' => $group, 'sort_order' => count($taxonomy) + 1];
        }

        $name = self::clean($category ?? '');
        $name = $name !== '' && mb_strlen($name) <= 191 ? $name : \App\Services\Competency\CompetencyTaxonomySeed::DEFAULT_CATEGORY;
        $ref = 'tc_' . substr(md5(self::norm($group) . '|' . self::norm($name)), 0, 14);

        if (! isset($taxonomy[$ref])) {
            $taxonomy[$ref] = ['ref' => $ref, 'parent_ref' => $groupRef, 'name' => $name, 'sort_order' => count($taxonomy) + 1];
        }

        return $ref;
    }

    /**
     * The standard proficiency text (`database/industry-packs/standard-levels.json`): the organisation's five-level scale and the five-level descriptors of knowledge, ability, attitude and
     * behaviour. The same for every industry; an organisation that already holds any of it keeps its own (see IndustryPackApplier). A missing file means no levels, never an error.
     *
     * @return list<array{scale:string, level:int, word:string, description:?string}>
     */
    private function standardLevels(): array
    {
        $path = dirname($this->curationDir) . DIRECTORY_SEPARATOR . 'standard-levels.json';

        if (! is_file($path)) {
            return [];
        }

        try {
            $file = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("The standard levels file {$path} is not valid JSON: " . $e->getMessage());
        }

        $rows = [];

        foreach (['org', 'knowledge', 'ability', 'attitude', 'behaviour'] as $scale) {
            $seen = [];

            foreach ((array) ($file[$scale] ?? []) as $r) {
                $level = (int) ($r['level'] ?? 0);
                $word = self::clean($r['word'] ?? '');

                if ($level < 1 || $level > 5 || $word === '' || isset($seen[$level])) {
                    continue;
                }

                $seen[$level] = true;
                $rows[] = ['scale' => $scale, 'level' => $level, 'word' => mb_substr($word, 0, 191), 'description' => self::nullableText($r['description'] ?? null)];
            }
        }

        return $rows;
    }

    /** Trim and collapse runs of white space (the catalogue has leading, trailing and doubled spaces). */
    public static function clean(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    public static function norm(mixed $value): string
    {
        return mb_strtolower(self::clean($value));
    }

    public static function isPlaceholder(string $value): bool
    {
        return in_array(mb_strtolower(trim($value)), self::PLACEHOLDERS, true);
    }

    private static function nullable(mixed $value): ?string
    {
        $value = self::clean($value);

        return self::isPlaceholder($value) ? null : $value;
    }

    /** What a proficiency level is worth when two links of one role and skill compete: its number, and 0 for a word ("Advanced") or nothing. */
    private static function levelRank(?string $level): int
    {
        return $level !== null && ctype_digit($level) ? (int) $level : 0;
    }

    /** Descriptions keep their line breaks; only the ends are trimmed. */
    private static function nullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public static function departmentRef(string $name): string
    {
        return 'd_' . substr(Str::slug($name, '_'), 0, 40) . '_' . substr(md5(self::norm($name)), 0, 6);
    }

    /** @param  array<string,mixed>  $draft */
    private static function hash(array $draft): string
    {
        $content = array_diff_key($draft, ['industry' => 1, 'content_hash' => 1, 'report' => 1, 'source_note' => 1]);

        return sha1((string) json_encode([$draft['industry'], $content], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
