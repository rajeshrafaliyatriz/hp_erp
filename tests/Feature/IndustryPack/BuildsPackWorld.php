<?php

namespace Tests\Feature\IndustryPack;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The small world the industry-pack tests share: the tenant tables an organisation's starter content is written to (only the columns the applier uses), and ONE published pack
 * ("Retail", id 1): 2 departments, 3 roles, 4 tasks, 2 skills, 3 role-skill links, 3 KASBA items, 1 competency with 2 levels, 2 role requirements.
 */
trait BuildsPackWorld
{
    // ── the world ───────────────────────────────────────────────────────────────────────────────────

    private function tenantTables(): void
    {
        $audit = function (Blueprint $t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        };

        Schema::create('school_setup', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->string('institute_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('org_details', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('legal_name')->nullable();
            $t->string('industry')->nullable();
        });
        Schema::create('s_industries', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('industries');
        });
        Schema::create('hrms_departments', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            $t->string('department');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->integer('status')->default(1);
            $t->integer('is_calculated')->default(0);
            $t->integer('sort_order')->nullable();
            $audit($t);
        });
        Schema::create('s_user_jobrole', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['industries', 'department', 'sub_department', 'jobrole', 'jobrole_category', 'education', 'experience', 'training', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['description', 'performance_expectation', 'related_jobrole', 'responsibilities'] as $c) {
                $t->text($c)->nullable();
            }
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('catalogue_jobrole_id')->nullable();
            $audit($t);
        });
        Schema::create('s_user_jobrole_task', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['sector', 'track', 'jobrole', 'critical_work_function', 'task', 'task_type'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('catalogue_task_id')->nullable();
            $audit($t);
        });
        Schema::create('s_users_skills', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['category', 'sub_category', 'micro_category', 'skill_code', 'title', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('description')->nullable();
            $t->unsignedBigInteger('catalogue_skill_id')->nullable();
            $audit($t);
        });
        Schema::create('s_user_skill_jobrole', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['sector', 'track', 'jobrole', 'skill', 'type', 'proficiency_level', 'skill_code'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $audit($t);
        });
        foreach (['s_user_knowledge', 's_user_ability', 's_user_attitude', 's_user_behaviour'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($audit) {
                $t->bigIncrements('id');
                $t->string('title')->nullable();
                $t->text('description')->nullable();
                $audit($t);
            });
        }
        Schema::create('competency', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['code', 'name', 'competency_type', 'criticality', 'status', 'approve_status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('description')->nullable();
            $t->unsignedTinyInteger('requires_assessment')->nullable();
            $t->unsignedInteger('version')->nullable();
            $t->unsignedBigInteger('framework_id')->nullable();
            $audit($t);
        });
        Schema::create('competency_taxonomy', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->string('name', 191);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'parent_id', 'name']);
        });
        Schema::create('competency_taxonomy_link', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedBigInteger('taxonomy_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'competency_id']);
        });
        Schema::create('s_competency_frameworks', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            foreach (['name', 'version', 'status', 'jobrole'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('description')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $audit($t);
        });
        Schema::create('s_competency_framework_items', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $audit($t);
        });
        Schema::create('s_proficiency_levels', function (Blueprint $t) use ($audit) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            foreach (['proficiency_level', 'proficiency_type'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('description')->nullable();
            $t->text('type_description')->nullable();
            $audit($t);
        });
        foreach (['s_proficiency_knowledge', 's_proficiency_ability', 's_proficiency_attitude', 's_proficiency_behaviour'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('level', 1);
                $t->string('descriptor', 50)->nullable();
                $t->text('indicators')->nullable();
                $t->unsignedBigInteger('sub_institute_id')->nullable();
            });
        }
        Schema::create('competency_kasba_item', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('competency_proficiency_levels', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->unsignedTinyInteger('is_mandatory')->nullable();
            $t->unsignedSmallInteger('remediation_days')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'jobrole_id', 'competency_id']);
        });
        Schema::create('role_skill_reference', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('skill_item_id');
            $t->unsignedTinyInteger('required_level');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('source_framework', 1)->nullable();
            $t->string('source_code', 64)->nullable();
            $t->unsignedBigInteger('legacy_row_id')->nullable();
            $t->string('run_id', 32)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'jobrole_id', 'skill_item_id']);
        });
    }

    /** One small published pack: 2 departments, 3 roles, 4 tasks, 2 skills, 3 links, 3 items, 1 competency, 2 requirements. */
    private function seedPack(): object
    {
        DB::table('industry_packs')->insert([
            'id' => 1, 'industry' => 'Retail', 'version' => 1, 'status' => 'published', 'departments_count' => 2, 'roles_count' => 3, 'tasks_count' => 4, 'skills_count' => 2,
            'role_skills_count' => 3, 'items_count' => 3, 'competencies_count' => 1, 'competency_items_count' => 3, 'role_competencies_count' => 2,
            'taxonomy_count' => 2, 'frameworks_count' => 1, 'levels_count' => 5,
        ]);
        DB::table('industry_pack_departments')->insert([
            ['pack_id' => 1, 'ref' => 'd1', 'name' => 'Stores', 'sort_order' => 1], ['pack_id' => 1, 'ref' => 'd2', 'name' => 'Sales Ops', 'sort_order' => 2],
        ]);
        $role = fn (string $ref, string $dept, string $name, int $cat) => ['pack_id' => 1, 'ref' => $ref, 'department_ref' => $dept, 'jobrole' => $name, 'track' => 'Track ' . $dept, 'description' => $name . ' d', 'catalogue_jobrole_id' => $cat];
        DB::table('industry_pack_roles')->insert([$role('r10', 'd1', 'Store Manager', 10), $role('r11', 'd2', 'Buyer', 11), $role('r12', 'd1', 'Cashier', 12)]);
        $task = fn (string $role, string $text, int $cat) => ['pack_id' => 1, 'role_ref' => $role, 'task' => $text, 'sector' => 'Retail', 'track' => 'T', 'critical_work_function' => 'Run', 'task_type' => 'Core', 'catalogue_task_id' => $cat];
        DB::table('industry_pack_tasks')->insert([$task('r10', 'Open the store', 1), $task('r10', 'Close the store', 2), $task('r11', 'Negotiate prices', 3), $task('r12', 'Take payment', 4)]);
        DB::table('industry_pack_skills')->insert([
            ['pack_id' => 1, 'ref' => 's1', 'title' => 'Customer Service', 'skill_code' => 'CS-1', 'category' => 'People', 'catalogue_skill_id' => 1],
            ['pack_id' => 1, 'ref' => 's2', 'title' => 'Negotiation', 'skill_code' => 'NG-1', 'category' => 'Commercial', 'catalogue_skill_id' => 2],
        ]);
        $link = fn (string $role, string $skillRef, string $skill, string $level) => ['pack_id' => 1, 'role_ref' => $role, 'skill_ref' => $skillRef, 'skill' => $skill, 'type' => 'S', 'proficiency_level' => $level, 'sector' => 'Retail', 'track' => 'T'];
        DB::table('industry_pack_role_skills')->insert([$link('r10', 's1', 'Customer Service', '3'), $link('r11', 's2', 'Negotiation', '4'), $link('r11', 's1', 'Customer Service', 'Advanced')]);
        DB::table('industry_pack_items')->insert([
            ['pack_id' => 1, 'ref' => 'i_s', 'kasba_type' => 'skill', 'title' => 'Customer Service'],
            ['pack_id' => 1, 'ref' => 'i_k', 'kasba_type' => 'knowledge', 'title' => 'Retail law'],
            ['pack_id' => 1, 'ref' => 'i_b', 'kasba_type' => 'behaviour', 'title' => 'Greets every customer'],
        ]);
        DB::table('industry_pack_competencies')->insert(['pack_id' => 1, 'code' => 'C1', 'name' => 'Customer Care', 'description' => 'Looks after customers', 'competency_type' => 'functional', 'criticality' => 'high', 'requires_assessment' => 1, 'taxonomy_ref' => 'tc1']);
        DB::table('industry_pack_taxonomy')->insert([
            ['pack_id' => 1, 'ref' => 'tg1', 'parent_ref' => null, 'name' => 'Functional', 'sort_order' => 1],
            ['pack_id' => 1, 'ref' => 'tc1', 'parent_ref' => 'tg1', 'name' => 'Customer', 'sort_order' => 2],
        ]);
        DB::table('industry_pack_frameworks')->insert(['pack_id' => 1, 'ref' => 'f1', 'name' => 'Customer Framework', 'description' => 'For the buyer', 'version' => '1.0', 'jobrole' => 'Buyer', 'role_ref' => 'r11', 'sort_order' => 1]);
        DB::table('industry_pack_framework_items')->insert(['pack_id' => 1, 'framework_ref' => 'f1', 'competency_code' => 'C1', 'required_proficiency' => 3]);
        $words = ['org' => ['Awareness', 'Working', 'Applied', 'Advanced', 'Strategic'], 'knowledge' => ['K1', 'K2', 'K3', 'K4', 'K5'], 'ability' => ['A1', 'A2', 'A3', 'A4', 'A5'],
            'attitude' => ['T1', 'T2', 'T3', 'T4', 'T5'], 'behaviour' => ['B1', 'B2', 'B3', 'B4', 'B5']];
        foreach ($words as $scale => $list) {
            foreach ($list as $i => $word) {
                DB::table('industry_pack_levels')->insert(['pack_id' => 1, 'scale' => $scale, 'level' => $i + 1, 'word' => $word, 'description' => $word . ' means level ' . ($i + 1)]);
            }
        }
        DB::table('industry_pack_competency_items')->insert([
            ['pack_id' => 1, 'competency_code' => 'C1', 'kasba_type' => 'skill', 'item_ref' => 'i_s', 'item_label' => 'Customer Service', 'weight' => 1],
            ['pack_id' => 1, 'competency_code' => 'C1', 'kasba_type' => 'knowledge', 'item_ref' => 'i_k', 'item_label' => 'Retail law', 'weight' => 1],
            ['pack_id' => 1, 'competency_code' => 'C1', 'kasba_type' => 'behaviour', 'item_ref' => 'i_b', 'item_label' => 'Greets every customer', 'weight' => 2],
        ]);
        DB::table('industry_pack_competency_levels')->insert([['pack_id' => 1, 'competency_code' => 'C1', 'level' => 1, 'descriptor' => 'Helps with guidance'], ['pack_id' => 1, 'competency_code' => 'C1', 'level' => 2, 'descriptor' => 'Helps alone']]);
        DB::table('industry_pack_role_competencies')->insert([
            ['pack_id' => 1, 'role_ref' => 'r10', 'competency_code' => 'C1', 'required_proficiency' => 3, 'is_mandatory' => 1],
            ['pack_id' => 1, 'role_ref' => 'r12', 'competency_code' => 'C1', 'required_proficiency' => 2, 'is_mandatory' => 0],
        ]);

        return DB::table('industry_packs')->where('id', 1)->first();
    }
}
