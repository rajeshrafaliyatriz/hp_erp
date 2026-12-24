<?php

/**
 * Market signals (Signals, Ingestion, ICP, Outreach tab, Product Portfolio signals) (21 Dec 2026, coverage track E).
 *
 * Two kinds of entry, as in `Crm.php`:
 *   - events the Signals code ALREADY writes (`signals.opportunity.*` from SignalAudit, `outreach.claim.*` from ProductClaims, `fact.*` from FactEvents): they only lacked words and a
 *     screen; their facts stay in their own payload, so a type with no before/after in words says so (`changes => false`) only where the sentence already states everything.
 *   - events written by the coverage floor for the change routes that recorded nothing (declared in `../Routes/Signals.php`). A connector's credentials, a provider's client secret
 *     and an upload's file path are never tracked: the type says who changed which connector, never the secret.
 *
 * The record a signal belongs to (`g2g_company_opportunities`) has no entry in `config('audit.entity_refs')` yet, so a controller-written line says "a market signal" and not which one.
 */

$e = fn (string $sub, string $subject, string $tier = 'business') => ['module' => 'signals', 'sub_module' => $sub, 'tier' => $tier, 'subject' => $subject];
$person = fn (string $label) => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'];

$signal = $e('Market signals', 'signal');
$claim = $e('Product claims', 'product_claim');
$fact = $e('Contact facts', 'contact_fact');
$source = $e('Ingestion', 'ingestion_source');
$connector = $e('Ingestion', 'data_connector');
$provider = $e('Ingestion', 'connector_provider');
$finding = $e('Ingestion', 'ingestion_finding');
$icp = $e('ICP profiles', 'icp_profile');
$productIcp = $e('ICP profiles', 'product_icp');
$company = $e('Outreach', 'outreach_company');
$person_ = $e('Outreach', 'outreach_person');
$profile = $e('Product profile', 'product_profile');
$location = $e('Locations', 'location');

$types = [
    // ------------------------------------------------------------ written by SignalAudit (one event per decision on a signal)
    'signals.opportunity.reviewed' => $signal + ['label' => 'Signal reviewed', 'changes' => false, 'summary' => '{actor} marked a market signal as reviewed'],
    'signals.opportunity.dismissed' => $signal + ['label' => 'Signal dismissed', 'changes' => false, 'summary' => '{actor} dismissed a market signal'],
    'signals.opportunity.contacted' => $signal + ['label' => 'Signal followed up', 'changes' => false, 'summary' => '{actor} marked a market signal as contacted'],
    'signals.opportunity.reopened' => $signal + ['label' => 'Signal reopened', 'changes' => false, 'summary' => '{actor} reopened a market signal'],
    'signals.opportunity.promoted' => $signal + ['label' => 'Signal promoted to a lead', 'changes' => false, 'summary' => '{actor} promoted a market signal to a CRM lead'],
    'signals.opportunity.converted' => $signal + ['label' => 'Signal turned into an opportunity', 'changes' => false, 'summary' => '{actor} turned a market signal into a CRM opportunity'],

    // ------------------------------------------------------------ written by ProductClaims and FactEvents
    'outreach.claim.proposed' => $claim + ['label' => 'Product claim proposed', 'changes' => false, 'summary' => '{actor} proposed a claim about a product for outreach messages'],
    'outreach.claim.decided' => $claim + ['label' => 'Product claim decided', 'changes' => false, 'summary' => '{actor} changed a product claim from {with:from|proposed} to {with:to}'],
    'fact.proposed' => $fact + ['label' => 'Contact fact proposed', 'changes' => false, 'summary' => '{actor} proposed a fact about a contact'],
    'fact.decided' => $fact + ['label' => 'Contact fact decided', 'changes' => false, 'summary' => '{actor} accepted or dismissed a proposed fact about a contact'],
];

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------
// Written by the floor
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------

$companyFields = [
    'name' => ['label' => 'Name'],
    'website' => ['label' => 'Website'],
    'industry' => ['label' => 'Industry'],
    'location' => ['label' => 'Location'],
    'state' => ['label' => 'State'],
    'phone' => ['label' => 'Phone'],
    'email' => ['label' => 'Email'],
    'description' => ['label' => 'Description'],
    'assigned_to' => $person('Owner'),
];
$personFields = [
    'full_name' => ['label' => 'Name'],
    'designation' => ['label' => 'Designation'],
    'department' => ['label' => 'Department'],
    'contact_role' => ['label' => 'Role'],
    'email' => ['label' => 'Email'],
    'phone' => ['label' => 'Phone'],
    'mobile' => ['label' => 'Mobile'],
    'is_primary' => ['label' => 'Main contact', 'type' => 'bool'],
    'assigned_to' => $person('Owner'),
];
$consentFields = [
    'consent_status' => ['label' => 'Consent', 'type' => 'status'],
    'email_opt_out' => ['label' => 'No email', 'type' => 'bool', 'kind' => 'changed'],
    'do_not_call' => ['label' => 'Do not call', 'type' => 'bool', 'kind' => 'changed'],
    'suppressed_reason' => ['label' => 'Reason'],
];
$icpFields = [
    'name' => ['label' => 'Name'],
    'key' => ['label' => 'Code'],
    'product_line' => ['label' => 'Product line'],
    'status' => ['label' => 'Status', 'type' => 'status'],
    'is_default' => ['label' => 'Default profile', 'type' => 'bool', 'kind' => 'changed'],
    'version' => ['label' => 'Version', 'type' => 'number'],
];
// The connector's credentials, its client id/secret and the OAuth tokens are NOT tracked: only who and what it is.
$connectorFields = [
    'name' => ['label' => 'Name'],
    'url' => ['label' => 'Address'],
    'product_key' => ['label' => 'Product'],
    'connection_status' => ['label' => 'Connection', 'type' => 'status'],
    'sync_enabled' => ['label' => 'Syncing', 'type' => 'bool', 'kind' => 'changed'],
    'schedule_enabled' => ['label' => 'Scheduled', 'type' => 'bool', 'kind' => 'changed'],
    'schedule_interval_minutes' => ['label' => 'Every (minutes)', 'type' => 'number'],
    'schedule_timezone' => ['label' => 'Time zone'],
];

$types += [
    // ------------------------------------------------------------ outreach tab: companies and people
    'signals.outreach_company_added' => $company + ['label' => 'Company added', 'summary' => '{actor} added the company {subject} to Outreach', 'fields' => $companyFields],
    'signals.outreach_company_changed' => $company + ['label' => 'Company changed', 'summary' => '{actor} changed the company {subject}', 'fields' => $companyFields],
    'signals.outreach_company_removed' => $company + ['label' => 'Company removed', 'changes' => false, 'summary' => '{actor} removed the company {subject} from Outreach'],
    'signals.outreach_person_added' => $person_ + ['label' => 'Person added', 'summary' => '{actor} added {subject} to Outreach', 'fields' => $personFields],
    'signals.outreach_person_changed' => $person_ + ['label' => 'Person changed', 'summary' => '{actor} changed {subject}', 'fields' => $personFields],
    'signals.outreach_person_removed' => $person_ + ['label' => 'Person removed', 'changes' => false, 'summary' => '{actor} removed {subject} from Outreach'],
    'signals.outreach_consent_changed' => $person_ + ['label' => 'Contact consent changed', 'summary' => '{actor} changed what {subject} agreed to', 'fields' => $consentFields],
    'signals.outreach_assigned' => $company + ['label' => 'Companies and people reassigned', 'changes' => false, 'summary' => '{actor} gave several companies or people to a new owner'],

    // ------------------------------------------------------------ ingestion: sources, connectors, findings
    'signals.source_added' => $source + ['label' => 'Source added', 'changes' => false, 'summary' => '{actor} added the source {subject} for signal analysis'],
    'signals.source_removed' => $source + ['label' => 'Source removed', 'changes' => false, 'summary' => '{actor} removed the source {subject}'],
    'signals.source_analysis_started' => array_replace($source, ['tier' => 'activity']) + ['label' => 'Source analysis started', 'changes' => false, 'summary' => '{actor} started the analysis of the source {subject}'],
    'signals.finding_reviewed' => $finding + ['label' => 'Finding reviewed', 'summary' => '{actor} reviewed the finding {subject}', 'fields' => ['review_status' => ['label' => 'Review', 'type' => 'status']]],
    'signals.connector_added' => $connector + ['label' => 'Connector added', 'changes' => false, 'summary' => '{actor} added the connector {subject}'],
    'signals.connector_changed' => $connector + ['label' => 'Connector changed', 'summary' => '{actor} changed the connector {subject}', 'fields' => $connectorFields],
    'signals.connector_removed' => $connector + ['label' => 'Connector removed', 'changes' => false, 'summary' => '{actor} removed the connector {subject}'],
    'signals.connector_connected' => $connector + ['label' => 'Connector connected', 'summary' => '{actor} connected the connector {subject}', 'fields' => ['connection_status' => $connectorFields['connection_status']]],
    'signals.connector_disconnected' => $connector + ['label' => 'Connector disconnected', 'summary' => '{actor} disconnected the connector {subject}', 'fields' => ['connection_status' => $connectorFields['connection_status']]],
    'signals.connector_scheduled' => $connector + ['label' => 'Connector schedule changed', 'summary' => '{actor} changed the schedule of the connector {subject}', 'fields' => [
        'schedule_enabled' => $connectorFields['schedule_enabled'], 'schedule_interval_minutes' => $connectorFields['schedule_interval_minutes'], 'schedule_timezone' => $connectorFields['schedule_timezone'],
    ]],
    'signals.connector_monitoring_changed' => $connector + ['label' => 'Connector monitoring changed', 'changes' => false, 'summary' => '{actor} changed the monitoring settings of the connector {subject}'],
    'signals.connector_account_changed' => $connector + ['label' => 'Connector account changed', 'changes' => false, 'summary' => '{actor} changed the account of the connector {subject}'],
    'signals.connector_sync_started' => array_replace($connector, ['tier' => 'activity']) + ['label' => 'Connector sync started', 'changes' => false, 'summary' => '{actor} started a sync of the connector {subject}'],
    'signals.provider_settings_saved' => array_replace($provider, ['tier' => 'security']) + ['label' => 'Connector sign-in details saved', 'changes' => false, 'summary' => '{actor} saved the sign-in details of a connector provider (the secret is never shown)'],
    'signals.provider_settings_removed' => array_replace($provider, ['tier' => 'security']) + ['label' => 'Connector sign-in details removed', 'changes' => false, 'summary' => '{actor} removed the sign-in details of a connector provider'],
    'signals.ai_connector_changed' => $connector + ['label' => 'AI signal connector switched', 'changes' => false, 'summary' => '{actor} switched an AI signal provider on or off'],
    'signals.ai_connector_sync_started' => array_replace($connector, ['tier' => 'activity']) + ['label' => 'AI signal sync started', 'changes' => false, 'summary' => '{actor} asked an AI signal provider for new signals'],
    'signals.ai_delivery_decided' => $connector + ['label' => 'AI signal file decided', 'changes' => false, 'summary' => '{actor} imported or cancelled a file of AI signals'],
    'signals.market_imported' => $signal + ['label' => 'Market signals imported', 'changes' => false, 'summary' => '{actor} imported market signals from a file'],

    // ------------------------------------------------------------ signals, product profile, ICP, places
    'signals.signal_added' => $signal + ['label' => 'Signal added by hand', 'changes' => false, 'summary' => '{actor} added a market signal by hand'],
    'signals.signal_context_set' => $signal + ['label' => 'Signal context set', 'changes' => false, 'summary' => '{actor} set the context of a market signal'],
    // One profile per product and the route names none in its path: no record can be read, so the event says who saved a product profile and when.
    'signals.product_profile_saved' => $profile + ['label' => 'Product profile saved', 'changes' => false, 'summary' => '{actor} saved a product profile for market signals'],
    'signals.icp_profile_added' => $icp + ['label' => 'ICP profile added', 'summary' => '{actor} added the ICP profile {subject}', 'fields' => $icpFields],
    'signals.icp_profile_changed' => $icp + ['label' => 'ICP profile changed', 'summary' => '{actor} changed the ICP profile {subject}', 'fields' => $icpFields],
    'signals.icp_profile_status_changed' => $icp + ['label' => 'ICP profile status changed', 'summary' => '{actor} changed the status of the ICP profile {subject}', 'fields' => [
        'status' => $icpFields['status'], 'is_default' => $icpFields['is_default'],
    ]],
    'signals.icp_product_added' => $productIcp + ['label' => 'Product ICP added', 'changes' => false, 'summary' => '{actor} added an ICP for a product'],
    'signals.icp_product_changed' => $productIcp + ['label' => 'Product ICP changed', 'changes' => false, 'summary' => '{actor} changed the ICP of a product'],
    'signals.icp_product_removed' => $productIcp + ['label' => 'Product ICP removed', 'changes' => false, 'summary' => '{actor} removed the ICP of a product'],
    'signals.location_added' => $location + ['label' => 'Place added to the list', 'changes' => false, 'summary' => '{actor} added a place to the shared list of places'],
    'signals.match_decided' => $signal + ['label' => 'Signal matched to a product', 'changes' => false, 'summary' => '{actor} reviewed how a signal matches a product'],
];

return $types;
