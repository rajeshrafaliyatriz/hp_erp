# How other platforms model "schedule" against "workflow" (web read, 14 Dec 2026)

**Status: AGENT-READ.** A read-only web agent fetched the vendors' own documentation pages and returned the URL and a quote for each. I have not re-opened the pages myself. A quote below is exactly what the agent returned; where a page could not be read the agent said so and I make no claim about that vendor.

## Result

| Platform | URL actually read | Quote (as returned) | Model |
|---|---|---|---|
| Microsoft Power Automate | https://learn.microsoft.com/en-us/power-automate/run-scheduled-tasks | "Create a scheduled cloud flow from blank, then configure its Recurrence trigger and actions in the designer." | **a trigger of the flow** |
| n8n | https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.scheduletrigger/ | "If a workflow uses the Schedule node as a trigger, make sure that you save and publish the workflow." | **a trigger of the flow** |
| Zapier | https://help.zapier.com/hc/en-us/articles/8496288648461-Schedule-Classic-Zaps-to-run-at-specific-intervals | "Schedule by Zapier is a built-in tool that lets you set up a Classic Zap to run on a specific interval." | **a trigger of the flow** |
| Apache Airflow | https://airflow.apache.org/docs/apache-airflow/stable/core-concepts/dag-run.html | "An Airflow Dag defined with a start_date, possibly an end_date, and a non-asset schedule, defines a series of scheduled run times which the scheduler turns into individual Dag runs and executes." | **a property of the flow** (the `schedule` argument of the DAG) |
| Temporal | https://docs.temporal.io/schedule | "A Schedule has an identity and is independent of a Workflow Execution." and "A Schedule contains instructions for starting a Workflow Execution at specific times." and, under Limitations, "Internally, a Schedule is implemented as a Workflow." | **a separate object whose only job is to start a Workflow Execution** |
| Salesforce Flow Builder (schedule-triggered flow) | https://help.salesforce.com/s/articleView?id=sf.flow_concepts_scheduled.htm&type=5 | NOT FOUND: the page is a client-side shell with no article text | no claim |
| ServiceNow Flow Designer | https://docs.servicenow.com/ redirected to a landing page | NOT FOUND | no claim |

## What this means for us

- **Correction of my own earlier sentence.** The approved plan said a schedule "is how Temporal, Power Automate, Salesforce scheduled flows and n8n model it" as a trigger. That was wrong for Temporal (a separate object) and unchecked for Salesforce. The accurate statement: in **four of the five platforms whose pages could be read**, the schedule is a trigger or a property of the flow, one thing to the user; in **Temporal** it is its own object, but its only purpose is to start a workflow. **In no platform does a schedule exist without something to run, and in every platform a workflow can run without a schedule** (manual, event, API).
- That is exactly the design in `CONTRACT.md`: ONE thing for the person (a workflow with a trigger of kind `schedule`); in the database the schedule is its own table linked one-to-one (the Temporal shape), which keeps the due-scan one index.

## Daylight saving: what the platforms actually promise (agent-read, quotes as returned)

- **Airflow** (https://airflow.apache.org/docs/apache-airflow/stable/authoring-and-scheduling/timezone.html): "Time zone aware Dags that use cron schedules respect daylight savings time." and, about datetimes in code, "during DST transitions, some datetimes don't exist or are ambiguous. In such situations, pendulum raises an exception." Timedelta schedules "do not adjust for daylight savings time when scheduling subsequent runs." The page does not say what the scheduler does with a cron tick that falls in a skipped or repeated hour.
- **Temporal, legacy Cron Jobs** (https://docs.temporal.io/cron-job): "it might run zero, one, or two times in a day! The Cron library that we use does not do any special handling of DST transitions." and "...when clocks 'spring forward' for DST, and Cron jobs that fall in the 2 AM hour are skipped." The same page says: "We recommend using Schedules instead of Cron Jobs." The Schedules page has no DST text; its only zone sentence is "By default, calendar-based expressions are interpreted in UTC."
- **Azure Logic Apps recurrence** (https://learn.microsoft.com/en-us/azure/logic-apps/concepts-schedule-automated-recurring-tasks-workflows; Azure, not Power Automate): "Triggers that start between 2:00 AM - 3:00 AM might have problems because DST changes happen at 2:00 AM, which might cause the start time to become invalid or ambiguous."
- Not documented on the pages read: Power Automate (a Time zone field only), n8n ("The node relies on the timezone setting."), Zapier ("Schedule triggers use the timezone set in your Zapier account, not the timezone set in your Classic Zap.").

**Reading:** the platforms either leave the gap and the overlap undefined, or document that the naive cron approach skips or doubles a run (this is also what Laravel's scheduler does, `Event::expressionPasses`, read in source). Our contract defines both explicitly (RFC 5545 convention) and proves them against an independent implementation. That is a point where we go further than the documentation of the platforms, so the proof matters more.

## Notes from the agent

- Some fetched pages contained text aimed at AI agents (llms.txt, retrieval and feedback API URLs, an MCP mention, "reporting rules" blocks). The agent did not follow any of it.
- Start URLs were the agent's own documentation paths, not links from another page. All loaded except Salesforce (shell) and ServiceNow (redirect).
