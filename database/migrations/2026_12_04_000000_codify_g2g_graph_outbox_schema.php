<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Codifies live production schema that was created directly against the
 * database (not through a migration) during earlier work on this exact
 * Knowledge Graph initiative: the `g2g_graph_outbox` transactional outbox,
 * `g2g_graph_backfill_state` backfill-progress tracker, and 144 AFTER
 * INSERT/UPDATE/DELETE triggers (`g2g_kg_<table>_ai/au/ad`) on 48 source
 * tables that feed the outbox. None of this existed in git history before
 * this migration — verified by `git log`/`git grep` across the whole repo
 * history finding zero matches for any of these names.
 *
 * This migration *describes* what is already live rather than creating it
 * fresh: every statement is idempotent (`IF NOT EXISTS` / `DROP ... IF
 * EXISTS` before `CREATE`), so running it against the database that already
 * has this schema is a no-op, and running it against a fresh environment
 * (staging, DR, a new dev machine) reproduces exactly the same triggers that
 * are live today — including each UPDATE trigger's own hand-picked list of
 * watched columns, which differs per table and must not be "simplified" into
 * one generic template (a generic "fire on ANY column change" trigger would
 * fire far more often than these do, e.g. on an updated_at-only touch).
 *
 * The exact trigger bodies below were captured verbatim via
 * `SHOW CREATE TRIGGER` / `mysqldump --triggers --no-data --no-create-info`
 * against the live `hp_erp` database on 2026-12-04, with the DEFINER clause
 * stripped (so it runs as whichever user applies the migration, not a
 * hardcoded `dev_db`@`%` that may not exist in every environment).
 */
return new class extends Migration
{
    /** @var array<string, string> trigger name => exact CREATE TRIGGER statement (no DEFINER clause) */
    private const TRIGGERS = [
            'g2g_kg_agentic_agents_ai' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_ai` AFTER INSERT ON `agentic_agents`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'agentic_agents\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_agentic_agents_au' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_au` AFTER UPDATE ON `agentic_agents`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'agentic_agents\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_agentic_agents_ad' => 'CREATE  TRIGGER `g2g_kg_agentic_agents_ad` AFTER DELETE ON `agentic_agents`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'agentic_agents\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_ai' => 'CREATE  TRIGGER `g2g_kg_competency_ai` AFTER INSERT ON `competency`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_au' => 'CREATE  TRIGGER `g2g_kg_competency_au` AFTER UPDATE ON `competency`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`framework_id` <=> NEW.`framework_id`) OR NOT (OLD.`code` <=> NEW.`code`) OR NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`competency_type` <=> NEW.`competency_type`) OR NOT (OLD.`criticality` <=> NEW.`criticality`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`approve_status` <=> NEW.`approve_status`) OR NOT (OLD.`version` <=> NEW.`version`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_ad' => 'CREATE  TRIGGER `g2g_kg_competency_ad` AFTER DELETE ON `competency`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'competency\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_item_ai' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_ai` AFTER INSERT ON `competency_kasba_item`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_kasba_item\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_item_au' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_au` AFTER UPDATE ON `competency_kasba_item`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`kasba_type` <=> NEW.`kasba_type`) OR NOT (OLD.`item_id` <=> NEW.`item_id`) OR NOT (OLD.`weight` <=> NEW.`weight`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_kasba_item\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_item_ad' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_item_ad` AFTER DELETE ON `competency_kasba_item`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'competency_kasba_item\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_rating_ai' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_ai` AFTER INSERT ON `competency_kasba_rating`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_kasba_rating\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_rating_au' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_au` AFTER UPDATE ON `competency_kasba_rating`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`kasba_item_id` <=> NEW.`kasba_item_id`) OR NOT (OLD.`kasba_type` <=> NEW.`kasba_type`) OR NOT (OLD.`item_id` <=> NEW.`item_id`) OR NOT (OLD.`rating` <=> NEW.`rating`) OR NOT (OLD.`source` <=> NEW.`source`) OR NOT (OLD.`rated_at` <=> NEW.`rated_at`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_kasba_rating\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_kasba_rating_ad' => 'CREATE  TRIGGER `g2g_kg_competency_kasba_rating_ad` AFTER DELETE ON `competency_kasba_rating`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'competency_kasba_rating\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_proficiency_levels_ai' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_ai` AFTER INSERT ON `competency_proficiency_levels`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_proficiency_levels\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_proficiency_levels_au' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_au` AFTER UPDATE ON `competency_proficiency_levels`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`level` <=> NEW.`level`) OR NOT (OLD.`descriptor` <=> NEW.`descriptor`) OR NOT (OLD.`indicators` <=> NEW.`indicators`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'competency_proficiency_levels\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_competency_proficiency_levels_ad' => 'CREATE  TRIGGER `g2g_kg_competency_proficiency_levels_ad` AFTER DELETE ON `competency_proficiency_levels`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'competency_proficiency_levels\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_course_competency_map_ai' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_ai` AFTER INSERT ON `course_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'course_competency_map\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_course_competency_map_au' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_au` AFTER UPDATE ON `course_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`course_id` <=> NEW.`course_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`proficiency_level` <=> NEW.`proficiency_level`) OR NOT (OLD.`is_primary` <=> NEW.`is_primary`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'course_competency_map\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_course_competency_map_ad' => 'CREATE  TRIGGER `g2g_kg_course_competency_map_ad` AFTER DELETE ON `course_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'course_competency_map\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_campaigns_ai' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_ai` AFTER INSERT ON `crm_campaigns`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_campaigns\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_campaigns_au' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_au` AFTER UPDATE ON `crm_campaigns`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`campaign_type` <=> NEW.`campaign_type`) OR NOT (OLD.`campaign_status` <=> NEW.`campaign_status`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_campaigns\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_campaigns_ad' => 'CREATE  TRIGGER `g2g_kg_crm_campaigns_ad` AFTER DELETE ON `crm_campaigns`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_campaigns\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_contacts_ai' => 'CREATE  TRIGGER `g2g_kg_crm_contacts_ai` AFTER INSERT ON `crm_contacts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_contacts\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_contacts_au' => 'CREATE  TRIGGER `g2g_kg_crm_contacts_au` AFTER UPDATE ON `crm_contacts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`organization_id` <=> NEW.`organization_id`) OR NOT (OLD.`first_name` <=> NEW.`first_name`) OR NOT (OLD.`last_name` <=> NEW.`last_name`) OR NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`consent_status` <=> NEW.`consent_status`) OR NOT (OLD.`is_primary` <=> NEW.`is_primary`) OR NOT (OLD.`reports_to_id` <=> NEW.`reports_to_id`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_contacts\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_contacts_ad' => 'CREATE  TRIGGER `g2g_kg_crm_contacts_ad` AFTER DELETE ON `crm_contacts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_contacts\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_invoices_ai' => 'CREATE  TRIGGER `g2g_kg_crm_invoices_ai` AFTER INSERT ON `crm_invoices`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_invoices\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_invoices_au' => 'CREATE  TRIGGER `g2g_kg_crm_invoices_au` AFTER UPDATE ON `crm_invoices`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`invoice_no` <=> NEW.`invoice_no`) OR NOT (OLD.`subject` <=> NEW.`subject`) OR NOT (OLD.`sales_order_id` <=> NEW.`sales_order_id`) OR NOT (OLD.`organization_id` <=> NEW.`organization_id`) OR NOT (OLD.`invoice_stage` <=> NEW.`invoice_stage`) OR NOT (OLD.`total` <=> NEW.`total`) OR NOT (OLD.`amount_paid` <=> NEW.`amount_paid`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_invoices\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_invoices_ad' => 'CREATE  TRIGGER `g2g_kg_crm_invoices_ad` AFTER DELETE ON `crm_invoices`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_invoices\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_leads_ai' => 'CREATE  TRIGGER `g2g_kg_crm_leads_ai` AFTER INSERT ON `crm_leads`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_leads\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_leads_au' => 'CREATE  TRIGGER `g2g_kg_crm_leads_au` AFTER UPDATE ON `crm_leads`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`first_name` <=> NEW.`first_name`) OR NOT (OLD.`last_name` <=> NEW.`last_name`) OR NOT (OLD.`company` <=> NEW.`company`) OR NOT (OLD.`lead_status` <=> NEW.`lead_status`) OR NOT (OLD.`lifecycle_status` <=> NEW.`lifecycle_status`) OR NOT (OLD.`lead_score` <=> NEW.`lead_score`) OR NOT (OLD.`converted_organization_id` <=> NEW.`converted_organization_id`) OR NOT (OLD.`converted_contact_id` <=> NEW.`converted_contact_id`) OR NOT (OLD.`converted_opportunity_id` <=> NEW.`converted_opportunity_id`) OR NOT (OLD.`campaign_id` <=> NEW.`campaign_id`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_leads\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_leads_ad' => 'CREATE  TRIGGER `g2g_kg_crm_leads_ad` AFTER DELETE ON `crm_leads`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_leads\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_opportunities_ai' => 'CREATE  TRIGGER `g2g_kg_crm_opportunities_ai` AFTER INSERT ON `crm_opportunities`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_opportunities\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_opportunities_au' => 'CREATE  TRIGGER `g2g_kg_crm_opportunities_au` AFTER UPDATE ON `crm_opportunities`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`organization_id` <=> NEW.`organization_id`) OR NOT (OLD.`campaign_id` <=> NEW.`campaign_id`) OR NOT (OLD.`sales_stage` <=> NEW.`sales_stage`) OR NOT (OLD.`amount` <=> NEW.`amount`) OR NOT (OLD.`currency` <=> NEW.`currency`) OR NOT (OLD.`closing_date` <=> NEW.`closing_date`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_opportunities\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_opportunities_ad' => 'CREATE  TRIGGER `g2g_kg_crm_opportunities_ad` AFTER DELETE ON `crm_opportunities`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_opportunities\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_organizations_ai' => 'CREATE  TRIGGER `g2g_kg_crm_organizations_ai` AFTER INSERT ON `crm_organizations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_organizations\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_organizations_au' => 'CREATE  TRIGGER `g2g_kg_crm_organizations_au` AFTER UPDATE ON `crm_organizations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`parent_id` <=> NEW.`parent_id`) OR NOT (OLD.`account_type` <=> NEW.`account_type`) OR NOT (OLD.`industry` <=> NEW.`industry`) OR NOT (OLD.`rating` <=> NEW.`rating`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_organizations\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_organizations_ad' => 'CREATE  TRIGGER `g2g_kg_crm_organizations_ad` AFTER DELETE ON `crm_organizations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_organizations\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_quotes_ai' => 'CREATE  TRIGGER `g2g_kg_crm_quotes_ai` AFTER INSERT ON `crm_quotes`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_quotes\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_quotes_au' => 'CREATE  TRIGGER `g2g_kg_crm_quotes_au` AFTER UPDATE ON `crm_quotes`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`quote_no` <=> NEW.`quote_no`) OR NOT (OLD.`subject` <=> NEW.`subject`) OR NOT (OLD.`organization_id` <=> NEW.`organization_id`) OR NOT (OLD.`opportunity_id` <=> NEW.`opportunity_id`) OR NOT (OLD.`quote_stage` <=> NEW.`quote_stage`) OR NOT (OLD.`total` <=> NEW.`total`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_quotes\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_quotes_ad' => 'CREATE  TRIGGER `g2g_kg_crm_quotes_ad` AFTER DELETE ON `crm_quotes`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_quotes\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_sales_orders_ai' => 'CREATE  TRIGGER `g2g_kg_crm_sales_orders_ai` AFTER INSERT ON `crm_sales_orders`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_sales_orders\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_sales_orders_au' => 'CREATE  TRIGGER `g2g_kg_crm_sales_orders_au` AFTER UPDATE ON `crm_sales_orders`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`so_no` <=> NEW.`so_no`) OR NOT (OLD.`subject` <=> NEW.`subject`) OR NOT (OLD.`organization_id` <=> NEW.`organization_id`) OR NOT (OLD.`opportunity_id` <=> NEW.`opportunity_id`) OR NOT (OLD.`quote_id` <=> NEW.`quote_id`) OR NOT (OLD.`so_stage` <=> NEW.`so_stage`) OR NOT (OLD.`total` <=> NEW.`total`) OR NOT (OLD.`assigned_to` <=> NEW.`assigned_to`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_sales_orders\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_sales_orders_ad' => 'CREATE  TRIGGER `g2g_kg_crm_sales_orders_ad` AFTER DELETE ON `crm_sales_orders`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_sales_orders\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_signal_inbox_ai' => 'CREATE  TRIGGER `g2g_kg_crm_signal_inbox_ai` AFTER INSERT ON `crm_signal_inbox`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_signal_inbox\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_signal_inbox_au' => 'CREATE  TRIGGER `g2g_kg_crm_signal_inbox_au` AFTER UPDATE ON `crm_signal_inbox`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`classification` <=> NEW.`classification`) OR NOT (OLD.`relevance_score` <=> NEW.`relevance_score`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`source_name` <=> NEW.`source_name`) OR NOT (OLD.`linked_account_id` <=> NEW.`linked_account_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'crm_signal_inbox\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_crm_signal_inbox_ad' => 'CREATE  TRIGGER `g2g_kg_crm_signal_inbox_ad` AFTER DELETE ON `crm_signal_inbox`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'crm_signal_inbox\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_accounts_ai' => 'CREATE  TRIGGER `g2g_kg_gtm_accounts_ai` AFTER INSERT ON `gtm_accounts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'gtm_accounts\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_accounts_au' => 'CREATE  TRIGGER `g2g_kg_gtm_accounts_au` AFTER UPDATE ON `gtm_accounts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`crm_organization_id` <=> NEW.`crm_organization_id`) OR NOT (OLD.`stage` <=> NEW.`stage`) OR NOT (OLD.`icp_fit_score` <=> NEW.`icp_fit_score`) OR NOT (OLD.`owner_user_id` <=> NEW.`owner_user_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'gtm_accounts\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_accounts_ad' => 'CREATE  TRIGGER `g2g_kg_gtm_accounts_ad` AFTER DELETE ON `gtm_accounts`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'gtm_accounts\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_deals_ai' => 'CREATE  TRIGGER `g2g_kg_gtm_deals_ai` AFTER INSERT ON `gtm_deals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'gtm_deals\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_deals_au' => 'CREATE  TRIGGER `g2g_kg_gtm_deals_au` AFTER UPDATE ON `gtm_deals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`account_id` <=> NEW.`account_id`) OR NOT (OLD.`stage` <=> NEW.`stage`) OR NOT (OLD.`amount` <=> NEW.`amount`) OR NOT (OLD.`owner_user_id` <=> NEW.`owner_user_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'gtm_deals\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_gtm_deals_ad' => 'CREATE  TRIGGER `g2g_kg_gtm_deals_ad` AFTER DELETE ON `gtm_deals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'gtm_deals\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_departments_ai' => 'CREATE  TRIGGER `g2g_kg_hrms_departments_ai` AFTER INSERT ON `hrms_departments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'hrms_departments\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_departments_au' => 'CREATE  TRIGGER `g2g_kg_hrms_departments_au` AFTER UPDATE ON `hrms_departments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`department` <=> NEW.`department`) OR NOT (OLD.`parent_id` <=> NEW.`parent_id`) OR NOT (OLD.`head_user_id` <=> NEW.`head_user_id`) OR NOT (OLD.`code` <=> NEW.`code`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'hrms_departments\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_departments_ad' => 'CREATE  TRIGGER `g2g_kg_hrms_departments_ad` AFTER DELETE ON `hrms_departments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'hrms_departments\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_emp_leaves_ai' => 'CREATE  TRIGGER `g2g_kg_hrms_emp_leaves_ai` AFTER INSERT ON `hrms_emp_leaves`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'hrms_emp_leaves\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_emp_leaves_au' => 'CREATE  TRIGGER `g2g_kg_hrms_emp_leaves_au` AFTER UPDATE ON `hrms_emp_leaves`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`department_id` <=> NEW.`department_id`) OR NOT (OLD.`from_date` <=> NEW.`from_date`) OR NOT (OLD.`to_date` <=> NEW.`to_date`) OR NOT (OLD.`chargeable_days` <=> NEW.`chargeable_days`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'hrms_emp_leaves\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_hrms_emp_leaves_ad' => 'CREATE  TRIGGER `g2g_kg_hrms_emp_leaves_ad` AFTER DELETE ON `hrms_emp_leaves`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'hrms_emp_leaves\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_competency_map_ai' => 'CREATE  TRIGGER `g2g_kg_jobrole_competency_map_ai` AFTER INSERT ON `jobrole_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'jobrole_competency_map\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_competency_map_au' => 'CREATE  TRIGGER `g2g_kg_jobrole_competency_map_au` AFTER UPDATE ON `jobrole_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`required_proficiency` <=> NEW.`required_proficiency`) OR NOT (OLD.`is_mandatory` <=> NEW.`is_mandatory`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'jobrole_competency_map\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_competency_map_ad' => 'CREATE  TRIGGER `g2g_kg_jobrole_competency_map_ad` AFTER DELETE ON `jobrole_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'jobrole_competency_map\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_task_competency_map_ai' => 'CREATE  TRIGGER `g2g_kg_jobrole_task_competency_map_ai` AFTER INSERT ON `jobrole_task_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'jobrole_task_competency_map\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_task_competency_map_au' => 'CREATE  TRIGGER `g2g_kg_jobrole_task_competency_map_au` AFTER UPDATE ON `jobrole_task_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`jobrole_task_id` <=> NEW.`jobrole_task_id`) OR NOT (OLD.`user_jobrole_task_id` <=> NEW.`user_jobrole_task_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'jobrole_task_competency_map\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_jobrole_task_competency_map_ad' => 'CREATE  TRIGGER `g2g_kg_jobrole_task_competency_map_ad` AFTER DELETE ON `jobrole_task_competency_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'jobrole_task_competency_map\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_assignments_ai' => 'CREATE  TRIGGER `g2g_kg_lms_assignments_ai` AFTER INSERT ON `lms_assignments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_assignments\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_assignments_au' => 'CREATE  TRIGGER `g2g_kg_lms_assignments_au` AFTER UPDATE ON `lms_assignments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`course_id` <=> NEW.`course_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`assignment_type` <=> NEW.`assignment_type`) OR NOT (OLD.`source` <=> NEW.`source`) OR NOT (OLD.`development_plan_id` <=> NEW.`development_plan_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_assignments\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_assignments_ad' => 'CREATE  TRIGGER `g2g_kg_lms_assignments_ad` AFTER DELETE ON `lms_assignments`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'lms_assignments\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_course_enroll_ai' => 'CREATE  TRIGGER `g2g_kg_lms_course_enroll_ai` AFTER INSERT ON `lms_course_enroll`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_course_enroll\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_course_enroll_au' => 'CREATE  TRIGGER `g2g_kg_lms_course_enroll_au` AFTER UPDATE ON `lms_course_enroll`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`course_id` <=> NEW.`course_id`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`start_date` <=> NEW.`start_date`) OR NOT (OLD.`end_date` <=> NEW.`end_date`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_course_enroll\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_course_enroll_ad' => 'CREATE  TRIGGER `g2g_kg_lms_course_enroll_ad` AFTER DELETE ON `lms_course_enroll`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'lms_course_enroll\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_session_registrations_ai' => 'CREATE  TRIGGER `g2g_kg_lms_session_registrations_ai` AFTER INSERT ON `lms_session_registrations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_session_registrations\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_session_registrations_au' => 'CREATE  TRIGGER `g2g_kg_lms_session_registrations_au` AFTER UPDATE ON `lms_session_registrations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`session_id` <=> NEW.`session_id`) OR NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_session_registrations\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_session_registrations_ad' => 'CREATE  TRIGGER `g2g_kg_lms_session_registrations_ad` AFTER DELETE ON `lms_session_registrations`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'lms_session_registrations\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_virtual_classroom_ai' => 'CREATE  TRIGGER `g2g_kg_lms_virtual_classroom_ai` AFTER INSERT ON `lms_virtual_classroom`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_virtual_classroom\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_virtual_classroom_au' => 'CREATE  TRIGGER `g2g_kg_lms_virtual_classroom_au` AFTER UPDATE ON `lms_virtual_classroom`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`room_name` <=> NEW.`room_name`) OR NOT (OLD.`session_type` <=> NEW.`session_type`) OR NOT (OLD.`course_id` <=> NEW.`course_id`) OR NOT (OLD.`trainer_id` <=> NEW.`trainer_id`) OR NOT (OLD.`event_date` <=> NEW.`event_date`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'lms_virtual_classroom\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_lms_virtual_classroom_ad' => 'CREATE  TRIGGER `g2g_kg_lms_virtual_classroom_ad` AFTER DELETE ON `lms_virtual_classroom`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'lms_virtual_classroom\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_org_details_ai' => 'CREATE  TRIGGER `g2g_kg_org_details_ai` AFTER INSERT ON `org_details`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'org_details\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_org_details_au' => 'CREATE  TRIGGER `g2g_kg_org_details_au` AFTER UPDATE ON `org_details`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`legal_name` <=> NEW.`legal_name`) OR NOT (OLD.`organization_type` <=> NEW.`organization_type`) OR NOT (OLD.`industry` <=> NEW.`industry`) OR NOT (OLD.`employee_count` <=> NEW.`employee_count`) OR NOT (OLD.`website` <=> NEW.`website`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'org_details\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_org_details_ad' => 'CREATE  TRIGGER `g2g_kg_org_details_ad` AFTER DELETE ON `org_details`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'org_details\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_framework_items_ai' => 'CREATE  TRIGGER `g2g_kg_s_competency_framework_items_ai` AFTER INSERT ON `s_competency_framework_items`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_competency_framework_items\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_framework_items_au' => 'CREATE  TRIGGER `g2g_kg_s_competency_framework_items_au` AFTER UPDATE ON `s_competency_framework_items`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`framework_id` <=> NEW.`framework_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`required_proficiency` <=> NEW.`required_proficiency`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_competency_framework_items\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_framework_items_ad' => 'CREATE  TRIGGER `g2g_kg_s_competency_framework_items_ad` AFTER DELETE ON `s_competency_framework_items`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_competency_framework_items\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_frameworks_ai' => 'CREATE  TRIGGER `g2g_kg_s_competency_frameworks_ai` AFTER INSERT ON `s_competency_frameworks`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_competency_frameworks\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_frameworks_au' => 'CREATE  TRIGGER `g2g_kg_s_competency_frameworks_au` AFTER UPDATE ON `s_competency_frameworks`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`version` <=> NEW.`version`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`department_id` <=> NEW.`department_id`) OR NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_competency_frameworks\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_competency_frameworks_ad' => 'CREATE  TRIGGER `g2g_kg_s_competency_frameworks_ad` AFTER DELETE ON `s_competency_frameworks`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_competency_frameworks\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pool_members_ai' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pool_members_ai` AFTER INSERT ON `s_mobility_talent_pool_members`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NULL, \'s_mobility_talent_pool_members\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pool_members_au' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pool_members_au` AFTER UPDATE ON `s_mobility_talent_pool_members`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`pool_id` <=> NEW.`pool_id`) OR NOT (OLD.`user_id` <=> NEW.`user_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NULL, \'s_mobility_talent_pool_members\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pool_members_ad' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pool_members_ad` AFTER DELETE ON `s_mobility_talent_pool_members`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NULL, \'s_mobility_talent_pool_members\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pools_ai' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pools_ai` AFTER INSERT ON `s_mobility_talent_pools`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_mobility_talent_pools\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pools_au' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pools_au` AFTER UPDATE ON `s_mobility_talent_pools`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_mobility_talent_pools\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_mobility_talent_pools_ad' => 'CREATE  TRIGGER `g2g_kg_s_mobility_talent_pools_ad` AFTER DELETE ON `s_mobility_talent_pools`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_mobility_talent_pools\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_goals_ai' => 'CREATE  TRIGGER `g2g_kg_s_performance_goals_ai` AFTER INSERT ON `s_performance_goals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_performance_goals\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_goals_au' => 'CREATE  TRIGGER `g2g_kg_s_performance_goals_au` AFTER UPDATE ON `s_performance_goals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`competency_id` <=> NEW.`competency_id`) OR NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`progress` <=> NEW.`progress`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_performance_goals\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_goals_ad' => 'CREATE  TRIGGER `g2g_kg_s_performance_goals_ad` AFTER DELETE ON `s_performance_goals`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_performance_goals\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_reviews_ai' => 'CREATE  TRIGGER `g2g_kg_s_performance_reviews_ai` AFTER INSERT ON `s_performance_reviews`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_performance_reviews\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_reviews_au' => 'CREATE  TRIGGER `g2g_kg_s_performance_reviews_au` AFTER UPDATE ON `s_performance_reviews`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`user_id` <=> NEW.`user_id`) OR NOT (OLD.`manager_id` <=> NEW.`manager_id`) OR NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`stage` <=> NEW.`stage`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`overall_rating` <=> NEW.`overall_rating`) OR NOT (OLD.`potential_rating` <=> NEW.`potential_rating`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_performance_reviews\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_performance_reviews_ad' => 'CREATE  TRIGGER `g2g_kg_s_performance_reviews_ad` AFTER DELETE ON `s_performance_reviews`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_performance_reviews\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_ability_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_ability_ai` AFTER INSERT ON `s_user_ability`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_ability\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_ability_au' => 'CREATE  TRIGGER `g2g_kg_s_user_ability_au` AFTER UPDATE ON `s_user_ability`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`sub_category` <=> NEW.`sub_category`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_ability\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_ability_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_ability_ad` AFTER DELETE ON `s_user_ability`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_ability\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_attitude_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_attitude_ai` AFTER INSERT ON `s_user_attitude`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_attitude\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_attitude_au' => 'CREATE  TRIGGER `g2g_kg_s_user_attitude_au` AFTER UPDATE ON `s_user_attitude`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`sub_category` <=> NEW.`sub_category`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_attitude\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_attitude_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_attitude_ad` AFTER DELETE ON `s_user_attitude`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_attitude\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_behaviour_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_behaviour_ai` AFTER INSERT ON `s_user_behaviour`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_behaviour\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_behaviour_au' => 'CREATE  TRIGGER `g2g_kg_s_user_behaviour_au` AFTER UPDATE ON `s_user_behaviour`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`sub_category` <=> NEW.`sub_category`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_behaviour\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_behaviour_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_behaviour_ad` AFTER DELETE ON `s_user_behaviour`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_behaviour\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_ai` AFTER INSERT ON `s_user_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_jobrole\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_au' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_au` AFTER UPDATE ON `s_user_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`jobrole` <=> NEW.`jobrole`) OR NOT (OLD.`department_id` <=> NEW.`department_id`) OR NOT (OLD.`jobrole_category` <=> NEW.`jobrole_category`) OR NOT (OLD.`job_level` <=> NEW.`job_level`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`catalogue_jobrole_id` <=> NEW.`catalogue_jobrole_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_jobrole\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_ad` AFTER DELETE ON `s_user_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_jobrole\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_task_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_task_ai` AFTER INSERT ON `s_user_jobrole_task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_jobrole_task\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_task_au' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_task_au` AFTER UPDATE ON `s_user_jobrole_task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`task` <=> NEW.`task`) OR NOT (OLD.`critical_work_function` <=> NEW.`critical_work_function`) OR NOT (OLD.`task_type` <=> NEW.`task_type`) OR NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`catalogue_task_id` <=> NEW.`catalogue_task_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_jobrole_task\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_jobrole_task_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_jobrole_task_ad` AFTER DELETE ON `s_user_jobrole_task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_jobrole_task\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_knowledge_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_knowledge_ai` AFTER INSERT ON `s_user_knowledge`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_knowledge\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_knowledge_au' => 'CREATE  TRIGGER `g2g_kg_s_user_knowledge_au` AFTER UPDATE ON `s_user_knowledge`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`sub_category` <=> NEW.`sub_category`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_knowledge\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_knowledge_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_knowledge_ad` AFTER DELETE ON `s_user_knowledge`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_knowledge\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_skill_jobrole_ai' => 'CREATE  TRIGGER `g2g_kg_s_user_skill_jobrole_ai` AFTER INSERT ON `s_user_skill_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_skill_jobrole\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_skill_jobrole_au' => 'CREATE  TRIGGER `g2g_kg_s_user_skill_jobrole_au` AFTER UPDATE ON `s_user_skill_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`skill_id` <=> NEW.`skill_id`) OR NOT (OLD.`proficiency_level` <=> NEW.`proficiency_level`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_user_skill_jobrole\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_user_skill_jobrole_ad' => 'CREATE  TRIGGER `g2g_kg_s_user_skill_jobrole_ad` AFTER DELETE ON `s_user_skill_jobrole`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_user_skill_jobrole\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_users_skills_ai' => 'CREATE  TRIGGER `g2g_kg_s_users_skills_ai` AFTER INSERT ON `s_users_skills`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_users_skills\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_users_skills_au' => 'CREATE  TRIGGER `g2g_kg_s_users_skills_au` AFTER UPDATE ON `s_users_skills`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`category` <=> NEW.`category`) OR NOT (OLD.`sub_category` <=> NEW.`sub_category`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`approve_status` <=> NEW.`approve_status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'s_users_skills\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_s_users_skills_ad' => 'CREATE  TRIGGER `g2g_kg_s_users_skills_ad` AFTER DELETE ON `s_users_skills`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'s_users_skills\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_school_setup_ai' => 'CREATE  TRIGGER `g2g_kg_school_setup_ai` AFTER INSERT ON `school_setup`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`id`, \'school_setup\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_school_setup_au' => 'CREATE  TRIGGER `g2g_kg_school_setup_au` AFTER UPDATE ON `school_setup`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`SchoolName` <=> NEW.`SchoolName`) OR NOT (OLD.`ShortCode` <=> NEW.`ShortCode`) OR NOT (OLD.`Email` <=> NEW.`Email`) OR NOT (OLD.`institute_type` <=> NEW.`institute_type`) OR NOT (OLD.`parent_sub_institute_id` <=> NEW.`parent_sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`id`, \'school_setup\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_school_setup_ad' => 'CREATE  TRIGGER `g2g_kg_school_setup_ad` AFTER DELETE ON `school_setup`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`id`, \'school_setup\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_sub_std_map_ai' => 'CREATE  TRIGGER `g2g_kg_sub_std_map_ai` AFTER INSERT ON `sub_std_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'sub_std_map\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_sub_std_map_au' => 'CREATE  TRIGGER `g2g_kg_sub_std_map_au` AFTER UPDATE ON `sub_std_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`display_name` <=> NEW.`display_name`) OR NOT (OLD.`subject_code` <=> NEW.`subject_code`) OR NOT (OLD.`subject_category` <=> NEW.`subject_category`) OR NOT (OLD.`standard_id` <=> NEW.`standard_id`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'sub_std_map\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_sub_std_map_ad' => 'CREATE  TRIGGER `g2g_kg_sub_std_map_ad` AFTER DELETE ON `sub_std_map`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'sub_std_map\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_applications_ai' => 'CREATE  TRIGGER `g2g_kg_talent_job_applications_ai` AFTER INSERT ON `talent_job_applications`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_job_applications\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_applications_au' => 'CREATE  TRIGGER `g2g_kg_talent_job_applications_au` AFTER UPDATE ON `talent_job_applications`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`job_id` <=> NEW.`job_id`) OR NOT (OLD.`first_name` <=> NEW.`first_name`) OR NOT (OLD.`last_name` <=> NEW.`last_name`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`applied_date` <=> NEW.`applied_date`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_job_applications\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_applications_ad' => 'CREATE  TRIGGER `g2g_kg_talent_job_applications_ad` AFTER DELETE ON `talent_job_applications`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'talent_job_applications\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_postings_ai' => 'CREATE  TRIGGER `g2g_kg_talent_job_postings_ai` AFTER INSERT ON `talent_job_postings`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_job_postings\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_postings_au' => 'CREATE  TRIGGER `g2g_kg_talent_job_postings_au` AFTER UPDATE ON `talent_job_postings`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`title` <=> NEW.`title`) OR NOT (OLD.`department_id` <=> NEW.`department_id`) OR NOT (OLD.`jobrole_id` <=> NEW.`jobrole_id`) OR NOT (OLD.`employment_type` <=> NEW.`employment_type`) OR NOT (OLD.`work_mode` <=> NEW.`work_mode`) OR NOT (OLD.`priority_level` <=> NEW.`priority_level`) OR NOT (OLD.`positions` <=> NEW.`positions`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_job_postings\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_job_postings_ad' => 'CREATE  TRIGGER `g2g_kg_talent_job_postings_ad` AFTER DELETE ON `talent_job_postings`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'talent_job_postings\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_offers_ai' => 'CREATE  TRIGGER `g2g_kg_talent_offers_ai` AFTER INSERT ON `talent_offers`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_offers\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_offers_au' => 'CREATE  TRIGGER `g2g_kg_talent_offers_au` AFTER UPDATE ON `talent_offers`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`application_id` <=> NEW.`application_id`) OR NOT (OLD.`job_id` <=> NEW.`job_id`) OR NOT (OLD.`position` <=> NEW.`position`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`start_date` <=> NEW.`start_date`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'talent_offers\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_talent_offers_ad' => 'CREATE  TRIGGER `g2g_kg_talent_offers_ad` AFTER DELETE ON `talent_offers`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'talent_offers\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_task_ai' => 'CREATE  TRIGGER `g2g_kg_task_ai` AFTER INSERT ON `task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'task\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_task_au' => 'CREATE  TRIGGER `g2g_kg_task_au` AFTER UPDATE ON `task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`task_title` <=> NEW.`task_title`) OR NOT (OLD.`task_type` <=> NEW.`task_type`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`approve_status` <=> NEW.`approve_status`) OR NOT (OLD.`task_date` <=> NEW.`task_date`) OR NOT (OLD.`task_allocated_to` <=> NEW.`task_allocated_to`) OR NOT (OLD.`created_by` <=> NEW.`created_by`) OR NOT (OLD.`jobrole_task_id` <=> NEW.`jobrole_task_id`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'task\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_task_ad' => 'CREATE  TRIGGER `g2g_kg_task_ad` AFTER DELETE ON `task`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'task\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluser_ai' => 'CREATE  TRIGGER `g2g_kg_tbluser_ai` AFTER INSERT ON `tbluser`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'tbluser\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluser_au' => 'CREATE  TRIGGER `g2g_kg_tbluser_au` AFTER UPDATE ON `tbluser`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`first_name` <=> NEW.`first_name`) OR NOT (OLD.`middle_name` <=> NEW.`middle_name`) OR NOT (OLD.`last_name` <=> NEW.`last_name`) OR NOT (OLD.`email` <=> NEW.`email`) OR NOT (OLD.`employee_no` <=> NEW.`employee_no`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`department_id` <=> NEW.`department_id`) OR NOT (OLD.`jobtitle_id` <=> NEW.`jobtitle_id`) OR NOT (OLD.`user_profile_id` <=> NEW.`user_profile_id`) OR NOT (OLD.`reporting_manager_id` <=> NEW.`reporting_manager_id`) OR NOT (OLD.`joined_date` <=> NEW.`joined_date`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'tbluser\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluser_ad' => 'CREATE  TRIGGER `g2g_kg_tbluser_ad` AFTER DELETE ON `tbluser`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'tbluser\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluserprofilemaster_ai' => 'CREATE  TRIGGER `g2g_kg_tbluserprofilemaster_ai` AFTER INSERT ON `tbluserprofilemaster`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'tbluserprofilemaster\', \'INSERT\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluserprofilemaster_au' => 'CREATE  TRIGGER `g2g_kg_tbluserprofilemaster_au` AFTER UPDATE ON `tbluserprofilemaster`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 AND (NOT (OLD.`name` <=> NEW.`name`) OR NOT (OLD.`role_key` <=> NEW.`role_key`) OR NOT (OLD.`data_scope` <=> NEW.`data_scope`) OR NOT (OLD.`status` <=> NEW.`status`) OR NOT (OLD.`sub_institute_id` <=> NEW.`sub_institute_id`) OR NOT (OLD.`deleted_at` <=> NEW.`deleted_at`)) THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (NEW.`sub_institute_id`, \'tbluserprofilemaster\', \'UPDATE\', NEW.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
            'g2g_kg_tbluserprofilemaster_ad' => 'CREATE  TRIGGER `g2g_kg_tbluserprofilemaster_ad` AFTER DELETE ON `tbluserprofilemaster`
                FOR EACH ROW
                BEGIN
                    IF COALESCE(@g2g_graph_sync_off, 0) = 0 THEN
                        INSERT INTO `g2g_graph_outbox` (`sub_institute_id`, `source_table`, `operation`, `record_id`, `status`, `attempts`, `created_at`)
                        VALUES (OLD.`sub_institute_id`, \'tbluserprofilemaster\', \'DELETE\', OLD.`id`, \'pending\', 0, NOW(3));
                    END IF;
                END',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('g2g_graph_outbox')) {
            Schema::create('g2g_graph_outbox', function ($table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->nullable();
                $table->string('source_table', 64);
                $table->enum('operation', ['INSERT', 'UPDATE', 'DELETE']);
                $table->unsignedBigInteger('record_id');
                $table->enum('status', ['pending', 'processing', 'done', 'failed', 'dead_letter'])->default('pending');
                $table->unsignedInteger('attempts')->default(0);
                $table->dateTime('next_retry_at')->nullable();
                $table->text('last_error')->nullable();
                $table->dateTime('created_at', 3);
                $table->dateTime('processed_at', 3)->nullable();

                $table->index(['status', 'next_retry_at', 'id'], 'idx_g2g_outbox_drain');
                $table->index(['source_table', 'record_id', 'status'], 'idx_g2g_outbox_entity');
                $table->index(['sub_institute_id', 'status'], 'idx_g2g_outbox_tenant');
            });
        }

        if (! Schema::hasTable('g2g_graph_backfill_state')) {
            Schema::create('g2g_graph_backfill_state', function ($table) {
                $table->id();
                $table->string('source_table', 64)->unique('uq_g2g_backfill_table');
                $table->unsignedBigInteger('last_id')->default(0);
                $table->unsignedBigInteger('total_rows')->default(0);
                $table->unsignedBigInteger('processed_rows')->default(0);
                $table->unsignedBigInteger('failed_rows')->default(0);
                $table->enum('status', ['pending', 'running', 'completed', 'failed'])->default('pending');
                $table->text('last_error')->nullable();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                $table->dateTime('updated_at')->nullable();
            });
        }

        foreach (self::TRIGGERS as $name => $createSql) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");
            DB::unprepared($createSql);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TRIGGERS) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");
        }

        // Tables are intentionally NOT dropped on rollback: g2g_graph_outbox
        // may already hold real pending change events (production had 206 at
        // audit time) and g2g_graph_backfill_state holds real backfill
        // progress history. Losing either silently on a routine rollback
        // would be far worse than leaving two empty-when-unused tables
        // behind. Drop them explicitly and deliberately if truly needed.
    }
};
