# The task exactly as the owner pasted it (14 Dec 2026)

Saved verbatim so that no session has to rely on a chat summary. Do not edit the three blocks below; corrections go in `../00-PROGRESS.md`.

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

# Platform Services – Workflows and Schedules: Complete Review, Redesign, and Implementation

I am starting a new session to work on the following two menus under **Platform Services**, accessible through the nine-grid navigation menu:

- Workflows
- Schedules

Our objective is to make these features fully functional, interconnected, scalable, user-friendly, and production-ready.

## 1. Understand the Relationship Between Workflows and Schedules

First, thoroughly investigate the existing Workflows and Schedules functionality, including the frontend, backend, APIs, database structure, business logic, and integration with other modules.

My first question is:

**Are Schedules a part of Workflows, or should they be treated as two independent features?**

Conduct proper research on how industry-leading enterprise platforms handle workflows, automation, scheduling, triggers, and background execution.

Understand and explain:

- What is the purpose of Workflows?
- What is the purpose of Schedules?
- How are they related?
- Can a workflow run without a schedule?
- Can a schedule exist without a workflow?
- Should they be managed through a single unified interface or separate screens?
- Which approach would be most suitable for our platform?

Explain your findings in simple Gujarati with practical, real-life examples.

If both features are closely related and combining them provides a better architecture and user experience, consolidate them into a single, well-designed solution.

Do not simply merge two screens at the frontend level. Design the complete architecture properly.

## 2. Complete Architecture Review and Redesign

If the existing architecture is incorrect, incomplete, or unsuitable for our requirements, redesign it properly across all layers:

- Frontend
- Backend
- Database
- APIs
- Workflow execution engine
- Scheduling engine
- Background jobs and workers
- Event-based triggers
- Role-based permissions
- Module integrations
- Execution history and monitoring
- Error handling and recovery

Do not use temporary fixes, hardcoded logic, shortcuts, or workarounds.

The solution must follow proper software architecture, database design, scalability, maintainability, security, and multi-tenant principles.

Before making major architectural changes, explain the proposed architecture, its benefits, and its impact on existing functionality.

Preserve existing valid data and working functionality during the redesign.

## 3. Custom Workflows and Schedules

Users should be able to create and manage custom workflows and schedules according to their requirements and permissions.

The system should support different scopes, including:

- Personal workflows for individual users.
- Workflows related to a user's own profile.
- Department-level workflows.
- Team-level workflows.
- Organisation-level workflows.
- Module-specific workflows.
- Cross-module workflows.
- Role-based workflows.
- Tenant-level workflows.

Users should only be able to create, view, modify, execute, or manage workflows and schedules within their authorised scope.

For example:

- An employee can create a personal reminder or recurring task.
- A department head can create a recurring departmental review process.
- An HR administrator can create an employee onboarding workflow.
- A learning administrator can schedule recurring employee assessments.
- An organisation administrator can create approval workflows across multiple modules.
- A capability administrator can create a workflow that automatically enrols employees in relevant courses when competency gaps are identified.

These are example use cases. Investigate the actual requirements and architecture before deciding how to implement them.

## 4. Centralised and Decentralised Workflow Management

The Workflows and Schedules system must support both centralised and decentralised management.

### Centralised Management

Platform Services should provide a central location where authorised users can:

- Create and manage workflows and schedules.
- View workflows across different modules.
- Monitor active, inactive, and scheduled workflows.
- View execution history.
- Monitor successful and failed executions.
- Manage permissions and ownership.
- Troubleshoot execution failures.
- Enable, disable, pause, or resume workflows wherever applicable.

### Decentralised Management

Individual modules should also be able to create, configure, and manage their relevant workflows and schedules directly from their own screens.

For example, users working within Capability Intelligence, LMS, HR, Performance Management, or other modules should not always need to navigate to Platform Services to configure module-specific automation.

Both centralised and decentralised interfaces must use the same underlying workflow and scheduling architecture.

Do not create separate workflow engines or duplicate business logic for individual modules.

The system must maintain consistent data, permissions, execution status, and configuration across all relevant screens.

## 5. Support Custom Workflows Across All Modules

The workflow and scheduling architecture should be reusable and extensible across the entire platform.

Investigate how all existing modules can integrate with the central workflow engine.

The architecture should support relevant capabilities such as:

- Manual triggers.
- Event-based triggers.
- Date and time-based triggers.
- Recurring schedules.
- Conditional logic.
- Multi-step workflows.
- Approval processes.
- Notifications.
- Task creation and assignment.
- Automated actions.
- Cross-module actions.
- Execution delays.
- Workflow execution history.
- Failure handling and retries.

Do not implement unnecessary features simply because other platforms provide them. Determine which capabilities are genuinely required for our product and design an extensible architecture accordingly.

Adding support for a new module in the future should not require redesigning the entire workflow engine.

## 6. Research the Best Claude Code Design Skills

Before starting the frontend redesign, conduct proper web research to find the best available Claude Code design skills, UI/UX skills, and frontend design resources suitable for building production-grade enterprise software.

Review their capabilities, quality, documentation, compatibility, and suitability for our platform.

Also review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Select the most suitable design skills and actually use them during the design and implementation process.

Do not simply mention the skills in the report without applying them.

The design must follow our existing design system while improving usability, consistency, accessibility, and visual quality.

## 7. Complete Frontend and User Experience Redesign

I want a clean, modern, professional, industry-standard interface.

The interface should not feel like a prototype, an AI-generated demo, or an unfinished admin panel.

Avoid:

- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Unnecessary scrolling.
- Complicated forms.
- Duplicate information.
- Excessive buttons.
- Confusing navigation.
- Unnecessary technical terminology.
- Placeholder functionality.
- Mock data.
- Buttons that do not perform real actions.

Design the interface from the perspective of a real human user, not just a developer.

Remember that users interact with the frontend. They do not see the backend architecture, database, or execution engine.

Even if the backend is technically excellent, the feature is not useful if users cannot easily understand and operate it through the frontend.

A non-technical user should be able to create, configure, activate, schedule, monitor, and troubleshoot a workflow without requiring technical assistance.

Every screen, form, button, status, and action should have a clear purpose.

Use progressive disclosure wherever appropriate so that basic workflows remain simple while advanced configuration is available when required.

## 8. Workflow and Schedule Execution

Creating a workflow or schedule is not enough. The actual execution process must work reliably.

Verify that:

- Workflows execute when their configured triggers occur.
- Scheduled workflows execute at the correct date and time.
- Recurring schedules execute according to their configuration.
- Time zones are handled correctly.
- Workflow conditions are evaluated correctly.
- Actions are executed in the correct order.
- Failed executions are recorded properly.
- Retries do not create duplicate records or actions.
- Background jobs continue working reliably in the live environment.
- Workflows respect tenant isolation and role-based permissions.
- Workflow changes do not unexpectedly affect existing executions.
- Workflow execution does not depend on a user keeping the website open.

Implement proper execution monitoring, error handling, retry policies, concurrency control, and audit logging wherever required.

Do not claim that scheduling or automation works if it requires manually running a script or background job every time.

## 9. Workflow Execution History and Monitoring

Users should be able to easily understand what happened when a workflow or schedule was executed.

The frontend should clearly display relevant information, including:

- Workflow name.
- Trigger type.
- Execution status.
- Last execution.
- Next scheduled execution.
- Execution start and completion time.
- Actions performed.
- Records affected.
- Successful and failed steps.
- Failure reasons.
- Retry status.
- Execution history.
- Workflow owner.
- Associated module.

Users should be able to understand why a workflow ran, what it did, whether it succeeded, and what went wrong if it failed.

Present this information in a clean, readable, and practical interface without exposing unnecessary technical complexity.

## 10. Identify and Resolve Existing Problems

Independently investigate the current Workflows and Schedules implementation.

Identify all existing:

- Bugs.
- Feature gaps.
- Process gaps.
- Architecture problems.
- Database inconsistencies.
- Security issues.
- Integration problems.
- UI/UX issues.
- Execution failures.
- Missing frontend functionality.

Maintain a numbered checklist of all identified problems.

Resolve them systematically, one by one, in the correct dependency order.

For every issue, document the root cause, proposed solution, implementation, testing results, and completion status.

If an important business decision is required, explain it to me in simple Gujarati with a practical example and your recommended solution before implementing it.

## 11. Important: Parallel Development Sessions

Another development session is currently working on other menus within Platform Services.

You must work carefully because both sessions may be modifying the same project repositories, shared components, APIs, or database.

Before making changes:

- Check the current Git status and existing uncommitted changes in both repositories.
- Identify files that are being modified by the other session wherever possible.
- Use an isolated branch or Git worktree where appropriate.
- Limit your changes to Workflows, Schedules, and their necessary dependencies.
- Do not overwrite, revert, delete, or interfere with changes made by another session.
- Avoid conflicting database migrations.
- Coordinate changes to shared components, navigation, permissions, and common services.
- Do not commit unrelated changes belonging to another session.
- Do not perform force pushes or destructive Git operations.

If a shared file, database migration, or architectural dependency creates a genuine conflict with the other session, inform me before proceeding.

Maintain a separate progress document for the Workflows and Schedules work.

## 12. Complete End-to-End Testing

After implementation, perform comprehensive testing using the actual frontend, backend, and database.

Test real scenarios covering:

- Personal workflows.
- Department-level workflows.
- Organisation-level workflows.
- Module-specific workflows.
- Cross-module workflows.
- Scheduled and recurring workflows.
- Event-triggered workflows.
- Conditional workflows.
- Approval workflows.
- Successful and failed executions.
- Retry mechanisms.
- Role-based access.
- Tenant isolation.
- Centralised and decentralised management.
- Execution history and monitoring.

Use controlled test records and avoid disrupting existing live data or active workflows.

Verify that every implemented feature works through the actual frontend without requiring manual database changes or scripts to bypass missing functionality.

Run relevant automated tests and regression tests before considering the implementation complete.

## 13. Final Report and User Guide

After completing the review, redesign, implementation, and testing, provide me with a clear report in simple Gujarati explaining:

- How Workflows and Schedules worked previously.
- What problems you identified.
- Whether Workflows and Schedules should be combined or remain separate, and why.
- What architecture you selected.
- What frontend, backend, and database changes you made.
- How centralised and decentralised workflow management works.
- How users can create custom workflows and schedules.
- How different modules integrate with the workflow engine.
- How execution, scheduling, monitoring, and error handling work.
- What testing you performed.
- Whether any issues or limitations remain.
- Whether the system is ready for production use.

Also provide a practical, step-by-step Gujarati user guide containing exact screen URLs, button names, form fields, example values, and expected results so that I can manually test the complete functionality myself.

## Final Instructions

Think like an experienced enterprise software architect, product designer, backend engineer, frontend engineer, database architect, and real end user.

Do not build a prototype or a temporary solution.

I want a fully functional, industry-standard, production-grade Workflows and Schedules system with proper architecture, a consistent design system, reliable execution, and an excellent user experience.

First, conduct a thorough investigation and research. Then determine the correct architecture and implementation approach. After that, resolve the identified problems systematically and verify the complete system.

Do not unnecessarily modify other Platform Services menus, especially those being worked on in the parallel development session.

Do not hallucinate, assume that existing functionality works, or report unverified results.

Once Workflows and Schedules are fully reviewed, improved, implemented, and tested, inform me and wait for my confirmation before moving to another Platform Services menu.
