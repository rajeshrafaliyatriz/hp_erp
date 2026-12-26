<?php

/**
 * CRM (sales and marketing, GTM, product portfolio, identities, agent studio): the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what
 * each key means). The events are the types of `../Catalogue/Crm.php`. No controller is edited.
 *
 * NOT declared, on purpose, because the controller already writes its own event (the floor stays silent for such a request, so a declaration would only be noise):
 *   the update/delete/stage/payment routes of leads, contacts, organizations, opportunities, quotes, sales orders, invoices, products, campaigns and assets (`recordCrmAudit`, `SalesEvents`),
 *   every route of a contact (bulk, merge, transfer, primary), lead create/import/convert (`LeadFactory`, `LeadConverter`), the GTM deal/outreach/playbook/segment/suppression/workflow
 *   routes (`GtmAudit`), the workflow-run decisions (`WorkflowEngine`), the product master (`ProductWriteAudit`, `ProductChangeEvents`), the agent gateway (`AgentEvents`).
 * Left generic, with the reason: `POST api/crm/ai-chat` (a chat, writes no business record), `POST api/gtm/workflows/recipes/{key}/install` (re-adding a recipe that already exists answers 200
 * and would be worded as an install), the public webhooks and the public lead form (no signed-in person), and the `api/gtm/agents/{slug}/run` / `api/agent/*` runs (written by their services).
 *
 * Declared but NEVER executed by the oracle, because they send something or call a paid model: email compose and bulk send, SMS and WhatsApp send and bulk send, the three CRM agents,
 * the agent studio's run / workflow run / reflection / tool routes.
 */

$tenant = 'sub_institute_id';
$org = ['table' => 'crm_organizations', 'tenant' => $tenant, 'label' => ['name']];
$lead = ['table' => 'crm_leads', 'tenant' => $tenant, 'label' => ['first_name', 'last_name']];
$contact = ['table' => 'crm_contacts', 'tenant' => $tenant, 'label' => ['first_name', 'last_name']];
$opp = ['table' => 'crm_opportunities', 'tenant' => $tenant, 'label' => ['name']];
$quote = ['table' => 'crm_quotes', 'tenant' => $tenant, 'label' => ['subject']];
$salesOrder = ['table' => 'crm_sales_orders', 'tenant' => $tenant, 'label' => ['subject']];
$invoice = ['table' => 'crm_invoices', 'tenant' => $tenant, 'label' => ['subject']];
$product = ['table' => 'crm_products', 'tenant' => $tenant, 'label' => ['name']];
$campaign = ['table' => 'crm_campaigns', 'tenant' => $tenant, 'label' => ['name']];
$asset = ['table' => 'crm_assets', 'tenant' => $tenant, 'label' => ['asset_name']];
$template = ['table' => 'crm_email_templates', 'tenant' => $tenant, 'label' => ['name']];
$tax = ['table' => 'crm_tax_rates', 'tenant' => $tenant, 'label' => ['name']];
$scoring = ['table' => 'crm_lead_scoring_rules', 'tenant' => $tenant, 'label' => ['field_key']];
$view = ['table' => 'crm_saved_views', 'tenant' => $tenant, 'label' => ['name']];
$inbox = ['table' => 'crm_signal_inbox', 'tenant' => $tenant, 'label' => ['title']];
$topic = ['table' => 'crm_signal_topics', 'tenant' => $tenant, 'label' => ['name']];
$gtmCampaign = ['table' => 'gtm_campaigns', 'tenant' => $tenant, 'label' => ['name']];
$offer = ['table' => 'g2g_product_offers', 'tenant' => $tenant, 'label' => ['name']];
$identity = ['table' => 'g2g_org_accounts', 'tenant' => $tenant, 'label' => ['name']];
$agent = ['table' => 'agentic_agents', 'tenant' => $tenant, 'label' => ['name']];
$agentWorkflow = ['table' => 'agentic_workflows', 'tenant' => $tenant, 'label' => ['name']];

$routes = [
    // ------------------------------------------------------------------------------------------------------------------------------------------ records that were created silently
    'POST api/crm/organizations' => $org + ['type' => 'crm.organization.created', 'create' => true],
    'POST api/crm/organizations/{id}/transfer-ownership' => $org + ['type' => 'crm.organization.owner_changed'],
    // The Projects tab: the first numeric parameter is the organization; the controller hands the floor the project's name (`audit.floor.with`). A link that was already there answers
    // `replayed: true` and so leaves no event.
    'POST api/crm/organizations/{id}/projects' => $org + ['type' => 'crm.organization.project_linked'],
    'DELETE api/crm/organizations/{id}/projects/{projectId}' => $org + ['type' => 'crm.organization.project_unlinked'],
    'POST api/crm/campaigns' => $campaign + ['type' => 'crm.campaign.created', 'create' => true],
    'POST api/crm/assets' => $asset + ['type' => 'crm.asset.created', 'create' => true],
    'POST api/crm/products' => $product + ['type' => 'crm.product.created', 'create' => true],

    // ------------------------------------------------------------------------------------------------------------------------------------------ campaign targets
    'POST api/crm/campaigns/{id}/targets' => $campaign + ['type' => 'crm.campaign.target_added'],
    'POST api/crm/campaigns/{id}/targets/bulk' => $campaign + ['type' => 'crm.campaign.targets_added'],
    'DELETE api/crm/campaigns/{id}/targets/{targetRowId}' => $campaign + ['type' => 'crm.campaign.target_removed'],
    'PUT api/crm/campaigns/{id}/targets/{targetRowId}' => $campaign + ['type' => 'crm.campaign.target_status_changed'],
    'POST api/crm/campaigns/{id}/targets/{targetRowId}/events' => $campaign + ['type' => 'crm.campaign.target_event_recorded'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ products
    'POST api/crm/products/{id}/bundle-items' => $product + ['type' => 'crm.product.bundle_item_added'],
    'DELETE api/crm/products/{id}/bundle-items/{rowId}' => $product + ['type' => 'crm.product.bundle_item_removed'],
    'POST api/crm/products/{id}/image' => $product + ['type' => 'crm.product.image_changed'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ opportunity links, document totals
    'POST api/crm/opportunities/{id}/contacts' => $opp + ['type' => 'crm.opportunity.contact_added'],
    'DELETE api/crm/opportunities/{id}/contacts/{rowId}' => $opp + ['type' => 'crm.opportunity.contact_removed'],
    'POST api/crm/opportunities/{id}/products' => $opp + ['type' => 'crm.opportunity.product_added'],
    'DELETE api/crm/opportunities/{id}/products/{rowId}' => $opp + ['type' => 'crm.opportunity.product_removed'],
    // The Products & Projects tab: the first numeric parameter is the opportunity; the controller hands the floor the project's name (`audit.floor.with`). A link that was already there answers
    // `replayed: true` and so leaves no event.
    'POST api/crm/opportunities/{id}/projects' => $opp + ['type' => 'crm.opportunity.project_linked'],
    'DELETE api/crm/opportunities/{id}/projects/{projectId}' => $opp + ['type' => 'crm.opportunity.project_unlinked'],
    'PUT api/crm/quotes/{id}/line-items' => $quote + ['type' => 'crm.quote.lines_saved'],
    'PUT api/crm/sales-orders/{id}/line-items' => $salesOrder + ['type' => 'crm.sales_order.lines_saved'],
    'PUT api/crm/invoices/{id}/line-items' => $invoice + ['type' => 'crm.invoice.lines_saved'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ templates, taxes, picklists
    'POST api/crm/email-templates' => $template + ['type' => 'crm.email_template.created', 'create' => true],
    'PUT api/crm/email-templates/{id}' => $template + ['type' => 'crm.email_template.updated'],
    'DELETE api/crm/email-templates/{id}' => $template + ['type' => 'crm.email_template.deleted'],
    'POST api/crm/tax-rates' => $tax + ['type' => 'crm.tax_rate.created', 'create' => true],
    'PUT api/crm/tax-rates/{id}' => $tax + ['type' => 'crm.tax_rate.updated'],
    // crm_picklist_values has no organisation column: no table is declared, the event says who and when only.
    'POST api/crm/picklist-values' => ['type' => 'crm.picklist_value_added'],
    'PUT api/crm/picklist-values/{id}' => ['type' => 'crm.picklist_value_changed'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ lead settings
    'POST api/crm/leads/scoring-rules' => $scoring + ['type' => 'crm.lead_scoring_rule.created', 'create' => true],
    'PUT api/crm/leads/scoring-rules/{id}' => $scoring + ['type' => 'crm.lead_scoring_rule.updated'],
    'DELETE api/crm/leads/scoring-rules/{id}' => $scoring + ['type' => 'crm.lead_scoring_rule.deleted'],
    'PUT api/crm/leads/assignment-settings' => ['type' => 'crm.lead_assignment.changed'],
    'POST api/crm/leads/assignment-settings/members' => ['type' => 'crm.lead_assignment.member_added'],
    'DELETE api/crm/leads/assignment-settings/members/{id}' => ['type' => 'crm.lead_assignment.member_removed'],
    'PUT api/crm/leads/capture-settings' => ['type' => 'crm.web_to_lead.changed'],
    'POST api/crm/leads/capture-settings/regenerate-key' => ['type' => 'crm.web_to_lead.key_regenerated'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ views, graph, recycle bin, signal inbox
    'POST api/crm/saved-views' => $view + ['type' => 'crm.saved_view.saved', 'create' => true],
    'DELETE api/crm/saved-views/{id}' => $view + ['type' => 'crm.saved_view.removed'],
    'POST api/crm/entity-relationships' => ['type' => 'crm.relationship.added'],
    'DELETE api/crm/entity-relationships/{id}' => ['type' => 'crm.relationship.removed'],
    'POST api/crm/knowledge-sources' => ['type' => 'crm.knowledge_source.added'],
    'POST api/crm/recycle-bin/{type}/{id}/restore' => ['type' => 'crm.record.restored'],
    'DELETE api/crm/recycle-bin/{type}/{id}' => ['type' => 'crm.record.deleted_forever'],
    'POST api/crm/signal-inbox/{id}/assign' => $inbox + ['type' => 'crm.signal_inbox.assigned'],
    'POST api/crm/signal-inbox/{id}/review' => $inbox + ['type' => 'crm.signal_inbox.reviewed'],
    'POST api/crm/signal-inbox/ingest' => ['type' => 'crm.signal_inbox.ingested'],
    'POST api/crm/signal-topics' => $topic + ['type' => 'crm.signal_topic.added', 'create' => true],

    // ------------------------------------------------------------------------------------------------------------------------------------------ messages that leave the building (DECLARED ONLY, never executed by the oracle)
    'POST api/crm/emails/compose' => ['type' => 'crm.email.sent'],
    'POST api/crm/emails/bulk-send' => ['type' => 'crm.emails.sent_in_bulk'],
    'POST api/crm/sms-log/send' => ['type' => 'crm.sms.sent'],
    'POST api/crm/sms-log/bulk-send' => ['type' => 'crm.sms.sent_in_bulk'],
    'POST api/crm/whatsapp/send' => ['type' => 'crm.whatsapp.sent'],
    'POST api/crm/whatsapp/bulk-send' => ['type' => 'crm.whatsapp.sent_in_bulk'],
    // The three CRM agents call a paid model (DECLARED ONLY).
    'POST api/crm/crm-agents/prospecting' => ['type' => 'crm.agent.run_started'],
    'POST api/crm/crm-agents/outreach' => ['type' => 'crm.agent.run_started'],
    'POST api/crm/crm-agents/deal-coach' => ['type' => 'crm.agent.run_started'],
    'POST api/crm/crm-agents/runs/{id}/cancel' => ['type' => 'crm.agent.run_cancelled'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ GTM, portfolio, identities
    'DELETE api/gtm/campaigns/{id}/members/{memberId}' => $gtmCampaign + ['type' => 'crm.gtm_campaign.target_removed'],
    'POST api/portfolio/offers' => $offer + ['type' => 'crm.portfolio_offer.created', 'create' => true],
    'PUT api/portfolio/offers/{id}' => $offer + ['type' => 'crm.portfolio_offer.updated'],
    'DELETE api/portfolio/offers/{id}' => $offer + ['type' => 'crm.portfolio_offer.deleted'],
    'POST api/portfolio/import' => ['type' => 'crm.portfolio_offer.imported'],
    'POST api/portfolio/offers/{id}/readiness' => $offer + ['type' => 'crm.portfolio_offer.readiness_confirmed'],
    'POST api/product-master/{id}/kit/files' => ['type' => 'crm.sales_kit.item_added'],
    'POST api/product-master/{id}/kit/links' => ['type' => 'crm.sales_kit.item_added'],
    'POST api/product-master/{id}/kit/from-library' => ['type' => 'crm.sales_kit.item_added'],
    'PATCH api/product-master/{id}/kit/{itemId}' => ['type' => 'crm.sales_kit.item_changed'],
    'DELETE api/product-master/{id}/kit/{itemId}' => ['type' => 'crm.sales_kit.item_removed'],
    'POST api/product-master/{id}/kit/{itemId}/share' => ['type' => 'crm.sales_kit.link_shared'],
    'DELETE api/product-master/{id}/kit/{itemId}/share' => ['type' => 'crm.sales_kit.link_stopped'],
    'PATCH api/org-accounts/{id}' => $identity + ['type' => 'crm.org_identity.updated'],
    'POST api/org-accounts/links' => ['type' => 'crm.org_identity.link_decided'],
    'POST api/org-accounts/{id}/create-crm-organisation' => $identity + ['type' => 'crm.org_identity.crm_organization_created'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ agent studio
    'POST api/agentic/agents' => $agent + ['type' => 'crm.agentic_agent.created', 'create' => true],
    'PUT api/agentic/agents/{id}' => $agent + ['type' => 'crm.agentic_agent.updated'],
    'PATCH api/agentic/agents/{id}/status' => $agent + ['type' => 'crm.agentic_agent.status_changed'],
    'POST api/agentic/agents/{id}/clone' => $agent + ['type' => 'crm.agentic_agent.cloned', 'create' => true],
    'DELETE api/agentic/agents/{id}' => $agent + ['type' => 'crm.agentic_agent.deleted'],
    'POST api/agentic/agents/{id}/config' => $agent + ['type' => 'crm.agentic_agent.config_saved'],
    'PUT api/agentic/agents/{id}/config' => $agent + ['type' => 'crm.agentic_agent.config_saved'],
    'DELETE api/agentic/agents/{id}/config' => $agent + ['type' => 'crm.agentic_agent.config_cleared'],
    'POST api/agentic/agents/{id}/run' => ['type' => 'crm.agentic_run.started'],
    'POST api/agentic/runs/{id}/cancel' => ['type' => 'crm.agentic_run.cancelled'],
    'PUT api/agentic/runs/{id}' => ['type' => 'crm.agentic_run.changed'],
    'DELETE api/agentic/runs/{id}' => ['type' => 'crm.agentic_run.deleted'],
    'POST api/agentic/runs/{id}/tasks' => ['type' => 'crm.agentic_run.task_added'],
    'POST api/agentic/workflows' => $agentWorkflow + ['type' => 'crm.agentic_workflow.created', 'create' => true],
    'PUT api/agentic/workflows/{id}' => $agentWorkflow + ['type' => 'crm.agentic_workflow.updated'],
    'DELETE api/agentic/workflows/{id}' => $agentWorkflow + ['type' => 'crm.agentic_workflow.deleted'],
    'POST api/agentic/workflows/{id}/steps' => $agentWorkflow + ['type' => 'crm.agentic_workflow.step_added'],
    'PUT api/agentic/workflows/{id}/steps/{stepId}' => $agentWorkflow + ['type' => 'crm.agentic_workflow.step_changed'],
    'DELETE api/agentic/workflows/{id}/steps/{stepId}' => $agentWorkflow + ['type' => 'crm.agentic_workflow.step_removed'],
    'POST api/agentic/workflows/{id}/run' => $agentWorkflow + ['type' => 'crm.agentic_workflow.run_started'],
    'PUT api/agentic/workflow-runs/{id}/steps/{stepRunId}' => ['type' => 'crm.agentic_workflow.step_run_changed'],
    'POST api/agentic/messages' => ['type' => 'crm.agentic_message.sent'],
    'POST api/agentic/reflection/analyse' => ['type' => 'crm.agentic_reflection.analysed'],
    'PUT api/agentic/reflection/optimizations/{id}' => ['type' => 'crm.agentic_optimization.updated'],
    'POST api/agentic/tools/{tool}/invoke' => ['type' => 'crm.agentic_tool.invoked'],
];

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
// The same few routes on every list screen: bulk reassign, bulk delete (to the recycle bin), import from a file, merge duplicates. The route acts on many rows, so the event says what was
// done and by whom (no table: nothing to read). The leads' import and the contacts' routes write their own events and are not declared.
$lists = [
    // uri segment => [type key, has import, has merge]
    'organizations' => ['organizations', true, true],
    'leads' => ['leads', false, true],
    'opportunities' => ['opportunities', true, false],
    'products' => ['products', true, true],
    'quotes' => ['quotes', true, false],
    'sales-orders' => ['sales_orders', true, false],
    'invoices' => ['invoices', true, false],
    'campaigns' => ['campaigns', true, false],
    'assets' => ['assets', true, true],
    'email-templates' => ['email_templates', false, false],
];

foreach ($lists as $segment => [$key, $hasImport, $hasMerge]) {
    $routes["POST api/crm/{$segment}/bulk/assign"] = ['type' => "crm.{$key}_assigned"];
    $routes["POST api/crm/{$segment}/bulk/delete"] = ['type' => "crm.{$key}_deleted"];

    if ($hasImport) {
        $routes["POST api/crm/{$segment}/import"] = ['type' => "crm.{$key}_imported"];
    }

    if ($hasMerge) {
        $routes["POST api/crm/{$segment}/merge"] = ['type' => "crm.{$key}_merged"];
    }
}

// Comments and documents on a record (the record is named; no before and after).
foreach (['organizations' => [$org, 'organization'], 'leads' => [$lead, 'lead'], 'opportunities' => [$opp, 'opportunity'], 'contacts' => [$contact, 'contact']] as $segment => [$base, $key]) {
    $routes["POST api/crm/{$segment}/{id}/comments"] = $base + ['type' => "crm.{$key}.commented"];
    $routes["POST api/crm/{$segment}/{id}/documents"] = $base + ['type' => "crm.{$key}.document_attached"];
}

return $routes;
