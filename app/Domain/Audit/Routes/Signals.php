<?php

/**
 * Market signals (Signals, Ingestion, ICP, the Outreach tab): the change routes the coverage floor reads the record for (see Floor/RouteDeclarations.php for what each key means).
 * The events are the types of `../Catalogue/Signals.php`. No controller is edited.
 *
 * NOT declared, because the controller already writes its own event: the signal decisions (`PATCH api/signals/opportunities/{id}/{action}`, `.../decisions`, `.../promote-to-crm`: SignalReviewService
 * writes `signals.opportunity.*`), the claims (`api/outreach/claims`: `outreach.claim.*`), the lead made from a company (`LeadFactory`), the message drafts (`OutreachDrafts`).
 * NOT declared, because nobody signed in makes the call (the floor needs a token): the webhooks (`api/signals/webhooks/*`, `api/whatsapp/webhook`) and `api/signals/ai-delivery`.
 * Declared but NEVER executed by the oracle, because they reach an outside service, a paid model or a queue: the connector connect / sync / OAuth routes, the AI signal providers, the
 * source analysis, the upload and the URL fetch.
 * Never tracked: a connector's credentials, a provider's client id and secret (`g2g_connector_provider_settings`), an upload's storage path.
 */

$tenant = 'sub_institute_id';
$company = ['table' => 'g2g_companies', 'tenant' => $tenant, 'label' => ['name']];
$person = ['table' => 'g2g_signal_contacts', 'tenant' => $tenant, 'label' => ['full_name']];
$source = ['table' => 'g2g_ingestion_sources', 'tenant' => $tenant, 'label' => ['name']];
$connector = ['table' => 'g2g_data_connectors', 'tenant' => $tenant, 'label' => ['name']];
$finding = ['table' => 'g2g_ingestion_findings', 'tenant' => $tenant, 'label' => ['title']];
$icp = ['table' => 'g2g_icp_profiles', 'tenant' => $tenant, 'label' => ['name']];
$signal = ['table' => 'g2g_company_opportunities', 'tenant' => $tenant, 'label' => ['title']];

return [
    // ------------------------------------------------------------------------------------------------------------------------------------------ Outreach tab: companies and people
    'POST api/signals/outreach/companies' => $company + ['type' => 'signals.outreach_company_added', 'create' => true],
    'PATCH api/signals/outreach/companies/{id}' => $company + ['type' => 'signals.outreach_company_changed'],
    'DELETE api/signals/outreach/companies/{id}' => $company + ['type' => 'signals.outreach_company_removed'],
    'POST api/signals/outreach/people' => $person + ['type' => 'signals.outreach_person_added', 'create' => true],
    'PATCH api/signals/outreach/people/{id}' => $person + ['type' => 'signals.outreach_person_changed'],
    'DELETE api/signals/outreach/people/{id}' => $person + ['type' => 'signals.outreach_person_removed'],
    'POST api/signals/outreach/people/{id}/consent' => $person + ['type' => 'signals.outreach_consent_changed'],
    'POST api/signals/outreach/assign' => ['type' => 'signals.outreach_assigned'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ ingestion: sources and findings
    'DELETE api/signals/ingestion/sources/{id}' => $source + ['type' => 'signals.source_removed'],
    'POST api/signals/ingestion/upload' => ['type' => 'signals.source_added'],
    'POST api/signals/ingestion/url' => ['type' => 'signals.source_added'],
    'POST api/signals/ingestion/sources/{id}/analyze' => $source + ['type' => 'signals.source_analysis_started'],
    'PATCH api/signals/ingestion/findings/{id}/{action}' => $finding + ['type' => 'signals.finding_reviewed'],
    'POST api/signals/market/import' => ['type' => 'signals.market_imported'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ ingestion: connectors (credentials are never tracked)
    'POST api/signals/ingestion/connectors' => $connector + ['type' => 'signals.connector_added', 'create' => true],
    'PUT api/signals/ingestion/connectors/{id}' => $connector + ['type' => 'signals.connector_changed'],
    'DELETE api/signals/ingestion/connectors/{id}' => $connector + ['type' => 'signals.connector_removed'],
    'POST api/signals/ingestion/connectors/{id}/connect' => $connector + ['type' => 'signals.connector_connected'],
    'POST api/signals/ingestion/connectors/{id}/disconnect' => $connector + ['type' => 'signals.connector_disconnected'],
    'POST api/signals/ingestion/connectors/{id}/schedule' => $connector + ['type' => 'signals.connector_scheduled'],
    'PUT api/signals/ingestion/connectors/{id}/monitoring' => $connector + ['type' => 'signals.connector_monitoring_changed'],
    'PUT api/signals/ingestion/connectors/{id}/account' => $connector + ['type' => 'signals.connector_account_changed'],
    'POST api/signals/ingestion/connectors/{id}/accounts' => $connector + ['type' => 'signals.connector_account_changed'],
    'POST api/signals/ingestion/connectors/{id}/sync' => $connector + ['type' => 'signals.connector_sync_started'],
    'PUT api/signals/ingestion/connector-settings/{provider}' => ['type' => 'signals.provider_settings_saved'],
    'DELETE api/signals/ingestion/connector-settings/{provider}' => ['type' => 'signals.provider_settings_removed'],
    'PUT api/signals/ingestion/ai-signals/{provider}' => ['type' => 'signals.ai_connector_changed'],
    'POST api/signals/ingestion/ai-signals/{provider}/enable' => ['type' => 'signals.ai_connector_changed'],
    'POST api/signals/ingestion/ai-signals/{provider}/sync' => ['type' => 'signals.ai_connector_sync_started'],
    'POST api/signals/ingestion/ai-signals/sync-all' => ['type' => 'signals.ai_connector_sync_started'],
    'POST api/signals/ingestion/ai-signals/{provider}/deliveries' => ['type' => 'signals.ai_delivery_decided'],
    'POST api/signals/ingestion/ai-signals/{provider}/deliveries/{deliveryId}/retry' => ['type' => 'signals.ai_delivery_decided'],
    'POST api/signals/ingestion/ai-signals/{provider}/files/{deliveryId}/import' => ['type' => 'signals.ai_delivery_decided'],
    'POST api/signals/ingestion/ai-signals/{provider}/files/{deliveryId}/cancel' => ['type' => 'signals.ai_delivery_decided'],

    // ------------------------------------------------------------------------------------------------------------------------------------------ signals, profile, ICP, places
    'POST api/signals/opportunities/manual' => $signal + ['type' => 'signals.signal_added', 'create' => true],
    'POST api/signals/opportunities/{id}/context' => $signal + ['type' => 'signals.signal_context_set'],
    'POST api/signals/matches/action' => ['type' => 'signals.match_decided'],
    'PUT api/signals/product-profile' => ['type' => 'signals.product_profile_saved'],
    'POST api/signals/icp/profiles' => $icp + ['type' => 'signals.icp_profile_added', 'create' => true],
    'PUT api/signals/icp/profiles/{id}' => $icp + ['type' => 'signals.icp_profile_changed'],
    'PATCH api/signals/icp/profiles/{id}/status' => $icp + ['type' => 'signals.icp_profile_status_changed'],
    'POST api/signals/icp/products' => ['type' => 'signals.icp_product_added'],
    'PUT api/signals/icp/products/{product}' => ['type' => 'signals.icp_product_changed'],
    'DELETE api/signals/icp/products/{product}' => ['type' => 'signals.icp_product_removed'],
    'POST api/signals/locations' => ['type' => 'signals.location_added'],
];
