<?php

namespace Tests\Unit\Graph;

use App\Services\Graph\GraphSchema;
use App\Services\Graph\G2gGraphProjector;
use Tests\TestCase;

/**
 * Structural self-consistency checks on the data GraphSchema declares — not
 * whether it's correct SQL (G2gGraphProjectorTest proves that against real
 * rows), but whether the map itself is internally coherent: every declared
 * resolver method actually exists, no sensitive column is ever named, every
 * relationship points at a label that's actually declared somewhere.
 */
class GraphSchemaTest extends TestCase
{
    public function test_forty_eight_tables_match_the_live_backfill_state_tracker(): void
    {
        // The exact 48 source_table names g2g_graph_backfill_state tracks
        // live (queried directly against hp_erp on 2026-12-04) — pinned here
        // so a schema edit that silently drops or renames a table is caught,
        // not just "the new one is missing".
        $expected = [
            'school_setup', 'org_details', 'hrms_departments', 'tbluserprofilemaster', 's_user_jobrole',
            's_user_jobrole_task', 'tbluser', 's_competency_frameworks', 'competency', 's_users_skills',
            's_user_knowledge', 's_user_ability', 's_user_attitude', 's_user_behaviour', 'competency_proficiency_levels',
            'competency_kasba_item', 's_competency_framework_items', 'jobrole_competency_map', 's_user_skill_jobrole',
            'jobrole_task_competency_map', 'competency_kasba_rating', 'sub_std_map', 'course_competency_map',
            'lms_course_enroll', 'lms_assignments', 'lms_virtual_classroom', 'lms_session_registrations',
            'talent_job_postings', 'talent_job_applications', 'talent_offers', 's_performance_goals',
            's_performance_reviews', 's_mobility_talent_pools', 's_mobility_talent_pool_members', 'hrms_emp_leaves',
            'task', 'crm_organizations', 'crm_contacts', 'crm_campaigns', 'crm_leads', 'crm_opportunities',
            'crm_quotes', 'crm_sales_orders', 'crm_invoices', 'crm_signal_inbox', 'gtm_accounts', 'gtm_deals',
            'agentic_agents',
        ];

        $actual = array_merge(array_keys(GraphSchema::nodes()), array_keys(GraphSchema::edges()));

        $this->assertCount(48, $expected, 'sanity: the pinned list itself should be 48');
        $this->assertEqualsCanonicalizing($expected, $actual);
    }

    public function test_no_node_or_edge_property_reads_a_sensitive_column(): void
    {
        foreach (GraphSchema::nodes() as $table => $def) {
            foreach ($def['properties'] as $property => $spec) {
                if ($spec['column'] !== null) {
                    $this->assertNotContains($spec['column'], GraphSchema::SENSITIVE_COLUMNS,
                        "{$table}.{$property} reads sensitive column '{$spec['column']}'");
                }
            }
        }

        foreach (GraphSchema::edges() as $table => $def) {
            foreach ($def['properties'] as $property => $spec) {
                $this->assertNotContains($spec['column'], GraphSchema::SENSITIVE_COLUMNS,
                    "{$table}.{$property} reads sensitive column '{$spec['column']}'");
            }
        }
    }

    public function test_every_relationship_target_label_is_declared_by_some_node_table(): void
    {
        $declaredLabels = array_unique(array_merge(
            array_column(GraphSchema::nodes(), 'label'),
            ['KasbaItem'] // only ever reached via the kasba-type literal helpers, not a node() entry of its own
        ));

        foreach (GraphSchema::nodes() as $table => $def) {
            foreach ($def['relationships'] as $rel) {
                $this->assertContains($rel['to_label'], $declaredLabels, "{$table} relationship {$rel['type']} targets undeclared label {$rel['to_label']}");
            }
        }

        foreach (GraphSchema::edges() as $table => $def) {
            foreach (['from', 'to'] as $end) {
                if ($def[$end] !== null) {
                    $this->assertContains($def[$end]['label'], $declaredLabels, "{$table}.{$end} targets undeclared label {$def[$end]['label']}");
                }
            }
        }
    }

    public function test_every_declared_resolver_is_a_real_method_on_the_projector(): void
    {
        $reflection = new \ReflectionClass(G2gGraphProjector::class);

        foreach (GraphSchema::edges() as $table => $def) {
            if ($def['resolver'] !== null) {
                $this->assertTrue($reflection->hasMethod($def['resolver']), "{$table} declares resolver '{$def['resolver']}' which G2gGraphProjector does not implement");
            }
        }
    }

    public function test_an_edge_with_no_resolver_declares_both_endpoints(): void
    {
        foreach (GraphSchema::edges() as $table => $def) {
            if ($def['resolver'] === null) {
                $this->assertNotNull($def['from'], "{$table} has no resolver and no 'from' endpoint");
                $this->assertNotNull($def['to'], "{$table} has no resolver and no 'to' endpoint");
            }
        }
    }

    public function test_the_five_kasba_tables_each_map_to_a_distinct_type(): void
    {
        $types = array_filter([
            GraphSchema::kasbaTypeFor('s_users_skills'),
            GraphSchema::kasbaTypeFor('s_user_knowledge'),
            GraphSchema::kasbaTypeFor('s_user_ability'),
            GraphSchema::kasbaTypeFor('s_user_attitude'),
            GraphSchema::kasbaTypeFor('s_user_behaviour'),
        ]);

        $this->assertCount(5, $types);
        $this->assertCount(5, array_unique($types), 'two KASBA tables must not share a type literal');
        $this->assertNull(GraphSchema::kasbaTypeFor('competency'), 'a non-KASBA table must not resolve to a type');
    }
}
