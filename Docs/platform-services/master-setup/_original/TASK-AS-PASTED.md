# Master Setup: the task exactly as the owner pasted it (21 Dec 2026)

> Saved verbatim by the session so a context reset cannot lose the original requirements. Part A is the owner's reusable prompt-sharpening template and his 11 standing execution rules (pasted block). Part B is the task. The approved plan is `PLAN-APPROVED-2026-12-21.md` in the folder above.

---

## Part A. Pasted block (template + 11 standing rules)

i want a deeper version of this task ,not a bigger one . before rewriting it :
1) say what a top proffetional in this field would do here that i'm not asking for ;
2)name the rawest material they would start from instead of what has already been digested for me ;
3)name the specific methods and tools they would use ;
4)say what , other than you or me , would show the result is right . then write my prompt  to ask for exactly that and use for the complete task 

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

## Part B. The task

Platform Services – Master Setup: Complete Design and Implementation

I am starting a new development session to introduce a new menu called **Master Setup** under Platform Services, accessible through the nine-grid navigation button.

My objective is to build a unified, dynamic, organisation-specific, and production-ready Master Setup system that allows organisations to configure their business rules, policies, and operational settings across all applicable modules and sub-modules.

## 1. Review the Existing K12 Master Setup

First, investigate the existing Master Setup functionality in our K12 projects.

Reference project paths:

- C:\Users\MILAN\Downloads\next_lms_erp
- C:\Users\MILAN\Downloads\lms_k12

Understand how Master Setup is designed, configured, managed, and integrated with different modules.

Use these projects as a reference, but determine the appropriate architecture and functionality for our current product based on its actual business requirements.

## 2. Understand the Master Setup Requirement

Every organisation may have different business policies, operational rules, and configuration requirements.

Our platform should allow organisations to configure these requirements directly through the frontend without requiring source code changes, manual database operations, or developer assistance.

For example, consider Leave Management under HRMS.

Different organisations may follow different leave policies:

**Organisation A – Yearly Leave Policy**

- Employees receive 21 days of annual leave.
- Additional leave is handled according to the organisation's configured payment or deduction rules.

**Organisation B – Monthly Leave Policy**

- Employees receive two leave days every month.
- Unused leave may accumulate according to the configured policy.

**Organisation C – Paid Leave Policy**

- The organisation follows its own paid leave policy.
- Applicable payment rates, leave values, and calculation rules can be configured according to its requirements.

The organisation should be able to configure its leave policy through Master Setup, and the actual HRMS module should automatically follow that configuration.

The configuration should be properly connected to relevant processes such as:

- Leave allocation.
- Leave applications.
- Leave balances.
- Leave approvals.
- Attendance.
- Salary and payroll calculations.
- Leave carry-forward and encashment, wherever applicable.

These are only examples to explain my requirements. Investigate the actual business logic and determine the appropriate configuration options.

## 3. Identify Master Setup Requirements Across All Modules

Leave Management is only one example.

I want you to independently investigate every module and sub-module across both project repositories:

- g2gv0
- hp_erp

Identify where organisation-specific master configurations, business rules, policies, and default settings are required.

For example:

- HRMS – Leave, attendance, working hours, shifts, and payroll policies.
- Talent Management – Recruitment and hiring configurations.
- Task Management – Task and project configurations.
- Support Management – Ticket categories, priorities, and SLA policies.
- Capability Intelligence – Assessment and proficiency configurations.
- LMS – Learning and assessment policies.
- Sales & Marketing Intelligence – Sales stages and relevant business configurations.

Do not restrict your investigation to these examples.

Analyse the actual functionality of every module and determine:

- What should be configurable?
- What is currently hardcoded?
- Which configurations already exist?
- Which configurations are missing?
- Which settings should be managed through Master Setup?
- Which settings should remain within their existing modules?
- How should each configuration affect the actual business process?

Prepare a complete module-wise and sub-module-wise Master Setup requirements checklist.

I am leaving the detailed configuration requirements and architectural decisions to you after proper research and investigation.

## 4. Centralised and Decentralised Master Setup

Follow our existing centralised and decentralised Platform Services architecture.

### Centralised Master Setup

Add a dedicated Master Setup menu under Platform Services through the nine-grid navigation button.

Authorised users should be able to manage the relevant configurations of all applicable modules from this central location.

### Decentralised Master Setup

Integrate module-specific Master Setup functionality into our existing decentralised dropdown, accessible through the down arrow in the navigation bar.

When users are working inside a particular module, they should be able to directly access the relevant Master Setup configurations for that module.

Both centralised and decentralised interfaces must use the same underlying configuration records, APIs, permissions, database, and business logic.

Changes made from either location should be reflected consistently everywhere.

Do not create duplicate configuration systems.

## 5. Dynamic Organisation-Specific Configuration

Every organisation, institute, or tenant should be able to configure its own applicable business settings independently.

Avoid hardcoded organisation names, department names, IDs, roles, policy values, and business rules.

Investigate how configurations should be managed at different levels wherever genuinely required.

Consider:

- Organisation-specific policies.
- Default configurations.
- Configuration inheritance.
- Effective dates.
- Department-specific configurations.
- Employee category-specific configurations.
- Exceptions and overrides.
- Configuration history.

For example, an organisation may follow one default leave policy while having different policies for specific employee categories.

Changing a configuration for one organisation must not unexpectedly affect another organisation.

Historical business records should remain accurate when a policy changes.

Ensure proper role-based permissions, tenant isolation, and data integrity.

## 6. Integration with Existing Modules and Configuration Systems

Investigate the relationship between Master Setup and our existing platform functionality.

Understand the difference between Master Setup, Field Settings, organisation configurations, module-specific settings, and other existing configuration systems.

Identify overlapping functionality and consolidate it wherever appropriate.

Do not create duplicate features or conflicting configuration sources.

The Master Setup system must actually control the relevant business processes throughout the application.

Simply creating configuration forms and storing values in the database is insufficient. The respective modules must correctly apply those configurations during actual operations.

Every applicable module and sub-module must be properly connected to the Master Setup system.

## 7. Deep Web Research and Mandatory Design Skills

Before designing or implementing the Master Setup interface, conduct deep web research on how industry-leading enterprise ERP and SaaS applications manage master configurations, business policies, and module-specific settings.

Also research the best available Claude Code design skills and UI/UX resources suitable for production-grade enterprise applications.

Review their documentation, select the most appropriate design skills, and actually use them during the design, implementation, and visual review process.

Also review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Do not create an arbitrary design based solely on your assumptions.

Follow proper design principles, industry standards, accessibility requirements, and our existing product design system.

## 8. Mandatory Human-Centred Design Rules

This is one of my most important requirements.

Always remember that real human users interact with the frontend screens. They cannot see the backend, database, APIs, internal architecture, or business logic.

Even if the backend is technically excellent, the system is not useful if users cannot easily understand and operate it through the frontend.

**The visual design itself should help users understand how the system works.**

A first-time, non-technical user should easily understand:

- What is the purpose of Master Setup?
- Where should they start?
- Which module are they configuring?
- What does each configuration control?
- Which organisation, department, or employees will be affected?
- What is the current configuration?
- How can they change the configuration?
- What will happen after changing a setting?
- When will the new configuration become effective?
- How can they save and verify their changes?

For example, when configuring a monthly leave policy, users should easily understand how many leave days employees will receive and how the selected rules will affect their leave balances.

Consider meaningful visual previews and configuration summaries wherever useful.

Do not depend on lengthy explanatory paragraphs or excessive instructions to compensate for confusing designs.

Avoid:

- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Excessive scrolling.
- Complicated configuration forms.
- Confusing navigation.
- Unnecessary explanatory text.
- Duplicate settings.
- Technical database terminology.
- Raw IDs instead of meaningful names.
- Hardcoded dropdowns.
- Generic AI-generated designs.
- Prototype-style interfaces.
- Placeholder functionality.
- Non-functional buttons.

The final interface must be visually intuitive, professional, compact, consistent, accessible, and easy to operate.

Think from the perspective of a real human user while designing every screen.

Users should feel comfortable configuring and using the system without confusion or technical assistance.

## 9. Complete Architecture and Implementation

Independently determine the best architecture for the Master Setup system after reviewing our existing project and conducting proper research.

Implement the required functionality across all necessary layers:

- Frontend.
- Backend.
- Database.
- APIs.
- Configuration management.
- Business rule execution.
- Permissions.
- Data validation.
- Module integrations.

The architecture must be scalable, maintainable, reusable, secure, and suitable for future modules.

Preserve existing valid configurations and business data.

Do not introduce temporary solutions, duplicate implementations, unnecessary static configurations, hardcoded workarounds, or shortcuts.

If an important business decision is required, explain it to me in simple Gujarati with a practical example and your recommended solution.

## 10. Identify and Resolve Feature and Process Gaps

While investigating every module, identify any existing bugs, incomplete configurations, missing functionality, feature gaps, process gaps, and integration problems related to Master Setup.

Determine how these issues should be resolved so that the complete business process works correctly.

Maintain a numbered checklist of all identified issues and resolve them systematically.

Do not simply create a new Master Setup menu while leaving the actual module configurations disconnected or incomplete.

## 11. Parallel Development Sessions and Fast Execution

Other development sessions may be working on different modules and Platform Services menus.

Before making changes, check the Git status of both repositories, existing uncommitted changes, shared dependencies, and potential conflicts.

Do not overwrite, revert, delete, or interfere with another session's work.

Avoid conflicting database migrations, shared component changes, and deployment conflicts.

Maintain a separate progress document for this session.

Work as quickly and efficiently as possible without compromising quality.

Use parallel agents for independent research, code analysis, design reviews, implementation, and testing wherever appropriate.

Avoid unnecessary discussions, repeated research, and redundant work.

Continue independently wherever possible and ask for my input only when an important business decision or genuine blocker requires it.

## 12. Complete End-to-End Testing

After implementation, test the actual business processes through the frontend.

For example, test the complete Leave Master Setup process:

1. Configure an annual leave policy for one organisation.
2. Configure a monthly leave policy for another organisation.
3. Verify that the respective employees receive the correct leave allocation.
4. Submit leave applications.
5. Approve the applications.
6. Verify the updated leave balances.
7. Verify the relevant attendance and payroll impact.
8. Verify that changing a policy does not incorrectly modify historical records.
9. Confirm that one organisation's configuration does not affect another organisation.

Similarly, test the Master Setup configurations implemented for every other applicable module.

Verify that centralised and decentralised configurations remain synchronised.

Check the actual frontend, backend, database, permissions, validation, and business logic.

Perform a visual usability review of the actual rendered screens using the selected design skills.

Confirm that a first-time, non-technical user can complete the configuration process without confusion.

Do not consider the work complete simply because the code compiles or a configuration screen opens.

Every configuration must produce the expected results in the actual business process.

Do not claim that functionality is working unless it has actually been tested and verified.

## Final Instructions

Think like an experienced enterprise software architect, ERP domain expert, product designer, frontend engineer, backend engineer, database architect, and real human user.

I want a complete, dynamic, organisation-specific, industry-standard, and production-ready Master Setup system for our entire platform.

I have provided the Leave Management example only to explain my requirements. I am leaving the detailed module-wise requirements, architecture, configuration structure, and design decisions to you.

Conduct proper research, understand our existing product, and determine the best possible solution.

Do not stop after preparing a research report or implementation plan. Continue with the implementation, integration, testing, and verification.

Do not build a prototype, introduce temporary workarounds, or use mock functionality.

Always remember that real users interact with the frontend. The design itself must make the entire configuration process easy to understand and operate.

Complete the work as quickly as possible without compromising design quality, functionality, architecture, security, data integrity, or testing.

Once completed, explain to me in simple Gujarati:

- Which modules require Master Setup.
- Which configurations you identified and implemented.
- How centralised and decentralised management works.
- How configuration changes affect actual business processes.
- What design skills you researched and used.
- What testing you performed.
- Whether any issues or limitations remain.

Also provide the exact screen URLs and practical step-by-step instructions so that I can independently configure and verify the functionality through the actual frontend screens.

---

## Owner answers given on 21 Dec 2026 (during planning)

1. Database: **dev and db3 together, with safeguards** (db3 is LIVE, MariaDB 10.1; each migration dev first, db3 after its tests pass and after a `zz_probe_` scratch table there; no deleting or dropping; he pushes and deploys).
2. Employee category: **a Field Settings "Employee category" dropdown**.
3. Payroll leave-counting bug (pending and withdrawn leave counted as paid): **fix for all organisations** (the plan adds: only from the next payroll month, past months and payslips unchanged, plus an impact report before he deploys).
