<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The small in-memory world "what this role / task needs" (FO6, 5 Dec 2026) reads: roles, their requirement rows, competencies, the KASBA items inside them, the five
 * library tables that name an item, and the task catalogue with its map. Only the columns the service touches are created.
 *
 * The first role is the REAL shape of dev tenant 6 (SELECT on 5 Dec): role 4342 "Full Stack Developer" has 5 requirement rows, only 3 of which name a competency this
 * organisation has (441 and 442 are missing on dev); the three are level 3, mandatory, and hold 12 items between them (Knowledge 3, Ability 3, Skill 4, Behaviour 1,
 * Attitude 1), every one pointing at a library row. Role 7077 has no requirement rows at all. Everything else is invented to hit one rule each.
 *
 * Sentinel tenants 6401 / 6402 so a wrong tenant in a binding is easy to spot.
 */
trait BuildsRoleNeedsWorld
{
    public const T = 6401;

    public const OTHER = 6402;

    private const LIBRARY = [
        'skill' => 's_users_skills',
        'knowledge' => 's_user_knowledge',
        'ability' => 's_user_ability',
        'attitude' => 's_user_attitude',
        'behaviour' => 's_user_behaviour',
    ];

    protected function buildRoleNeedsWorld(): void
    {
        Schema::create('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(true);
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
        });
        foreach (self::LIBRARY as $table) {
            Schema::create($table, function ($t) {
                $t->unsignedBigInteger('id')->primary();
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->string('title')->nullable();
            });
        }
        // The task catalogue is GLOBAL (no tenant column); only its map is the organisation's.
        Schema::create('s_jobrole_task', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('task');
            $t->string('jobrole')->nullable();
        });
        Schema::create('jobrole_task_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->unsignedBigInteger('user_jobrole_task_id')->nullable();
            $t->unsignedBigInteger('competency_id');
        });

        $this->fillRoleNeedsWorld();
    }

    private function fillRoleNeedsWorld(): void
    {
        $t = self::T;
        $o = self::OTHER;

        // ---- roles (this organisation) ----
        DB::table('s_user_jobrole')->insert([
            ['id' => 4342, 'sub_institute_id' => $t, 'jobrole' => 'Full Stack Developer', 'department' => 'Development'],
            ['id' => 7077, 'sub_institute_id' => $t, 'jobrole' => 'Pre Sale Education AI Solution Consultant', 'department' => 'Sales and Marketing'],   // no requirement rows at all
            ['id' => 5001, 'sub_institute_id' => $t, 'jobrole' => 'Shared items role', 'department' => 'Development'],
            ['id' => 5002, 'sub_institute_id' => $t, 'jobrole' => 'Awkward rows role', 'department' => 'Development'],
            ['id' => 6001, 'sub_institute_id' => $o, 'jobrole' => 'Other organisation role', 'department' => 'Operations'],
        ]);
        DB::table('s_user_jobrole')->insert(['id' => 5003, 'sub_institute_id' => $t, 'jobrole' => 'Retired role', 'department' => 'Development', 'deleted_at' => '2026-11-01 00:00:00']);

        // ---- role 4342: the real dev shape ----
        $this->competencyRow(443, 'Software Configuration Management', 'FSD-SCM');
        $this->competencyRow(444, 'Back-End Design and Development', 'FSD-BED');
        $this->competencyRow(445, 'Secure Software Engineering', 'FSD-SEC');
        foreach ([441, 442, 443, 444, 445] as $competency) {
            $this->addRequirement(4342, $competency, 3);   // 441 and 442 name no competency here, exactly as on dev
        }
        // 443
        $this->libraryItem('skill', 5452, 'Executing build, verification and implementation of software releases', 443);
        $this->libraryItem('knowledge', 6953, 'Software configuration management principles and release control', 443);
        $this->libraryItem('ability', 6177, 'Tracing a defect back through change history', 443);
        $this->libraryItem('behaviour', 695, 'Recording changes as they happen rather than reconstructing later', 443);
        // 444
        $this->libraryItem('skill', 5453, 'Building scalable server-side systems and APIs', 444);
        $this->libraryItem('skill', 5454, 'Refactoring code without changing its behaviour', 444);
        $this->libraryItem('knowledge', 6954, 'Server-side architecture patterns and API design', 444);
        $this->libraryItem('ability', 6178, 'Judging when a prototype has answered the design question', 444);
        // 445 - its skill's STORED label is stale; the library's current title must win
        $this->libraryItem('skill', 5455, 'Reviewing code to identify security vulnerabilities', 445, 'Code security review (old wording)');
        $this->libraryItem('knowledge', 6955, 'Common vulnerability classes and secure-coding standards', 445);
        $this->libraryItem('ability', 6179, 'Identifying the attack surface a change introduces', 445);
        $this->libraryItem('attitude', 657, 'Treating security as part of the work, not a later gate', 445);

        // ---- role 5001: one item under two competencies (and one held wording typed twice) ----
        $this->competencyRow(501, 'Shared A', 'SH-A');
        $this->competencyRow(502, 'Shared B', 'SH-B');
        $this->addRequirement(5001, 501, 4);
        $this->addRequirement(5001, 502, 2);
        $this->libraryItem('knowledge', 9001, 'Shared knowledge', 501);
        $this->libraryItem('knowledge', 9001, 'Shared knowledge', 502);
        $this->libraryItem('skill', 9001, 'A skill that only has the same number', 501);          // same id, other kind: NOT the same item
        $this->libraryItem('skill', 9002, 'Only under B', 502);
        $this->heldItem('behaviour', 'Records changes as they happen', 501);
        $this->heldItem('behaviour', '  records CHANGES as they happen ', 502);                    // same wording, other case and spaces: one item
        $this->heldItem('attitude', 'Calm under pressure', 501);

        // ---- role 5002: the awkward rows ----
        $this->competencyRow(511, 'No level set', 'AW-1');
        $this->competencyRow(512, 'No items yet', 'AW-2');
        $this->competencyRow(513, 'Retired competency', 'AW-3', deleted: true);
        $this->competencyRow(900, 'Other organisation competency', 'OT-1', tenant: $o);
        $this->addRequirement(5002, 511, null, mandatory: false);
        $this->addRequirement(5002, 512, 3);
        $this->addRequirement(5002, 513, 2);
        $this->addRequirement(5002, 900, 5);                                                              // names ANOTHER organisation's competency
        $this->heldItem('skill', 'Writing a clear brief', 511);
        $this->heldItem('knowledge', 'Writing a clear brief', 511);                                  // same wording, other kind: not merged
        $this->libraryItem('ability', 8001, 'Estimating effort', 513);
        $this->libraryItem('ability', 8002, 'Other organisation item', 900, tenant: $o);
        // an item row stamped with ANOTHER organisation but sitting under this organisation's competency: it must not show
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => $o, 'competency_id' => 511, 'kasba_type' => 'skill', 'item_id' => null, 'item_label' => 'Stray row of another organisation', 'weight' => 1]);

        // ---- the other organisation's own role ----
        $this->addRequirement(6001, 900, 4, tenant: $o);

        // ---- task catalogue (global) and this organisation's map ----
        DB::table('s_jobrole_task')->insert([
            ['id' => 20294, 'task' => 'Participate in discussions with stakeholders to understand user requirements', 'jobrole' => 'Full Stack Developer'],
            ['id' => 20299, 'task' => 'Develop scalable server-side systems and APIs', 'jobrole' => 'Full Stack Developer'],         // not mapped by this organisation
            ['id' => 20180, 'task' => 'Assist in completing segments of the business proposals', 'jobrole' => 'Associate Product Manager'],
            ['id' => 20301, 'task' => 'Deliver high quality, maintainable, and scalable codes', 'jobrole' => 'Full Stack Developer'],
        ]);
        $this->taskMaps(20294, [445]);
        $this->taskMaps(20180, [501, 502]);                  // two competencies that share an item
        $this->taskMaps(20301, [513]);                       // only a retired competency
        $this->taskMaps(20294, [900], tenant: $o);           // another organisation's mapping of the SAME catalogue task
        $this->taskMaps(20299, [900], tenant: $o);
    }

    protected function competencyRow(int $id, string $name, string $code, bool $deleted = false, ?int $tenant = null): void
    {
        DB::table('competency')->insert([
            'id' => $id, 'sub_institute_id' => $tenant ?? self::T, 'code' => $code, 'name' => $name, 'deleted_at' => $deleted ? '2026-11-02 00:00:00' : null,
        ]);
    }

    /** A requirement row (not called `requires`: PHPUnit's TestCase owns a final method of that name). */
    protected function addRequirement(int $role, int $competency, ?int $level, bool $mandatory = true, ?int $tenant = null): void
    {
        DB::table('jobrole_competency_map')->insert([
            'sub_institute_id' => $tenant ?? self::T, 'jobrole_id' => $role, 'competency_id' => $competency, 'required_proficiency' => $level, 'is_mandatory' => $mandatory ? 1 : 0,
        ]);
    }

    /** An item that points at a library row. `$label` is the wording stored on the item; by default the same as the library title. */
    protected function libraryItem(string $kind, int $itemId, string $title, int $competency, ?string $label = null, ?int $tenant = null): void
    {
        $tenant ??= self::T;
        $table = self::LIBRARY[$kind];
        if (! DB::table($table)->where('id', $itemId)->exists()) {
            DB::table($table)->insert(['id' => $itemId, 'sub_institute_id' => $tenant, 'title' => $title]);
        }
        DB::table('competency_kasba_item')->insert([
            'sub_institute_id' => $tenant, 'competency_id' => $competency, 'kasba_type' => $kind, 'item_id' => $itemId, 'item_label' => $label ?? $title, 'weight' => 2,
        ]);
    }

    /** An item held by its own wording (no library row). */
    protected function heldItem(string $kind, string $label, int $competency, ?int $tenant = null): void
    {
        DB::table('competency_kasba_item')->insert([
            'sub_institute_id' => $tenant ?? self::T, 'competency_id' => $competency, 'kasba_type' => $kind, 'item_id' => null, 'item_label' => $label, 'weight' => 1,
        ]);
    }

    /** @param list<int> $competencies */
    protected function taskMaps(int $catalogueTask, array $competencies, ?int $tenant = null): void
    {
        foreach ($competencies as $competency) {
            DB::table('jobrole_task_competency_map')->insert([
                'sub_institute_id' => $tenant ?? self::T, 'jobrole_task_id' => $catalogueTask, 'user_jobrole_task_id' => null, 'competency_id' => $competency,
            ]);
        }
    }
}
