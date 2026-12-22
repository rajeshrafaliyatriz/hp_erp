# The task exactly as the owner pasted it (14 Dec 2026)

Saved verbatim so that no session has to rely on a chat summary. Do not edit the three blocks below; corrections go in `../00-PROGRESS.md`. Typos are the owner's and are kept.

The owner's answers to my three questions on 14 Dec 2026 are at the end (section "Owner's answers"). The two test recipients he gave are NOT written here: they live only in the local `.env` of hp_erp (keys `COMM_TEST_ALLOWLIST_EMAIL`, `COMM_TEST_ALLOWLIST_PHONE`) and are shown below as `<TEST_EMAIL>` and `<TEST_PHONE>`.

---

## Block 1. The owner's instruction about how to treat the task

i want a deeper version of this task ,not a bigger one . before rewriting it :
1) say what a top proffetional in this field would do here that i'm not asking for ;
2)name the rawest material they would start from instead of what has already been digested for me ;
3)name the specific methods and tools they would use ;
4)say what , other than you or me , would show the result is right . then write my prompt  to ask for exactly that and use for the complete task

---

## Block 2. The standing execution rules (apply to the whole task)

Complete all the assigned tasks properly, one by one, in a systematic and organized manner.

Before starting the implementation, create a detailed execution plan and divide the entire work into clear, manageable steps.

Follow these instructions throughout the execution:

### 1. Plan Before Execution
Understand all the requirements thoroughly and create a comprehensive step-by-step implementation plan before starting any work. Identify task dependencies and determine which tasks can be executed independently and in parallel.

### 2. Consistent Effort and Quality
Maintain the same level of effort, attention to detail, accuracy, and quality throughout every step. Do not compromise the quality of later tasks as the work progresses.

### 3. Documentation and Progress Tracking
Maintain a dedicated progress document that includes:
- Original requirements
- Detailed implementation plan
- Completed and pending tasks
- Current execution status
- Important technical decisions
- Modified files and components
- Identified issues and their solutions
- Testing and verification results

Update and save this document after completing each significant step.

### 4. Context Preservation
Since the work may require a long session, there is a possibility of session expiration, context loss, or important details being missed during context compaction. To prevent this, regularly save the complete progress and relevant context in the documentation.

Do not rely entirely on the current conversation context.

### 5. Resume Work Without Context Loss
Whenever a new session starts or context compaction occurs, read the saved documentation, review the original requirements, understand the current progress, and continue from where the work was left off without missing any important details or unnecessarily repeating completed work.

### 6. Avoid Hallucinations and Unsupported Assumptions
Do not make unsupported assumptions, generate inaccurate information, or implement anything based on hallucinations.

Always verify the existing functionality, codebase, architecture, dependencies, database structure, and relevant requirements before making changes.

### 7. Parallel Agent Execution
Utilize multiple agents wherever parallel execution is possible and supported to improve development speed and overall efficiency.

- Divide independent tasks among multiple agents.
- Assign clear responsibilities and boundaries to each agent.
- Allow development, codebase analysis, testing, and documentation agents to work simultaneously wherever possible.
- Avoid unnecessary sequential execution of independent tasks.
- Ensure proper coordination between agents to prevent duplicate work, conflicting code changes, and inconsistent implementations.
- Maintain a shared progress document so that all agents remain aligned with the original requirements and current implementation status.
- Review and integrate the work completed by parallel agents to ensure overall system consistency.

### 8. Efficient Testing and Validation
Testing should be properly planned and optimized so that it does not unnecessarily delay or block development.

- Create an efficient testing strategy before starting implementation.
- Run development and testing activities in parallel wherever possible.
- Utilize dedicated testing agents while development agents continue implementing other independent tasks.
- Prioritize targeted testing of modified features and affected dependencies instead of repeatedly testing the entire application.
- Avoid unnecessary, repetitive, and time-consuming testing activities.
- Use automated tests wherever practical to reduce manual effort and execution time.
- Perform quick validation after each implementation and conduct broader integration and regression testing at appropriate milestones.
- Do not block unrelated development tasks while waiting for testing to complete.
- Resolve critical bugs immediately while allowing independent development work to continue.
- Do not repeatedly execute the same successful tests unless relevant code changes require revalidation.
- Complete testing within the shortest reasonable time without compromising functionality, reliability, security, or accuracy.

The objective is to maintain a continuous development workflow while ensuring that testing is efficient, reliable, and proportionate to the changes being implemented.

### 9. No Shortcuts or Incomplete Work
Do not skip any requirements, take unnecessary shortcuts, reduce effort, or leave tasks partially implemented.

Give equal importance to every requirement, regardless of its complexity. Optimize execution time through better planning, parallel processing, and efficient resource utilization rather than compromising implementation quality.

### 10. Continuous Execution
Continue working systematically until all assigned tasks are fully implemented, tested, and verified.

Do not stop unnecessarily, become less thorough as the session progresses, or consider the entire assignment complete simply because some tasks have been completed.

If a session limit or genuine technical blocker prevents further execution, save the exact progress, document the remaining work, and preserve all necessary context so that execution can resume smoothly.

### 11. Final Verification and Completion Report
Once all tasks are completed, review the original requirements against the final implementation to ensure that nothing has been missed.

Prepare a final completion report containing:
- All implemented features and enhancements
- All resolved bugs
- Modified files and components
- Testing and verification results
- Integration and compatibility status
- Any remaining issues or limitations

Do not mark any task as completed unless it has actually been implemented and appropriately verified.

### Overall Objective

The primary objective is to achieve a complete, reliable, and production-ready implementation in the shortest reasonable execution time by utilizing parallel agents, efficient testing strategies, proper documentation, and continuous development.

Maintain consistent quality, accuracy, attention to detail, and implementation standards throughout the entire process without unnecessary delays, redundant work, hallucinations, or incomplete implementations.

---

## Block 3. The task

# Platform Services – Unified Communication System: Complete Redesign, Consolidation, and Implementation

I am starting a new development session to review, redesign, and improve the existing Integration and Communication functionality across our entire platform.

The main objective is to build a unified, centralised, decentralised, scalable, and production-ready Communication System that can be used consistently across all modules.

## 1. Rename and Merge the Existing Menus

Currently, we have:

- **Integration** under Platform Services.
- **Communication** under Decentralise.
- Notification and email configuration under the My Profile section.
- Separate Gmail, Email, WhatsApp, SMS, and notification integrations within different modules.

I want to rename the existing **Integration** menu under Platform Services to **Communication** and merge the relevant functionality from Decentralise → Communication into this unified system.

However, do not simply rename the menu or combine the existing frontend screens.

First, thoroughly investigate both menus and understand their existing functionality, architecture, dependencies, configurations, and business logic.

Identify which functionality should be consolidated, which should remain accessible within individual modules, and which should be redesigned.

If the existing Integration menu contains unrelated third-party integrations that are not communication-related, identify them and recommend an appropriate location before moving or removing them.

The final result should be a properly designed, unified Communication System, not two existing systems placed under a single menu.

## 2. Review the Entire Platform

Before starting implementation, thoroughly investigate both project repositories and identify every existing communication-related feature across the platform.

Review all modules, screens, APIs, services, database tables, background jobs, and configurations related to:

- Email and Gmail.
- SMTP and other email providers.
- WhatsApp.
- SMS.
- In-app notifications.
- Push notifications, wherever applicable.
- Personal email configuration.
- Organisation-level communication configuration.
- Notification preferences.
- Communication templates.
- Automated notifications.
- Scheduled communications.
- Workflow-based communications.
- Communication history.
- Delivery status and failure handling.

Do not limit your investigation to Platform Services and Decentralise.

Review every module where communication functionality is currently implemented or required.

Identify duplicate implementations, inconsistent configurations, disconnected features, hardcoded settings, missing functionality, and unnecessary complexity.

Prepare a complete inventory of the existing communication functionality before redesigning the system.

## 3. Research Industry Standards and Design Skills

Before designing or implementing anything, conduct proper web research on how industry-leading enterprise platforms manage communication, notification preferences, messaging channels, provider integrations, and communication automation.

Study relevant enterprise communication platforms and software architecture patterns.

Understand how they handle:

- Multiple communication channels.
- Personal and organisation-level configurations.
- Provider connections.
- Sender identities.
- Communication templates.
- Notification preferences.
- Centralised and decentralised management.
- Automated communication.
- Delivery monitoring.
- Failure handling.
- Security and access control.

Also conduct proper web research to find the best available Claude Code design skills, frontend design skills, and UI/UX resources suitable for enterprise software.

Review their documentation, quality, capabilities, and compatibility with our existing project.

You must also review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Do not create an arbitrary design based only on your own assumptions.

Select suitable design skills based on your research and actually apply them throughout the design and implementation process.

Review the existing design system and use the selected skills to create a consistent, professional, and production-grade interface.

Document which design skills you selected, why you selected them, and how you applied them.

## 4. Design a Unified Communication Architecture

I do not want separate communication systems operating independently across different modules.

There should be one reusable communication architecture that supports the entire platform.

Review and redesign all necessary layers:

- Frontend.
- Backend.
- Database.
- APIs.
- Communication services.
- Provider integrations.
- Background workers.
- Message queues.
- Notification services.
- Communication templates.
- User preferences.
- Delivery tracking.
- Error handling.
- Retry mechanisms.
- Audit logging.
- Role-based permissions.
- Tenant isolation.

The architecture should allow different modules to send and manage communications without implementing their own separate Email, Gmail, WhatsApp, or SMS integration logic.

Use a reusable provider-based architecture so that additional communication providers can be supported in the future without redesigning the entire system.

Do not use temporary fixes, hardcoded logic, duplicate services, or unnecessary workarounds.

Before making major architectural changes, explain the proposed architecture, its benefits, and its impact on existing functionality in simple Gujarati.

## 5. Centralised Communication Management

The new **Platform Services → Communication** menu should act as the central communication management location for the platform.

Depending on their permissions, authorised users should be able to manage:

- Communication channels.
- Connected providers and accounts.
- Email and Gmail configurations.
- WhatsApp configurations.
- SMS configurations.
- Sender identities.
- Communication templates.
- Default communication settings.
- Organisation and department configurations.
- Module-specific communication settings.
- Automated communication rules.
- Notification preferences and policies.
- Communication history.
- Delivery status.
- Failed communications.
- Connection testing and troubleshooting.

Users should be able to understand which communication channels are connected, which are active, which modules are using them, and whether they are working correctly.

The central interface should provide meaningful visibility and control without becoming an unnecessarily complicated administration panel.

Determine the appropriate screen structure based on research and actual user requirements.

## 6. Decentralised Communication Management

Although we are creating a unified central communication system, individual modules must still be able to access and manage relevant communication functionality directly from their own screens.

For example:

- HR should be able to send employee onboarding communications.
- LMS should be able to send course enrolment and completion notifications.
- Capability Intelligence should be able to send competency gap and assessment notifications.
- Performance Management should be able to send review reminders.
- Recruitment should be able to communicate with candidates.
- Task Management should be able to send task assignment and deadline notifications.
- Individual users should be able to manage their personal communication preferences.

These are illustrative examples. Investigate all actual modules and their communication requirements.

Users should not be forced to visit Platform Services every time they need to send a message or configure an authorised module-specific notification.

Both centralised and decentralised interfaces must use the same underlying communication services, configurations, permissions, templates, and delivery records.

Do not create separate communication engines or duplicate provider configurations for individual modules.

Changes made through an authorised decentralised interface should be reflected consistently in the central system, wherever applicable.

## 7. Unify My Profile Notification and Email Settings

Our My Profile section already contains a Notification tab and email configuration functionality.

Thoroughly review this existing functionality and integrate it with the new unified Communication System.

The system should properly distinguish between:

- Personal communication accounts.
- Personal notification preferences.
- Organisation-level communication accounts.
- Department-level communication configurations.
- Module-level communication settings.
- Mandatory system notifications.
- Optional notifications.

For example, if a user connects their personal Gmail account through My Profile, that account should be registered through the same central communication architecture rather than creating an independent Gmail integration.

The user should be able to manage their own account and preferences through My Profile, while authorised administrators should have appropriate visibility and management capabilities through Platform Services.

However, administrators must not automatically gain access to private email contents, credentials, or personal messages simply because the communication architecture is centralised.

Define proper ownership, visibility, access control, and configuration inheritance rules.

Avoid asking users to configure the same email account or communication provider separately in multiple modules.

## 8. Communication Configuration and Inheritance

Design a proper configuration hierarchy so that communication settings can be managed at different levels.

Consider the following scopes:

- Tenant.
- Organisation.
- Department.
- Team.
- Module.
- Role.
- Individual user.

Investigate which scopes are actually required by our product.

Define clear rules for how configurations are inherited, overridden, and applied.

For example, an organisation may configure a default email account for system notifications, while a department may use a dedicated email account for its own communications.

Similarly, an individual employee may configure personal notification preferences without changing the organisation's mandatory communication policies.

The system should clearly explain which configuration is currently being used and why.

Do not create conflicting or unpredictable configuration behaviour.

## 9. Communication Templates and Automation

Review all existing communication templates and automated notification functionality across the platform.

Create or improve a reusable communication template system wherever required.

The system should support appropriate capabilities such as:

- Email templates.
- WhatsApp templates.
- SMS templates.
- In-app notification templates.
- Dynamic placeholders.
- Template previews.
- Module-specific templates.
- Organisation-specific templates.
- Template activation and deactivation.
- Template validation.
- Test communications.

Review how the Communication System should integrate with the existing Workflows and Schedules architecture.

For example:

- A workflow identifies a competency gap and sends a notification.
- A schedule sends a reminder before an assessment deadline.
- A task assignment triggers an email or WhatsApp notification.
- An approval request sends an in-app notification to the appropriate user.

The Communication System should handle communication configuration, message preparation, delivery, and delivery tracking.

The Workflows and Schedules system should handle automation triggers, conditions, timing, and orchestration.

Do not build another independent workflow or scheduling engine inside the Communication System.

Another development session may already be working on Workflows and Schedules, so coordinate the integration architecture carefully.

## 10. Complete Frontend and User Experience Redesign

I want the entire Communication System to have a clean, modern, professional, and industry-standard design.

The interface must be suitable for a real production environment, not a prototype, demonstration, or AI-generated admin panel.

Think from the perspective of a real human user.

Remember that users cannot see the backend, database, APIs, or internal architecture. They only interact with the frontend screens.

Even if the backend is technically excellent, the feature is not useful if users cannot easily understand and operate it.

A non-technical user should be able to:

- Connect a communication account.
- Configure a communication channel.
- Understand the purpose of each setting.
- Test whether a connection works.
- Create and manage communication templates.
- Configure notification preferences.
- Send a communication.
- Understand which account will be used.
- Check whether a message was successfully delivered.
- Identify why a communication failed.
- Resolve common configuration problems.

Avoid:

- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Complicated forms.
- Unnecessary scrolling.
- Duplicate information.
- Confusing navigation.
- Excessive technical terminology.
- Unnecessary buttons.
- Placeholder functionality.
- Mock data.
- Non-functional actions.

Use proper information architecture, meaningful navigation, clear status indicators, helpful empty states, appropriate validation, and progressive disclosure.

Follow the existing design system and apply the researched design skills throughout the implementation.

Every screen, field, button, and action should have a clear purpose.

## 11. Actual Communication Delivery and Monitoring

Creating a communication configuration is not enough. The actual communication delivery process must work reliably.

Verify that:

- Connected email accounts can send emails successfully.
- Gmail integrations work with the appropriate authentication and permissions.
- WhatsApp messages are sent through properly configured providers.
- SMS messages are sent through properly configured providers.
- In-app notifications reach the correct users.
- Automated communications execute correctly.
- Scheduled communications are delivered at the correct time.
- Communication preferences are respected.
- Mandatory notifications follow organisation policies.
- Failed communications are recorded properly.
- Retry mechanisms do not send duplicate messages.
- Communication records remain consistent across all modules.
- Background processing works reliably in the live environment.

The frontend should clearly display meaningful communication statuses, such as Pending, Queued, Sent, Delivered, Failed, or other statuses supported by the relevant provider.

Do not show a message as delivered if the provider only confirms that it was accepted for sending.

Users should be able to understand what was sent, when it was sent, which channel was used, and whether the communication succeeded or failed.

Do not claim that an integration works unless it has actually been tested.

If provider credentials, API access, approved templates, or other external requirements are unavailable, clearly document the blocker.

## 12. Security, Privacy, and Permissions

Communication systems handle sensitive information, so security and privacy must be considered throughout the architecture.

Verify and implement appropriate controls for:

- Role-based permissions.
- Tenant isolation.
- Personal account ownership.
- Organisation account ownership.
- Secure credential storage.
- OAuth token management.
- Token expiration and refresh.
- Provider webhook verification.
- Sender authorisation.
- Communication history visibility.
- Sensitive message content.
- Audit logging.
- Rate limiting.
- Duplicate message prevention.
- Communication consent and opt-out preferences wherever applicable.

Never expose passwords, API keys, access tokens, or provider secrets through the frontend, logs, documentation, or API responses.

Ensure that users cannot send communications using accounts or sender identities they are not authorised to use.

Centralising communication functionality must not compromise personal privacy or tenant security.

## 13. Identify and Resolve All Feature and Process Gaps

Independently investigate the entire existing communication system.

Identify all:

- Existing bugs.
- Missing features.
- Incomplete workflows.
- Process gaps.
- Architecture problems.
- Database inconsistencies.
- Duplicate integrations.
- Security issues.
- Frontend and backend integration problems.
- UI/UX issues.
- Communication delivery failures.
- Missing monitoring functionality.
- Features that cannot be managed through the frontend.

Maintain a complete numbered checklist of all identified problems.

Resolve them systematically, one by one, in the correct dependency order.

For every problem, document:

- Current behaviour.
- Root cause.
- Expected behaviour.
- Proposed solution.
- Affected modules and files.
- Implementation details.
- Testing results.
- Completion status.

If a missing feature is necessary to complete an existing approved business process, implement it properly.

If a new business decision or major change in product behaviour is required, explain it to me in simple Gujarati with a practical example and your recommended solution before implementing it.

Do not leave incomplete functionality or disconnected processes behind without clearly documenting the reason.

## 14. Database Migration and Existing Data Preservation

Since we are consolidating multiple existing communication systems, carefully review all existing database structures and stored configurations.

Identify duplicate tables, services, configurations, templates, communication records, and provider connections.

Prepare a proper migration strategy to consolidate existing valid data into the unified architecture.

Ensure that:

- Existing communication configurations are preserved.
- Existing valid provider connections continue working.
- Existing user preferences are preserved.
- Existing templates and communication history are not lost.
- Existing module integrations continue working.
- Tenant and user ownership remain correct.
- Existing references and dependencies are preserved.
- Database migrations are tested and reversible wherever possible.

Do not delete existing tables, configurations, or records simply because a new architecture has been introduced.

Take appropriate backups and verify the migration before removing obsolete functionality.

Do not perform destructive or irreversible live database operations without my approval.

## 15. Important: Parallel Development Sessions

Other development sessions are currently working on different Platform Services menus, including Workflows and Schedules.

You must work carefully because these sessions may be modifying the same repositories, shared components, services, APIs, navigation, permissions, or database.

Before making changes:

- Check the current Git status in both project repositories.
- Review existing committed and uncommitted changes.
- Identify shared files and potential conflicts.
- Use an isolated Git branch or worktree wherever appropriate.
- Limit your changes to Communication and its necessary dependencies.
- Do not overwrite, revert, delete, or interfere with another session's work.
- Do not create conflicting database migrations.
- Coordinate changes to shared services and module integrations.
- Do not commit unrelated changes belonging to another session.
- Do not perform force pushes or destructive Git operations.
- Do not deploy changes that could overwrite another session's live deployment.

Pay particular attention to the integration between Communication and Workflows and Schedules.

If another session is actively modifying a shared dependency, coordinate the interface and implementation rather than creating a duplicate solution.

Maintain a separate progress document for the Communication System.

If a genuine conflict cannot be resolved safely, inform me before proceeding.

## 16. Complete End-to-End Testing

After completing the redesign and implementation, perform comprehensive end-to-end testing.

Test all applicable scenarios, including:

- Connecting personal and organisation-level communication accounts.
- Configuring Email, Gmail, WhatsApp, and SMS providers.
- Sending test communications.
- Managing notification preferences through My Profile.
- Managing central communication configurations.
- Managing module-specific communication settings.
- Creating and using communication templates.
- Sending automated notifications.
- Sending scheduled communications.
- Viewing communication history.
- Monitoring successful and failed deliveries.
- Retrying failed communications.
- Preventing duplicate messages.
- Verifying role-based permissions.
- Verifying tenant isolation.
- Verifying configuration inheritance.
- Verifying integration with Workflows and Schedules.
- Verifying communication functionality across all relevant modules.

Use controlled test accounts, approved recipients, and safe test records.

Do not send unintended emails, WhatsApp messages, SMS messages, or notifications to real employees or external recipients during testing.

Test the actual frontend, backend, database, background workers, and provider integrations.

Run relevant automated tests and regression tests.

Do not use scripts or direct database changes to bypass missing frontend functionality and then claim that the complete user workflow is working.

## 17. Final Report and Gujarati User Guide

After completing the investigation, redesign, implementation, and testing, provide a detailed report in simple Gujarati explaining:

- How the previous Integration and Communication systems worked.
- What problems you identified.
- Why consolidation was necessary.
- What architecture you selected.
- What design skills you researched and used.
- What frontend, backend, and database changes you made.
- How centralised and decentralised communication management works.
- How My Profile notification and email settings are connected.
- How different modules use the same Communication System.
- How communication providers and accounts are managed.
- How Workflows and Schedules integrate with Communication.
- How communication delivery, monitoring, and failure handling work.
- What testing you performed.
- Which functionality is verified on the live environment.
- Which issues or external dependencies remain.
- Whether the system is ready for production use.

Also prepare a complete, practical Gujarati step-by-step user guide containing:

- Exact live screen URLs.
- Required user roles.
- Screen and tab names.
- Buttons to click.
- Forms to fill out.
- Example configuration values without exposing credentials.
- Expected results.
- Verification steps.
- Common problems and troubleshooting instructions.

The guide should allow a non-technical person to independently configure and test the Communication System through the actual frontend.

## Final Instructions

Think like an experienced enterprise software architect, product designer, frontend engineer, backend engineer, database architect, security engineer, and real end user.

I do not want multiple disconnected communication systems across our platform.

I want one properly designed, reusable Communication System that works consistently across all modules, while supporting both centralised and decentralised management.

The existing Integration and Communication menus, My Profile notification settings, and separate module-level communication integrations should become part of a consistent and interconnected architecture wherever appropriate.

Do not simply merge screens or rename menus.

Conduct proper research, select and use appropriate design skills, understand the existing architecture, design the correct solution, resolve all identified problems, and implement everything properly.

The final system must be easy to understand, easy to configure, reliable, secure, scalable, and suitable for a real production environment.

Do not build a prototype, use mock data, introduce temporary workarounds, or report unverified results.

Remember that real users interact with the frontend, not the backend. Every important feature and process must be understandable and manageable through the actual screens.

Respect the ongoing work in parallel development sessions.

Once the Communication System has been fully reviewed, redesigned, implemented, and tested, inform me in simple Gujarati and wait for my confirmation before moving to another Platform Services menu.

---

## Owner's answers (14 Dec 2026, to my three questions during planning)

1. **Real test delivery:** "you can test on the `<TEST_EMAIL>`, `<TEST_PHONE>`". Only those two recipients may ever receive a real message. This is the owner's one dated exception to the "nothing sends e-mail, SMS or any message" rule of `Docs/agentic-crm/SESSION-RULES.md`.
2. **Database and commits:** "Yes, the same" as for Workflows and Schedules. Dev and live (db3) with safeguards (dry run, scratch-table probe, before-image, tested undo, one migration file at a time with `--path=`, check by SELECT, one `DB-CHANGELOG.md` row per change). Commits: my own files by explicit path on `Milan-2` / `milan1`; never push; no new branches. Not covered: deleting data, dropping tables, deploying, pushing.
3. **Personal Gmail:** "Google sign-in, send-only" (recommended option). Built with the send-only scope; hidden and documented as blocked until the owner supplies a Google Cloud OAuth client.
