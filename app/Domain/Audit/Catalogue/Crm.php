<?php

/**
 * CRM, sales and marketing (21 Dec 2026, coverage track E): the events the CRM, GTM and Product Portfolio code ALREADY writes, in the words of the screen they belong to, plus the
 * types of the change routes that wrote nothing (declared in `../Routes/Crm.php`, written by the coverage floor).
 *
 * Two kinds of entry, said plainly so nobody mistakes one for the other:
 *   - "written by the controllers" (the first half): the writer is `HasCrmAuditTrail::recordCrmAudit`, `GtmAudit::record`, `SalesEvents`, `AgentEvents` ... They carry their facts in
 *     their own payload (a list of `changes`, or `from` / `to`), not as field rows, so a type that has no before/after in words stays `partial` here, as Support's does. The entry
 *     only files the event under the right module and screen and words it. An event written BEFORE this entry existed keeps the module and sentence it was stored with (they are
 *     fixed at the moment of writing); only new events read the new words.
 *   - "written by the floor" (the second half): the route's record is read before and after the request. A table with no organisation column (crm_campaign_targets,
 *     crm_picklist_values, the line-item tables) records who, what and when, never values.
 *
 * `{subject}` names the record only where `config('audit.entity_refs')` knows the entity type (crm_leads, crm_opportunities, crm_quotes, crm_sales_orders, crm_invoices, gtm_deals,
 * gtm_accounts, gtm_contacts, gtm_campaigns, gtm_workflows, gtm_outreach_messages). Organisations, contacts, products, campaigns and assets of the CRM have no entry there yet (asked of
 * the lead), so a controller-written line about them says "an organisation" and not which one.
 */

$e = fn (string $sub, string $subject, string $tier = 'business') => ['module' => 'crm', 'sub_module' => $sub, 'tier' => $tier, 'subject' => $subject];
$person = fn (string $label, string $kind = 'assignment') => ['label' => $label, 'type' => 'reference', 'ref' => 'user', 'kind' => $kind];

$lead = $e('Leads', 'lead');
$contact = $e('Contacts', 'contact');
$org = $e('Organizations', 'organization');
$opp = $e('Opportunities', 'opportunity');
$quote = $e('Quotes', 'quote');
$salesOrder = $e('Sales orders', 'sales_order');
$invoice = $e('Invoices', 'invoice');
$product = $e('Products', 'product');
$campaign = $e('Campaigns', 'campaign');
$asset = $e('Assets', 'asset');
$template = $e('Email templates', 'email_template');
$tax = $e('Tax rates', 'tax_rate');
$picklist = $e('Picklists', 'picklist_value');
$scoring = $e('Lead scoring', 'lead_scoring_rule');
$routing = $e('Lead assignment', 'lead_assignment');
$capture = $e('Web-to-lead', 'web_to_lead');
$view = $e('Saved views', 'saved_view', 'activity');
$graph = $e('Knowledge graph', 'relationship');
$bin = $e('Recycle bin', 'recycle_bin_record');
$inbox = $e('Signal inbox', 'signal');
$mail = $e('Email', 'email');
$sms = $e('SMS', 'sms');
$whatsapp = $e('WhatsApp', 'whatsapp');
$crmAgent = $e('Agents', 'crm_agent_run');

$deal = $e('Deals', 'deal');
$outreach = $e('Outreach', 'outreach_message');
$outreachCall = $e('Outreach calls', 'outreach_call');
$gtmCampaign = $e('Marketing campaigns', 'gtm_campaign');
$segment = $e('Segments', 'segment');
$playbook = $e('Playbooks', 'playbook');
$renewal = $e('Renewals', 'renewal');
$suppression = $e('Do-not-contact list', 'suppression');
$workflow = $e('Workflows', 'workflow');
$workflowRun = $e('Workflows', 'workflow_run');
$gtmAccount = $e('Customers', 'gtm_account');
$gtmContact = $e('Outreach', 'gtm_contact', 'activity');
$gtmAgent = $e('Agents', 'agent_run');

$portfolio = $e('Product portfolio', 'product_offer');
$master = $e('Product portfolio', 'product_master');
$kit = $e('Sales kit', 'sales_kit_item');
$agentGateway = $e('Agents', 'org_agent_run');
$orgAccount = $e('Organisation identities', 'org_identity');
$agentic = $e('Agent studio', 'agent');

$types = [];

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------
// 1. WRITTEN BY THE CONTROLLERS AND DOMAIN CODE (already in the database today; they only lacked a catalogue entry)
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------

// Leads: the sentence names the lead (crm_leads has an entity reference).
$types += [
    'crm.lead.created' => $lead + ['label' => 'Lead created', 'changes' => false, 'summary' => '{actor} created the lead {subject}'],
    'crm.lead.updated' => $lead + ['label' => 'Lead changed', 'summary' => '{actor} changed the lead {subject}'],
    'crm.lead.deleted' => $lead + ['label' => 'Lead deleted', 'summary' => '{actor} moved the lead {subject} to the recycle bin'],
    'crm.lead.qualified' => array_replace($lead, ['tier' => 'business']) + ['label' => 'Lead qualified', 'changes' => false, 'summary' => '{actor} marked the lead {subject} as qualified'],
    'crm.lead.ready' => $lead + ['label' => 'Lead details completed', 'changes' => false, 'summary' => '{actor} completed the details the lead {subject} was missing'],
    'crm.lead.converted' => $lead + ['label' => 'Lead converted', 'changes' => false, 'summary' => '{actor} converted the lead {subject} into customer records'],
    'crm.lead.related_transferred' => $lead + ['label' => 'Lead history moved', 'changes' => false, 'summary' => '{actor} moved what was recorded on the lead {subject} to the records it became'],
    'crm.lead.replied' => array_replace($lead, ['tier' => 'activity']) + ['label' => 'Lead replied', 'changes' => false, 'summary' => '{actor} recorded an email reply from the lead {subject}'],
    'crm.lead.reply_classified' => array_replace($lead, ['tier' => 'activity']) + ['label' => 'Lead reply read', 'changes' => false, 'summary' => '{actor} read the reply of the lead {subject} as {with:classification|a reply}'],
    'crm.lead.meeting_proposed' => $lead + ['label' => 'Meeting times proposed', 'changes' => false, 'summary' => '{actor} proposed meeting times for the lead {subject}'],
    'crm.lead.meeting_booked' => $lead + ['label' => 'Meeting booked', 'changes' => false, 'summary' => '{actor} booked a meeting for the lead {subject}'],
];

// Contacts, organisations, products, campaigns, assets: no entity reference yet, so the sentence does not name the record.
$types += [
    'crm.contact.created' => $contact + ['label' => 'Contact created', 'summary' => '{actor} created a contact'],
    'crm.contact.updated' => $contact + ['label' => 'Contact changed', 'summary' => '{actor} changed a contact'],
    'crm.contact.deleted' => $contact + ['label' => 'Contact deleted', 'summary' => '{actor} moved a contact to the recycle bin'],
    'crm.contact.merged' => $contact + ['label' => 'Contacts merged', 'summary' => '{actor} merged duplicate contacts into one'],
    'crm.contact.merged_away' => $contact + ['label' => 'Contact merged into another', 'summary' => '{actor} merged a contact into another contact'],
    'crm.contact.primary_set' => $contact + ['label' => 'Primary contact set', 'summary' => '{actor} made a contact the primary contact of its organisation'],
    'crm.contact.primary_cleared' => $contact + ['label' => 'Primary contact cleared', 'summary' => '{actor} removed the primary mark of a contact'],
    'crm.contact.transferred' => $contact + ['label' => 'Contact owner changed', 'summary' => '{actor} gave a contact to a different owner'],

    'crm.organization.updated' => $org + ['label' => 'Organization changed', 'summary' => '{actor} changed an organization'],
    'crm.organization.deleted' => $org + ['label' => 'Organization deleted', 'summary' => '{actor} moved an organization to the recycle bin'],

    'crm.product.updated' => $product + ['label' => 'Product changed', 'summary' => '{actor} changed a product or service'],
    'crm.product.deleted' => $product + ['label' => 'Product deleted', 'summary' => '{actor} moved a product or service to the recycle bin'],

    'crm.campaign.updated' => $campaign + ['label' => 'Campaign changed', 'summary' => '{actor} changed a campaign'],
    'crm.campaign.deleted' => $campaign + ['label' => 'Campaign deleted', 'summary' => '{actor} moved a campaign to the recycle bin'],
    'crm.campaign.sent' => $campaign + ['label' => 'Campaign email sent', 'summary' => '{actor} sent a campaign email'],

    'crm.asset.updated' => $asset + ['label' => 'Asset changed', 'summary' => '{actor} changed an asset'],
    'crm.asset.deleted' => $asset + ['label' => 'Asset deleted', 'summary' => '{actor} moved an asset to the recycle bin'],
];

// Opportunities, quotes, sales orders, invoices (all have an entity reference).
$types += [
    'crm.opportunity.created' => $opp + ['label' => 'Opportunity created', 'changes' => false, 'summary' => '{actor} created the opportunity {subject}'],
    'crm.opportunity.updated' => $opp + ['label' => 'Opportunity changed', 'summary' => '{actor} changed the opportunity {subject}'],
    'crm.opportunity.deleted' => $opp + ['label' => 'Opportunity deleted', 'summary' => '{actor} moved the opportunity {subject} to the recycle bin'],
    'crm.opportunity.stage_changed' => $opp + ['label' => 'Opportunity stage changed', 'changes' => false, 'summary' => '{actor} moved the opportunity {subject} from {with:from|no stage} to {with:to}'],
    'crm.opportunity.customer_converted' => $opp + ['label' => 'Won opportunity made a customer', 'changes' => false, 'summary' => '{actor} filed the won opportunity {subject} under a customer organisation'],
    'crm.opportunity.inactive' => array_replace($opp, ['tier' => 'activity']) + ['label' => 'Opportunity gone quiet', 'changes' => false, 'summary' => '{actor} flagged the opportunity {subject} as having had no activity for a while'],
    'crm.opportunity.overdue' => array_replace($opp, ['tier' => 'activity']) + ['label' => 'Opportunity past its closing date', 'changes' => false, 'summary' => '{actor} flagged the opportunity {subject} as past its expected closing date'],

    'crm.quote.created' => $quote + ['label' => 'Quote created', 'changes' => false, 'summary' => '{actor} created the quote {subject}'],
    'crm.quote.updated' => $quote + ['label' => 'Quote changed', 'summary' => '{actor} changed the quote {subject}'],
    'crm.quote.deleted' => $quote + ['label' => 'Quote deleted', 'summary' => '{actor} moved the quote {subject} to the recycle bin'],
    'crm.quote.stage_changed' => $quote + ['label' => 'Quote stage changed', 'changes' => false, 'summary' => '{actor} moved the quote {subject} from {with:from|no stage} to {with:to}'],

    'crm.sales_order.created' => $salesOrder + ['label' => 'Sales order created', 'changes' => false, 'summary' => '{actor} created the sales order {subject}'],
    'crm.sales_order.updated' => $salesOrder + ['label' => 'Sales order changed', 'summary' => '{actor} changed the sales order {subject}'],
    'crm.sales_order.deleted' => $salesOrder + ['label' => 'Sales order deleted', 'summary' => '{actor} moved the sales order {subject} to the recycle bin'],
    'crm.sales_order.stage_changed' => $salesOrder + ['label' => 'Sales order stage changed', 'changes' => false, 'summary' => '{actor} moved the sales order {subject} from {with:from|no stage} to {with:to}'],

    'crm.invoice.created' => $invoice + ['label' => 'Invoice created', 'changes' => false, 'summary' => '{actor} created the invoice {subject}'],
    'crm.invoice.updated' => $invoice + ['label' => 'Invoice changed', 'summary' => '{actor} changed the invoice {subject}'],
    'crm.invoice.deleted' => $invoice + ['label' => 'Invoice deleted', 'summary' => '{actor} moved the invoice {subject} to the recycle bin'],
    'crm.invoice.stage_changed' => $invoice + ['label' => 'Invoice stage changed', 'changes' => false, 'summary' => '{actor} moved the invoice {subject} from {with:from|no stage} to {with:to}'],
    'crm.invoice.paid' => $invoice + ['label' => 'Invoice paid', 'changes' => false, 'summary' => '{actor} recorded the invoice {subject} as paid in full'],
    'crm.invoice.payment_recorded' => $invoice + ['label' => 'Payment recorded', 'summary' => '{actor} recorded a payment on the invoice {subject}'],
    'crm.invoice.overdue' => array_replace($invoice, ['tier' => 'activity']) + ['label' => 'Invoice overdue', 'changes' => false, 'summary' => '{actor} flagged the invoice {subject} as past its due date'],
];

// Marketing and sales pipeline of the GTM module (GtmAudit): the payload says `from`/`to` or `changed` (the list of columns, no values).
$types += [
    'gtm.deal.created' => $deal + ['label' => 'Deal created', 'changes' => false, 'summary' => '{actor} created the deal {subject}'],
    'gtm.deal.updated' => $deal + ['label' => 'Deal changed', 'summary' => '{actor} changed the deal {subject}'],
    'gtm.deal.stage_changed' => $deal + ['label' => 'Deal stage changed', 'changes' => false, 'summary' => '{actor} moved the deal {subject} from {with:from|no stage} to {with:to}'],
    'gtm.deal.deleted' => $deal + ['label' => 'Deal deleted', 'changes' => false, 'summary' => '{actor} deleted the deal {subject}'],
    'gtm.deal.scored' => array_replace($deal, ['tier' => 'activity']) + ['label' => 'Deal scored', 'changes' => false, 'summary' => '{actor} had the deal {subject} scored'],
    'gtm.deal.discovery_analysed' => array_replace($deal, ['tier' => 'activity']) + ['label' => 'Deal discovery analysed', 'changes' => false, 'summary' => '{actor} had the discovery notes of the deal {subject} analysed'],
    'gtm.deal.converted_to_crm' => $deal + ['label' => 'Deal moved to CRM', 'changes' => false, 'summary' => '{actor} turned the deal {subject} into a CRM opportunity'],
    'gtm.deal.health_flagged' => array_replace($deal, ['tier' => 'activity']) + ['label' => 'Deal health flagged', 'changes' => false, 'summary' => '{actor} flagged the deal {subject}: {with:label|its health needs attention}'],
    'gtm.activity.logged' => array_replace($deal, ['tier' => 'activity']) + ['label' => 'Activity logged', 'changes' => false, 'summary' => '{actor} logged an activity on a deal'],

    'gtm.outreach.created' => $outreach + ['label' => 'Message drafted', 'changes' => false, 'summary' => '{actor} wrote the message {subject}'],
    'gtm.outreach.updated' => $outreach + ['label' => 'Message changed', 'summary' => '{actor} changed the message {subject}'],
    'gtm.outreach.submitted' => $outreach + ['label' => 'Message sent for approval', 'changes' => false, 'summary' => '{actor} sent the message {subject} for approval'],
    'gtm.outreach.approved' => $outreach + ['label' => 'Message approved', 'changes' => false, 'summary' => '{actor} approved the message {subject}'],
    'gtm.outreach.approval_invalidated' => $outreach + ['label' => 'Approval withdrawn', 'changes' => false, 'summary' => '{actor} edited the message {subject} after it was approved, so it needs approval again'],
    'gtm.outreach.scheduled' => $outreach + ['label' => 'Message scheduled', 'changes' => false, 'summary' => '{actor} scheduled the message {subject} for later'],
    'gtm.outreach.rejected' => $outreach + ['label' => 'Message rejected', 'changes' => false, 'summary' => '{actor} rejected the message {subject}'],
    'gtm.outreach.cancelled' => $outreach + ['label' => 'Message cancelled', 'changes' => false, 'summary' => '{actor} cancelled the message {subject}'],
    // "Book a call" (31 Dec 2026): the person books on the public page, so there is often no signed-in actor and the sentences do not name one.
    'gtm.outreach.call_booked' => $outreachCall + ['label' => 'Call booked', 'changes' => false, 'summary' => 'A person booked a call from an Outreach e-mail'],
    'gtm.outreach.call_cancelled' => $outreachCall + ['label' => 'Call cancelled', 'changes' => false, 'summary' => 'A booked call was cancelled'],
    'gtm.outreach.call_cancel_mail' => array_replace($outreachCall, ['tier' => 'activity']) + ['label' => 'Cancellation e-mail tried', 'changes' => false, 'summary' => 'The cancellation e-mail of a call was tried'],
    'gtm.outreach.sent' => $outreach + ['label' => 'Message sent', 'changes' => false, 'summary' => '{actor} sent the message {subject}'],
    'gtm.outreach.send_failed' => array_replace($outreach, ['tier' => 'activity']) + ['label' => 'Message could not be sent', 'changes' => false, 'summary' => 'The message {subject} could not be sent'],
    'gtm.outreach.direct_send_started' => $outreach + ['label' => 'Direct send started', 'changes' => false, 'summary' => '{actor} started sending the message {subject} by {with:channel|phone}'],
    'gtm.outreach.direct_sent' => $outreach + ['label' => 'Direct message sent', 'changes' => false, 'summary' => '{actor} marked the message {subject} as sent by {with:channel|phone}'],
    'gtm.outreach.direct_send_failed' => array_replace($outreach, ['tier' => 'activity']) + ['label' => 'Direct send failed', 'changes' => false, 'summary' => '{actor} could not send the message {subject} by {with:channel|phone}'],

    'gtm.campaign.created' => $gtmCampaign + ['label' => 'Campaign created', 'changes' => false, 'summary' => '{actor} created the campaign {subject}'],
    'gtm.campaign.updated' => $gtmCampaign + ['label' => 'Campaign changed', 'summary' => '{actor} changed the campaign {subject}'],
    'gtm.campaign.status_changed' => $gtmCampaign + ['label' => 'Campaign status changed', 'changes' => false, 'summary' => '{actor} changed the campaign {subject} from {with:from|no status} to {with:to}'],
    'gtm.campaign.members_added' => $gtmCampaign + ['label' => 'Targets added to a campaign', 'changes' => false, 'summary' => '{actor} added targets to the campaign {subject}'],

    'gtm.segment.created' => $segment + ['label' => 'Segment created', 'changes' => false, 'summary' => '{actor} created the segment {with:name}'],
    'gtm.segment.updated' => $segment + ['label' => 'Segment changed', 'summary' => '{actor} changed a segment'],
    'gtm.segment.deleted' => $segment + ['label' => 'Segment deleted', 'changes' => false, 'summary' => '{actor} deleted a segment'],

    'gtm.playbook.created' => $playbook + ['label' => 'Playbook created', 'changes' => false, 'summary' => '{actor} created a playbook'],
    'gtm.playbook.updated' => $playbook + ['label' => 'Playbook changed', 'summary' => '{actor} changed a playbook'],
    'gtm.playbook.restored' => $playbook + ['label' => 'Playbook version restored', 'changes' => false, 'summary' => '{actor} restored version {with:from_version} of a playbook'],
    'gtm.playbook.customised' => $playbook + ['label' => 'Playbook copied for editing', 'changes' => false, 'summary' => '{actor} made an editable copy of a standard playbook'],
    'gtm.playbook.archived' => $playbook + ['label' => 'Playbook archived', 'changes' => false, 'summary' => '{actor} archived a playbook'],

    'gtm.renewal.created' => $renewal + ['label' => 'Renewal created', 'changes' => false, 'summary' => '{actor} created a renewal due on {with:renewal_date}'],
    'gtm.renewal.updated' => $renewal + ['label' => 'Renewal changed', 'summary' => '{actor} changed a renewal'],
    'gtm.renewal.status_changed' => $renewal + ['label' => 'Renewal status changed', 'changes' => false, 'summary' => '{actor} changed a renewal from {with:from|no status} to {with:to}'],
    'gtm.renewal.due_soon' => array_replace($renewal, ['tier' => 'activity']) + ['label' => 'Renewal due soon', 'changes' => false, 'summary' => '{actor} flagged a renewal due in {with:days} days'],
    'gtm.customer.at_risk' => array_replace($gtmAccount, ['tier' => 'activity']) + ['label' => 'Customer at risk', 'changes' => false, 'summary' => '{actor} flagged the customer {subject} as at risk'],
    'gtm.account.updated' => $gtmAccount + ['label' => 'Customer stage changed', 'changes' => false, 'summary' => '{actor} moved the account {subject} from {with:from|no stage} to {with:to}'],

    // The do-not-contact list: the address itself is personal data and is never put into a sentence.
    'gtm.suppression.added' => $suppression + ['label' => 'Added to the do-not-contact list', 'changes' => false, 'summary' => '{actor} added an entry to the do-not-contact list'],
    'gtm.suppression.removed' => $suppression + ['label' => 'Removed from the do-not-contact list', 'changes' => false, 'summary' => '{actor} removed an entry from the do-not-contact list'],

    'gtm.workflow.created' => $workflow + ['label' => 'Workflow created', 'changes' => false, 'summary' => '{actor} created the workflow {subject}'],
    'gtm.workflow.updated' => $workflow + ['label' => 'Workflow changed', 'summary' => '{actor} changed the workflow {subject}'],
    'gtm.workflow.status_changed' => $workflow + ['label' => 'Workflow switched', 'changes' => false, 'summary' => '{actor} changed the workflow {subject} from {with:from|no status} to {with:to}'],
    'gtm.workflow.run_decided' => $workflowRun + ['label' => 'Workflow run decided', 'changes' => false, 'summary' => '{actor} {with:decision|decided on} a workflow run'],
    'gtm.workflow.run_completed' => array_replace($workflowRun, ['tier' => 'activity']) + ['label' => 'Workflow run completed', 'changes' => false, 'summary' => '{actor} completed a workflow run'],
    'gtm.workflow.run_failed' => array_replace($workflowRun, ['tier' => 'activity']) + ['label' => 'Workflow run failed', 'changes' => false, 'summary' => 'A workflow run failed'],

    'gtm.contact.replied' => array_replace($gtmContact, ['module' => 'crm']) + ['label' => 'Contact replied', 'changes' => false, 'summary' => '{actor} recorded a reply from the contact {subject}'],
    'gtm.contact.bounced' => $gtmContact + ['label' => 'Email bounced', 'changes' => false, 'summary' => '{actor} recorded that an email to the contact {subject} bounced'],
    'gtm.contact.unsubscribed' => $gtmContact + ['label' => 'Contact unsubscribed', 'changes' => false, 'summary' => '{actor} recorded that the contact {subject} unsubscribed'],
    'gtm.inbound.received' => $gtmContact + ['label' => 'Inbound message recorded', 'changes' => false, 'summary' => '{actor} recorded an inbound {with:type|message}'],
    'gtm.contacts.imported' => $e('Outreach', 'gtm_contact') + ['label' => 'Contacts imported', 'changes' => false, 'summary' => '{actor} imported contacts from a file'],
    'gtm.agent.run' => $gtmAgent + ['label' => 'Sales or marketing agent run', 'changes' => false, 'summary' => '{actor} ran the {with:agent|sales and marketing} agent'],
    'gtm.forecast.settings_updated' => $e('Forecast', 'forecast_settings') + ['label' => 'Forecast settings changed', 'summary' => '{actor} changed the forecast stage settings'],
    'gtm.report.exported' => $e('Reports', 'report', 'activity') + ['label' => 'Report exported', 'changes' => false, 'summary' => '{actor} exported the {with:report|sales} report'],
];

// The agent gateway (the Organisation agent): its events carry the run or proposal in their own payload.
$types += [
    'agent.run.finished' => $agentGateway + ['label' => 'Agent run finished', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} ran the organisation agent'],
    'agent.proposal.decided' => $agentGateway + ['label' => 'Agent suggestion decided', 'changes' => false, 'summary' => '{actor} {with:decision|decided on} a suggestion of the organisation agent'],
    'agent.action.applied' => $agentGateway + ['label' => 'Agent suggestion applied', 'changes' => false, 'summary' => '{actor} applied a suggestion of the organisation agent'],
    'agent.autonomy.changed' => $agentGateway + ['label' => 'Agent autonomy changed', 'summary' => '{actor} changed how much the organisation agent may do on its own'],
];

// The Product Portfolio (product master, About, Sell, merges): written by ProductWriteAudit / ProductChangeEvents / ProductMerger / ProductClaims.
$types += [
    'portfolio.offer.created' => $portfolio + ['label' => 'Sub-product About created', 'summary' => '{actor} created the About of a sub-product'],
    'portfolio.offer.updated' => $portfolio + ['label' => 'Sub-product About changed', 'summary' => '{actor} changed the About of a sub-product'],
    'product.master.created' => $master + ['label' => 'Product created', 'summary' => '{actor} created a product or sub-product in the portfolio'],
    'product.master.updated' => $master + ['label' => 'Product changed', 'summary' => '{actor} changed a product or sub-product in the portfolio'],
    'product.moved' => $master + ['label' => 'Sub-product moved', 'changes' => false, 'summary' => '{actor} moved the sub-product {with:name} from {with:from|no product} to {with:to}'],
    'product.removed' => $master + ['label' => 'Product removed', 'changes' => false, 'summary' => '{actor} removed the {with:kind|product} {with:name} from the portfolio'],
    'product.merged' => $master + ['label' => 'Products merged', 'changes' => false, 'summary' => '{actor} merged two products that were the same'],
    'product.match_decided' => $master + ['label' => 'Product match decided', 'changes' => false, 'summary' => '{actor} decided whether two products are the same'],
    'product.merge_undone' => $master + ['label' => 'Product merge undone', 'changes' => false, 'summary' => '{actor} undid the merge of two products'],
];

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------
// 2. WRITTEN BY THE FLOOR (change routes that recorded nothing of their own)
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------

// Records the CRM created without saying so: the id is the one the application answered with, the name is read from the saved row.
$orgFields = [
    'name' => ['label' => 'Name'],
    'account_type' => ['label' => 'Type'],
    'industry' => ['label' => 'Industry'],
    'rating' => ['label' => 'Rating'],
    'phone' => ['label' => 'Phone'],
    'email' => ['label' => 'Email'],
    'website' => ['label' => 'Website'],
    'assigned_to' => $person('Owner'),
];
$campaignFields = [
    'name' => ['label' => 'Name'],
    'campaign_type' => ['label' => 'Type'],
    'campaign_status' => ['label' => 'Status', 'type' => 'status'],
    'expected_revenue' => ['label' => 'Expected revenue', 'type' => 'money'],
    'budget_cost' => ['label' => 'Budget', 'type' => 'money'],
    'closing_date' => ['label' => 'Closing date', 'type' => 'date'],
    'assigned_to' => $person('Owner'),
];
$productFields = [
    'name' => ['label' => 'Name'],
    'item_type' => ['label' => 'Kind', 'type' => 'status', 'kind' => 'changed', 'map' => ['product' => 'Product', 'service' => 'Service']],
    'sku' => ['label' => 'SKU'],
    'category' => ['label' => 'Category'],
    'unit_price' => ['label' => 'Unit price', 'type' => 'money'],
    'is_active' => ['label' => 'Active', 'type' => 'bool'],
    'assigned_to' => $person('Owner'),
];
$assetFields = [
    'asset_name' => ['label' => 'Name'],
    'status' => ['label' => 'Status', 'type' => 'status'],
    'serial_number' => ['label' => 'Serial number'],
    'date_sold' => ['label' => 'Date sold', 'type' => 'date'],
    'date_in_service' => ['label' => 'In service from', 'type' => 'date'],
    'assigned_to' => $person('Owner'),
];

$types += [
    'crm.organization.created' => $org + ['label' => 'Organization created', 'summary' => '{actor} created the organization {subject}', 'fields' => $orgFields],
    'crm.organization.owner_changed' => $org + ['label' => 'Organization owner changed', 'summary' => '{actor} changed the owner of the organization {subject}', 'fields' => ['assigned_to' => $person('Owner')]],
    'crm.campaign.created' => $campaign + ['label' => 'Campaign created', 'summary' => '{actor} created the campaign {subject}', 'fields' => $campaignFields],
    'crm.product.created' => $product + ['label' => 'Product created', 'summary' => '{actor} created the product or service {subject}', 'fields' => $productFields],
    'crm.asset.created' => $asset + ['label' => 'Asset created', 'summary' => '{actor} created the asset {subject}', 'fields' => $assetFields],
    'crm.campaign.target_added' => $campaign + ['label' => 'Target added to a campaign', 'changes' => false, 'summary' => '{actor} added a target to the campaign {subject}'],
    'crm.campaign.targets_added' => $campaign + ['label' => 'Targets added to a campaign', 'changes' => false, 'summary' => '{actor} added several targets to the campaign {subject}'],
    'crm.campaign.target_removed' => $campaign + ['label' => 'Target removed from a campaign', 'changes' => false, 'summary' => '{actor} removed a target from the campaign {subject}'],
    'crm.campaign.target_status_changed' => $campaign + ['label' => 'Campaign target status changed', 'changes' => false, 'summary' => '{actor} changed the response status of a target of the campaign {subject}'],
    'crm.campaign.target_event_recorded' => array_replace($campaign, ['tier' => 'activity']) + ['label' => 'Campaign response recorded', 'changes' => false, 'summary' => '{actor} recorded a response (opened, replied, meeting booked...) on the campaign {subject}'],
    'crm.product.bundle_item_added' => $product + ['label' => 'Bundle item added', 'changes' => false, 'summary' => '{actor} added an item to the bundle {subject}'],
    'crm.product.bundle_item_removed' => $product + ['label' => 'Bundle item removed', 'changes' => false, 'summary' => '{actor} removed an item from the bundle {subject}'],
    'crm.product.image_changed' => $product + ['label' => 'Product picture changed', 'changes' => false, 'summary' => '{actor} changed the picture of the product {subject}'],
];

// Bulk actions, imports, merges: the route acts on many rows at once, so the event says what was done and by whom, not which rows (the rows are in the recycle bin / the list).
$bulk = [
    'organizations' => [$org, 'organizations', 'organization'],
    'leads' => [$lead, 'leads', 'lead'],
    'opportunities' => [$opp, 'opportunities', 'opportunity'],
    'products' => [$product, 'products and services', 'product'],
    'quotes' => [$quote, 'quotes', 'quote'],
    'sales_orders' => [$salesOrder, 'sales orders', 'sales order'],
    'invoices' => [$invoice, 'invoices', 'invoice'],
    'campaigns' => [$campaign, 'campaigns', 'campaign'],
    'assets' => [$asset, 'assets', 'asset'],
    'email_templates' => [$template, 'email templates', 'email template'],
];

foreach ($bulk as $key => [$base, $plural, $singular]) {
    $types["crm.{$key}_assigned"] = $base + ['label' => ucfirst($plural) . ' reassigned in bulk', 'changes' => false, 'summary' => "{actor} gave several {$plural} to a new owner at once"];
    $types["crm.{$key}_deleted"] = $base + ['label' => ucfirst($plural) . ' deleted in bulk', 'changes' => false, 'summary' => "{actor} moved several {$plural} to the recycle bin at once"];

    if (! in_array($key, ['leads', 'email_templates'], true)) {
        $types["crm.{$key}_imported"] = array_replace($base, ['tier' => 'business']) + ['label' => ucfirst($plural) . ' imported from a file', 'changes' => false, 'summary' => "{actor} imported {$plural} from a file"];
    }
    if (in_array($key, ['organizations', 'leads', 'products', 'assets'], true)) {
        $types["crm.{$key}_merged"] = $base + ['label' => ucfirst($plural) . ' merged', 'changes' => false, 'summary' => "{actor} merged duplicate {$plural} into one"];
    }
}

// Comments and documents on a record: harmless activity, no before and after.
foreach (['organization' => [$org, 'organization'], 'lead' => [$lead, 'lead'], 'opportunity' => [$opp, 'opportunity'], 'contact' => [$contact, 'contact']] as $key => [$base, $word]) {
    $types["crm.{$key}.commented"] = array_replace($base, ['tier' => 'activity']) + ['label' => ucfirst($word) . ' comment added', 'changes' => false, 'summary' => "{actor} commented on the {$word}" . ($key === 'lead' || $key === 'opportunity' ? ' {subject}' : '')];
    $types["crm.{$key}.document_attached"] = array_replace($base, ['tier' => 'activity']) + ['label' => 'Document attached to a ' . $word, 'changes' => false, 'summary' => "{actor} attached a document to the {$word}" . ($key === 'lead' || $key === 'opportunity' ? ' {subject}' : '')];
}

// Opportunity links.
$types += [
    'crm.opportunity.contact_added' => $opp + ['label' => 'Contact added to an opportunity', 'changes' => false, 'summary' => '{actor} added a contact to the opportunity {subject}'],
    'crm.opportunity.contact_removed' => $opp + ['label' => 'Contact removed from an opportunity', 'changes' => false, 'summary' => '{actor} removed a contact from the opportunity {subject}'],
    'crm.opportunity.product_added' => $opp + ['label' => 'Product added to an opportunity', 'changes' => false, 'summary' => '{actor} added a product to the opportunity {subject}'],
    'crm.opportunity.product_removed' => $opp + ['label' => 'Product removed from an opportunity', 'changes' => false, 'summary' => '{actor} removed a product from the opportunity {subject}'],
    // Task Management projects connected to an opportunity (the Products & Projects tab). The route hands the floor the project's name as a fact (`audit.floor.with`: project).
    'crm.opportunity.project_linked' => $opp + ['label' => 'Project connected to an opportunity', 'changes' => false, 'summary' => '{actor} connected the project {with:project|(a project)} to the opportunity {subject}'],
    'crm.opportunity.project_unlinked' => $opp + ['label' => 'Project disconnected from an opportunity', 'changes' => false, 'summary' => '{actor} disconnected the project {with:project|(a project)} from the opportunity {subject}'],
];

// Task Management projects connected to an organization (the Projects tab of the organization). The route hands the floor the project's name as a fact (`audit.floor.with`: project).
$types += [
    'crm.organization.project_linked' => $org + ['label' => 'Project connected to an organization', 'changes' => false, 'summary' => '{actor} connected the project {with:project|(a project)} to the organization {subject}'],
    'crm.organization.project_unlinked' => $org + ['label' => 'Project disconnected from an organization', 'changes' => false, 'summary' => '{actor} disconnected the project {with:project|(a project)} from the organization {subject}'],
];

// Totals of a document change when its lines are saved: the before and after are real (the totals), the lines themselves are in the document.
$totals = [
    'subtotal' => ['label' => 'Subtotal', 'type' => 'money'],
    'tax_total' => ['label' => 'Tax', 'type' => 'money'],
    'total' => ['label' => 'Total', 'type' => 'money'],
];
$types += [
    'crm.quote.lines_saved' => $quote + ['label' => 'Quote lines saved', 'summary' => '{actor} saved the lines of the quote {subject}', 'fields' => $totals],
    'crm.sales_order.lines_saved' => $salesOrder + ['label' => 'Sales order lines saved', 'summary' => '{actor} saved the lines of the sales order {subject}', 'fields' => $totals],
    'crm.invoice.lines_saved' => $invoice + ['label' => 'Invoice lines saved', 'summary' => '{actor} saved the lines of the invoice {subject}', 'fields' => $totals],
];

// Email templates, tax rates, picklists.
$types += [
    'crm.email_template.created' => $template + ['label' => 'Email template created', 'summary' => '{actor} created the email template {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'folder' => ['label' => 'Folder'], 'subject' => ['label' => 'Subject line'], 'assigned_to' => $person('Owner'),
    ]],
    'crm.email_template.updated' => $template + ['label' => 'Email template changed', 'summary' => '{actor} changed the email template {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'folder' => ['label' => 'Folder'], 'subject' => ['label' => 'Subject line'], 'body' => ['label' => 'Text'], 'assigned_to' => $person('Owner'),
    ]],
    'crm.email_template.deleted' => $template + ['label' => 'Email template deleted', 'changes' => false, 'summary' => '{actor} deleted the email template {subject}'],

    'crm.tax_rate.created' => $tax + ['label' => 'Tax rate created', 'summary' => '{actor} created the tax rate {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'percentage' => ['label' => 'Percentage', 'type' => 'number'], 'currency' => ['label' => 'Currency'], 'is_default' => ['label' => 'Default rate', 'type' => 'bool'],
    ]],
    'crm.tax_rate.updated' => $tax + ['label' => 'Tax rate changed', 'summary' => '{actor} changed the tax rate {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'currency' => ['label' => 'Currency'], 'is_default' => ['label' => 'Default rate', 'type' => 'bool'], 'is_active' => ['label' => 'In use', 'type' => 'bool'],
    ]],

    // crm_picklist_values has no organisation column (one list for every organisation): no values and no name can be read from it.
    'crm.picklist_value_added' => $picklist + ['label' => 'Picklist value added', 'changes' => false, 'summary' => '{actor} added a value to a picklist'],
    'crm.picklist_value_changed' => $picklist + ['label' => 'Picklist value changed', 'changes' => false, 'summary' => '{actor} changed a value of a picklist'],
];

// Lead settings: scoring, automatic assignment, the web-to-lead form.
$types += [
    'crm.lead_scoring_rule.created' => $scoring + ['label' => 'Lead scoring rule added', 'summary' => '{actor} added a lead scoring rule on {subject}', 'fields' => [
        'field_key' => ['label' => 'Field'], 'operator' => ['label' => 'Condition'], 'value' => ['label' => 'Value'], 'points' => ['label' => 'Points', 'type' => 'number'], 'is_active' => ['label' => 'In use', 'type' => 'bool'],
    ]],
    'crm.lead_scoring_rule.updated' => $scoring + ['label' => 'Lead scoring rule changed', 'summary' => '{actor} changed the lead scoring rule on {subject}', 'fields' => [
        'points' => ['label' => 'Points', 'type' => 'number'], 'is_active' => ['label' => 'In use', 'type' => 'bool'],
    ]],
    'crm.lead_scoring_rule.deleted' => $scoring + ['label' => 'Lead scoring rule removed', 'changes' => false, 'summary' => '{actor} removed the lead scoring rule on {subject}'],
    'crm.lead_assignment.changed' => $routing + ['label' => 'Automatic lead assignment switched', 'changes' => false, 'summary' => '{actor} turned automatic lead assignment on or off'],
    'crm.lead_assignment.member_added' => $routing + ['label' => 'Person added to the lead rotation', 'changes' => false, 'summary' => '{actor} added a person to the lead rotation'],
    'crm.lead_assignment.member_removed' => $routing + ['label' => 'Person removed from the lead rotation', 'changes' => false, 'summary' => '{actor} removed a person from the lead rotation'],
    'crm.web_to_lead.changed' => $capture + ['label' => 'Web-to-lead form changed', 'changes' => false, 'summary' => '{actor} changed the web-to-lead form settings'],
    'crm.web_to_lead.key_regenerated' => array_replace($capture, ['tier' => 'security']) + ['label' => 'Web-to-lead link renewed', 'changes' => false, 'summary' => '{actor} made a new web-to-lead form link; the old link no longer works'],
];

// Saved views, the knowledge graph, the recycle bin, the signal inbox.
$types += [
    'crm.saved_view.saved' => $view + ['label' => 'Saved view created', 'summary' => '{actor} saved the view {subject}', 'fields' => ['name' => ['label' => 'Name'], 'module' => ['label' => 'Screen']]],
    'crm.saved_view.removed' => $view + ['label' => 'Saved view removed', 'changes' => false, 'summary' => '{actor} removed the saved view {subject}'],
    'crm.relationship.added' => $graph + ['label' => 'Relationship added', 'changes' => false, 'summary' => '{actor} recorded a relationship between two records'],
    'crm.relationship.removed' => $graph + ['label' => 'Relationship removed', 'changes' => false, 'summary' => '{actor} removed a relationship between two records'],
    'crm.knowledge_source.added' => $e('Knowledge graph', 'knowledge_source') + ['label' => 'Knowledge source added', 'changes' => false, 'summary' => '{actor} added a knowledge source to a record'],
    'crm.record.restored' => $bin + ['label' => 'Record restored from the recycle bin', 'changes' => false, 'summary' => '{actor} restored a record from the CRM recycle bin'],
    'crm.record.deleted_forever' => $bin + ['label' => 'Record deleted for good', 'changes' => false, 'summary' => '{actor} deleted a record from the CRM recycle bin for good'],
    'crm.signal_inbox.assigned' => $inbox + ['label' => 'Signal assigned', 'summary' => '{actor} assigned a signal in the signal inbox', 'fields' => ['assigned_to' => $person('Assigned to')]],
    'crm.signal_inbox.reviewed' => $inbox + ['label' => 'Signal reviewed', 'summary' => '{actor} reviewed a signal in the signal inbox', 'fields' => ['status' => ['label' => 'Status', 'type' => 'status']]],
    'crm.signal_inbox.ingested' => array_replace($inbox, ['tier' => 'activity']) + ['label' => 'Signals pulled into the inbox', 'changes' => false, 'summary' => '{actor} pulled new signals into the signal inbox'],
    'crm.signal_topic.added' => $e('Signal inbox', 'signal_topic') + ['label' => 'Signal topic added', 'summary' => '{actor} added the signal topic {subject}', 'fields' => ['name' => ['label' => 'Name'], 'topic_type' => ['label' => 'Kind']]],
];

// Messages the CRM sends. These routes are only DECLARED (nothing in the oracle runs them): a send leaves the building and cannot be undone.
$types += [
    'crm.email.sent' => $mail + ['label' => 'Email sent', 'changes' => false, 'summary' => '{actor} sent an email from the CRM'],
    'crm.emails.sent_in_bulk' => $mail + ['label' => 'Emails sent in bulk', 'changes' => false, 'summary' => '{actor} sent an email to several people from the CRM'],
    'crm.sms.sent' => $sms + ['label' => 'SMS sent', 'changes' => false, 'summary' => '{actor} sent a text message from the CRM'],
    'crm.sms.sent_in_bulk' => $sms + ['label' => 'SMS sent in bulk', 'changes' => false, 'summary' => '{actor} sent a text message to several people from the CRM'],
    'crm.whatsapp.sent' => $whatsapp + ['label' => 'WhatsApp message sent', 'changes' => false, 'summary' => '{actor} sent a WhatsApp message from the CRM'],
    'crm.whatsapp.sent_in_bulk' => $whatsapp + ['label' => 'WhatsApp sent in bulk', 'changes' => false, 'summary' => '{actor} sent a WhatsApp message to several people from the CRM'],
    'crm.agent.run_started' => $crmAgent + ['label' => 'CRM agent started', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} started a CRM agent'],
    'crm.agent.run_cancelled' => $crmAgent + ['label' => 'CRM agent run cancelled', 'tier' => 'activity', 'changes' => false, 'summary' => '{actor} cancelled a CRM agent run'],
];

// GTM, the portfolio, identities and the agent studio: change routes that recorded nothing.
$types += [
    'crm.gtm_campaign.target_removed' => $gtmCampaign + ['label' => 'Target removed from a campaign', 'changes' => false, 'summary' => '{actor} removed a target from the campaign {subject}'],
    'crm.portfolio_offer.created' => $portfolio + ['label' => 'Sub-product About created', 'summary' => '{actor} created the About of the sub-product {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'offer_id' => ['label' => 'Code'], 'parent_product' => ['label' => 'Product'], 'readiness_status' => ['label' => 'Readiness'],
        'deployment_model' => ['label' => 'Deployment'], 'pricing_model' => ['label' => 'Pricing'], 'typical_deal_band' => ['label' => 'Typical deal size'],
    ]],
    'crm.portfolio_offer.updated' => $portfolio + ['label' => 'Sub-product About changed', 'summary' => '{actor} changed the About of the sub-product {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'parent_product' => ['label' => 'Product'], 'readiness_status' => ['label' => 'Readiness'],
        'deployment_model' => ['label' => 'Deployment'], 'pricing_model' => ['label' => 'Pricing'], 'typical_deal_band' => ['label' => 'Typical deal size'],
    ]],
    'crm.portfolio_offer.deleted' => $portfolio + ['label' => 'Sub-product About deleted', 'changes' => false, 'summary' => '{actor} deleted the About of the sub-product {subject}'],
    'crm.portfolio_offer.imported' => $portfolio + ['label' => 'Sub-product Abouts imported', 'changes' => false, 'summary' => '{actor} imported sub-product Abouts from a file'],
    'crm.portfolio_offer.readiness_confirmed' => $portfolio + ['label' => 'Sub-product readiness confirmed', 'summary' => '{actor} confirmed the readiness of the sub-product {subject}', 'fields' => [
        'readiness_confirmed' => ['label' => 'Readiness confirmed', 'type' => 'bool'], 'readiness_status' => ['label' => 'Readiness'],
    ]],
    'crm.sales_kit.item_added' => $kit + ['label' => 'Sales kit item added', 'changes' => false, 'summary' => '{actor} added an item to the sales kit of a product'],
    'crm.sales_kit.item_changed' => $kit + ['label' => 'Sales kit item changed', 'changes' => false, 'summary' => '{actor} changed an item of the sales kit of a product'],
    'crm.sales_kit.item_removed' => $kit + ['label' => 'Sales kit item removed', 'changes' => false, 'summary' => '{actor} removed an item from the sales kit of a product'],
    'crm.sales_kit.link_shared' => array_replace($kit, ['tier' => 'security']) + ['label' => 'Sales kit item shared by link', 'changes' => false, 'summary' => '{actor} made a public share link for an item of the sales kit'],
    'crm.sales_kit.link_stopped' => array_replace($kit, ['tier' => 'security']) + ['label' => 'Sales kit share link stopped', 'changes' => false, 'summary' => '{actor} stopped the public share link of a sales kit item'],
    'crm.org_identity.updated' => $orgAccount + ['label' => 'Organisation identity changed', 'summary' => '{actor} changed the organisation identity {subject}', 'fields' => [
        'name' => ['label' => 'Name'], 'lifecycle' => ['label' => 'Lifecycle', 'type' => 'status'], 'owner_user_id' => $person('Owner'),
    ]],
    'crm.org_identity.link_decided' => $orgAccount + ['label' => 'Possible duplicate decided', 'changes' => false, 'summary' => '{actor} confirmed or rejected that two records are the same organisation'],
    'crm.org_identity.crm_organization_created' => $orgAccount + ['label' => 'CRM organization made from an identity', 'changes' => false, 'summary' => '{actor} made the CRM organization of the identity {subject}'],
];

// The agent studio (`api/agentic/*`): agents, their configuration, runs, workflows. An agent's configuration holds secrets (`agentic_agent_configs.secrets`): never tracked, only that it changed.
// Starting a run or a workflow, analysing and invoking a tool call a model or a tool: those routes are declared and never executed by the oracle.
$agentFields = [
    'name' => ['label' => 'Name'],
    'description' => ['label' => 'Description'],
    'module' => ['label' => 'Module'],
    'sub_module' => ['label' => 'Screen'],
    'role' => ['label' => 'Role'],
    'model' => ['label' => 'Model'],
    'temperature' => ['label' => 'Creativity', 'type' => 'number'],
    'max_tokens' => ['label' => 'Longest answer', 'type' => 'number'],
    'status' => ['label' => 'Status', 'type' => 'status'],
    'system_prompt' => ['label' => 'Instructions'],
];
$workflowFields = [
    'name' => ['label' => 'Name'],
    'description' => ['label' => 'Description'],
    'mode' => ['label' => 'Mode'],
    'status' => ['label' => 'Status', 'type' => 'status'],
];
$agenticWorkflow = $e('Agent studio', 'agent_workflow');
$agenticRun = $e('Agent studio', 'agent_run', 'activity');

$types += [
    'crm.agentic_agent.created' => $agentic + ['label' => 'Agent created', 'summary' => '{actor} created the agent {subject}', 'fields' => $agentFields],
    'crm.agentic_agent.updated' => $agentic + ['label' => 'Agent changed', 'summary' => '{actor} changed the agent {subject}', 'fields' => $agentFields],
    'crm.agentic_agent.status_changed' => $agentic + ['label' => 'Agent switched', 'summary' => '{actor} changed the status of the agent {subject}', 'fields' => ['status' => $agentFields['status']]],
    'crm.agentic_agent.cloned' => $agentic + ['label' => 'Agent copied', 'summary' => '{actor} made a copy of the agent {subject}', 'fields' => $agentFields],
    'crm.agentic_agent.deleted' => $agentic + ['label' => 'Agent deleted', 'changes' => false, 'summary' => '{actor} deleted the agent {subject}'],
    'crm.agentic_agent.config_saved' => $agentic + ['label' => 'Agent settings saved', 'changes' => false, 'summary' => '{actor} saved the settings of the agent {subject} (secret values are never shown)'],
    'crm.agentic_agent.config_cleared' => $agentic + ['label' => 'Agent settings cleared', 'changes' => false, 'summary' => '{actor} cleared the settings of the agent {subject}'],
    'crm.agentic_run.started' => $agenticRun + ['label' => 'Agent run started', 'changes' => false, 'summary' => '{actor} ran an agent'],
    'crm.agentic_run.cancelled' => $agenticRun + ['label' => 'Agent run cancelled', 'changes' => false, 'summary' => '{actor} cancelled an agent run'],
    'crm.agentic_run.changed' => $agenticRun + ['label' => 'Agent run changed', 'changes' => false, 'summary' => '{actor} changed an agent run'],
    'crm.agentic_run.deleted' => $agenticRun + ['label' => 'Agent run deleted', 'changes' => false, 'summary' => '{actor} deleted an agent run'],
    'crm.agentic_run.task_added' => $agenticRun + ['label' => 'Task added to an agent run', 'changes' => false, 'summary' => '{actor} added a task to an agent run'],
    'crm.agentic_workflow.created' => $agenticWorkflow + ['label' => 'Agent workflow created', 'summary' => '{actor} created the agent workflow {subject}', 'fields' => $workflowFields],
    'crm.agentic_workflow.updated' => $agenticWorkflow + ['label' => 'Agent workflow changed', 'summary' => '{actor} changed the agent workflow {subject}', 'fields' => $workflowFields],
    'crm.agentic_workflow.deleted' => $agenticWorkflow + ['label' => 'Agent workflow deleted', 'changes' => false, 'summary' => '{actor} deleted the agent workflow {subject}'],
    'crm.agentic_workflow.step_added' => $agenticWorkflow + ['label' => 'Agent workflow step added', 'changes' => false, 'summary' => '{actor} added a step to the agent workflow {subject}'],
    'crm.agentic_workflow.step_changed' => $agenticWorkflow + ['label' => 'Agent workflow step changed', 'changes' => false, 'summary' => '{actor} changed a step of the agent workflow {subject}'],
    'crm.agentic_workflow.step_removed' => $agenticWorkflow + ['label' => 'Agent workflow step removed', 'changes' => false, 'summary' => '{actor} removed a step from the agent workflow {subject}'],
    'crm.agentic_workflow.run_started' => array_replace($agenticWorkflow, ['tier' => 'activity']) + ['label' => 'Agent workflow run started', 'changes' => false, 'summary' => '{actor} ran the agent workflow {subject}'],
    'crm.agentic_workflow.step_run_changed' => array_replace($agenticWorkflow, ['tier' => 'activity']) + ['label' => 'Agent workflow step run changed', 'changes' => false, 'summary' => '{actor} changed the result of a step of an agent workflow run'],
    'crm.agentic_message.sent' => $e('Agent studio', 'agent_message', 'activity') + ['label' => 'Message between agents', 'changes' => false, 'summary' => '{actor} recorded a message between two agents of a workflow'],
    'crm.agentic_reflection.analysed' => $e('Agent studio', 'agent_reflection', 'activity') + ['label' => 'Agent reflection analysed', 'changes' => false, 'summary' => '{actor} asked for an analysis of how the agents are doing'],
    'crm.agentic_optimization.updated' => $e('Agent studio', 'agent_suggestion') + ['label' => 'Agent suggestion decided', 'changes' => false, 'summary' => '{actor} updated a suggestion for improving the agents'],
    'crm.agentic_tool.invoked' => $e('Agent studio', 'agent_tool_call', 'activity') + ['label' => 'Agent tool used', 'changes' => false, 'summary' => '{actor} used an agent tool'],
];

return $types;
