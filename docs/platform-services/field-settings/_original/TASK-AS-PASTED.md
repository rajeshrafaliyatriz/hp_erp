<!-- The owner's exact words, pasted on 15 Dec 2026 (two blocks, reproduced verbatim). Then his three answers given during planning. Do not edit. -->

# Block 1: the template and the 11 execution rules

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

# Block 2: the 14-section task

Platform Services – Field Settings: Complete Analysis, Redesign, and Dynamic Field Management

I am starting a new development session to work on the Field Settings menu under Platform Services, accessible through the nine-grid navigation button.

Currently, I feel that Field Settings is not working properly and is not fully integrated with all modules and sub-modules across our platform.

I want you to independently analyse the existing functionality, conduct deep research, identify all problems, and implement a fully functional, dynamic, customisable, and production-ready Field Management System.

1. Understand the Existing Field Settings System

Thoroughly investigate the existing Field Settings functionality, including its frontend, backend, APIs, database structure, business logic, and integration with other modules.

Review every module and sub-module across our platform wherever we use:

- Forms and input fields.
- Tables and listing screens.
- Create and edit screens.
- Record detail screens.
- Search and filters.
- Import and export functionality.
- Other areas where configurable fields are required.

Identify which modules currently support Field Settings, which have incomplete integration, and which still depend on static or hardcoded fields.

Do not limit your investigation to the existing Field Settings menu.

2. Web Research and Mandatory Design Skills

Before starting the redesign, conduct deep web research on how industry-leading enterprise applications handle dynamic fields, custom fields, configurable forms, field-level permissions, and organisation-specific customisation.

Also, search the web for the best available Claude Code design skills and UI/UX skills suitable for production-grade enterprise software.

Review their documentation, select the most suitable skills, and actually use them during the design and implementation process.

You must also review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Do not create an arbitrary design based solely on your assumptions.

Follow proper design principles, industry standards, and our existing design system.

Do not simply mention the design skills in your final report. Apply them practically while designing, implementing, and reviewing the actual frontend screens.

3. Mandatory Human-Centred Design Rules

This is one of my most important requirements, and it must be followed throughout the entire implementation.

Always remember that real human users interact only with the frontend screens. They cannot see the backend, database, APIs, internal architecture, or business logic.

Even if the backend is technically excellent, the functionality is not useful if users cannot easily understand and operate it through the frontend.

The design itself should explain how the system works.

A user should be able to understand what to do simply by looking at the screen, without requiring technical knowledge, lengthy instructions, documentation, or assistance from a developer.

Think like a non-technical user who is opening Field Settings for the first time.

The user should immediately understand:

- What is the purpose of this screen?
- Where should I start?
- Which module am I configuring?
- Which form or table will be affected?
- How can I add a new field?
- Where will the field appear?
- Which organisation will receive this field?
- Is the field private or globally available?
- How will the field look on the actual frontend?
- How can I edit, activate, or disable the field?
- What will happen after I save my changes?
- How can I verify that the field is working?

The complete user journey should feel natural, logical, and easy to follow.

Use appropriate visual hierarchy, intuitive navigation, meaningful icons, clear labels, proper spacing, visual previews, and structured interactions wherever they genuinely improve usability.

Do not use unnecessary explanatory paragraphs to compensate for poor design.

If a feature requires lengthy instructions just to explain how to operate it, reconsider whether the interface can be made simpler and more intuitive.

Avoid the Following Design Problems

- Unnecessarily lengthy screens.
- Excessive scrolling.
- Too many cards and sections.
- Excessive headings and explanatory paragraphs.
- Complicated forms.
- Confusing navigation.
- Unnecessary buttons and actions.
- Duplicate information.
- Technical database terminology.
- Raw IDs instead of meaningful names.
- Confusing dropdowns.
- Excessive use of colours, badges, and borders.
- Prototype-style or generic AI-generated interfaces.
- Placeholder functionality and non-functional buttons.

Expected Design Quality

The final interface should be:

- Visually intuitive.
- Self-explanatory.
- Easy to learn.
- Easy to navigate.
- Easy to configure.
- Compact but not crowded.
- Professional and consistent.
- Accessible.
- Suitable for everyday use.
- Industry-standard and production-ready.

Users should feel comfortable using the system without constantly thinking about how it works.

Do not design the interface from a developer's perspective. Design it from the perspective of the people who will actually use it every day.

4. Dynamic Field Creation Across All Modules

My main requirement is that authorised users should be able to create and manage custom fields through Field Settings without requiring a developer to modify the source code every time.

For example, suppose my organisation requires an additional field called "Emergency Contact Number" in the Add Employee form.

I should be able to:

1. Open Platform Services → Field Settings.
2. Select the relevant module and sub-module.
3. Select the Add Employee form.
4. Create and configure the new field.
5. Save and activate the field.
6. Open the Add Employee screen.
7. See the newly created field automatically displayed in the correct form.
8. Enter and save the field value.
9. View and edit the saved value through the relevant employee screens.

This entire process should work dynamically through the frontend without requiring manual source code changes, database modifications, or application redeployment every time a custom field is created.

The same functionality should be available across all applicable modules, sub-modules, forms, and records throughout our platform.

Module, sub-module, form, table, and field placement selections should not depend on unnecessary static or hardcoded values.

Investigate and determine the best architecture for supporting this functionality dynamically.

5. Tenant, Institute, and Organisation-Specific Customisation

Our platform supports multiple tenants, institutes, and organisations.

Each organisation may have different requirements for collecting and managing information.

If an authorised administrator creates a custom field for their organisation, that field should only appear within the applicable organisation and its authorised scope.

For example:

- Organisation A requires an additional Employee Identification field.
- Organisation B requires an additional Professional Registration Number field.
- Organisation C does not require either field.

Each organisation should see only the fields applicable to its configuration.

Creating, modifying, or disabling a custom field in one organisation must not unexpectedly affect another organisation.

Investigate our actual tenant, institute, and organisation hierarchy and determine the correct field ownership, visibility, inheritance, and configuration rules.

Ensure proper tenant isolation and role-based permissions at both the frontend and backend levels.

6. Public and Private Field Configuration

I also want the ability to manage whether a field is private or globally available.

For example:

- A private custom field should only be available to the organisation for which it was created.
- A global field should be available to all applicable organisations when configured by an authorised platform-level administrator or developer.

Suppose an additional employee field was initially created for one organisation. Later, we determine that the same field is useful for every organisation.

An authorised platform-level administrator should be able to make that field globally available through a properly controlled configuration process.

Investigate and determine the correct approach for system-defined fields, global fields, tenant-specific fields, institute-specific fields, organisation-specific fields, field visibility, inheritance, and overrides.

Making a field globally available must not expose the field values entered by another organisation.

Field definitions and stored field values must have separate and appropriate access controls.

Existing organisation-specific data must remain secure and isolated.

I am leaving the detailed architecture and configuration rules to you. Understand the existing system, conduct proper research, and determine the best solution.

7. Complete Field Customisation

Field Settings should provide meaningful customisation capabilities rather than simply allowing users to create additional text input fields.

Investigate appropriate functionality such as:

- Field name and label.
- Field type.
- Required or optional fields.
- Default values.
- Placeholder text.
- Validation rules.
- Dropdown options and custom values.
- Field display order.
- Field placement.
- Field visibility.
- Read-only or editable settings.
- Active or inactive status.
- Role-based field access.
- Conditional visibility.
- Form and table visibility.
- Search and filter availability.

These are examples, not a fixed implementation checklist.

Conduct proper research and determine which capabilities are genuinely required for our platform.

Protect essential system fields from configuration changes that could break existing business processes.

Users should be able to customise the application without damaging existing functionality.

8. Integration with Forms, Tables, and Other Screens

Creating a custom field through Field Settings is not enough. The field must work throughout the relevant business process.

For example, if a custom field is created for employee records, investigate how it should be available within:

- Add Employee.
- Edit Employee.
- Employee Profile.
- Employee listing tables.
- Relevant search and filters.
- Import and export functionality.
- Relevant reports and connected features.

The field should appear only in the locations for which it has been configured.

Its value should be properly saved, retrieved, updated, validated, and displayed.

Do not implement functionality where custom fields appear visually in the frontend but their values are not correctly stored or supported by the backend.

Ensure that custom field functionality works consistently across all applicable modules and sub-modules.

Avoid creating separate custom field implementations for individual modules.

9. Visual Field Configuration Experience

Investigate how to make field configuration more visual, intuitive, and understandable.

For example, consider whether users should be able to visually preview:

- The selected form.
- Existing fields within the form.
- Newly created custom fields.
- Field placement and ordering.
- How the field will appear to the end user.
- Which organisations and users will receive the field.

The user should not have to create a field, navigate through multiple screens, and repeatedly check whether the field has appeared in the correct location.

Determine the most suitable visual configuration experience through your research and design skills.

I am not asking you to blindly implement a particular form builder, drag-and-drop interface, or preview design. Analyse the requirements and decide which approach provides the best user experience.

Keep the interface simple without sacrificing necessary functionality.

10. Centralised and Decentralised Field Management

Our Platform Services architecture already supports centralised and decentralised functionality.

Investigate how Field Settings should follow the same architecture.

The central Field Settings menu should allow authorised users to manage fields across the platform.

Wherever appropriate, individual modules should also allow authorised users to manage their relevant field configurations directly from their own screens.

Both interfaces must use the same underlying field configuration, permissions, database, APIs, and business logic.

Do not create duplicate field management systems.

Determine the appropriate centralised and decentralised user experience based on the actual project requirements.

11. Proper Frontend, Backend, and Database Architecture

Thoroughly investigate and determine the best architecture for a dynamic field management system.

The solution must be properly implemented across all necessary layers, including:

- Frontend.
- Backend.
- Database.
- APIs.
- Dynamic form rendering.
- Field configuration.
- Field value storage.
- Data validation.
- Permissions.
- Module integration.

The architecture must be scalable, maintainable, secure, and extensible.

Adding a custom field or supporting a new module should not require unnecessary changes throughout the entire codebase.

Ensure that modifying, renaming, disabling, or removing a field does not unexpectedly result in data loss or break existing records.

Preserve existing valid data and configurations during the redesign.

Do not use temporary fixes, hardcoded workarounds, duplicate implementations, or shortcuts.

12. Independent Analysis and Gap Resolution

I have explained the requirements based on my current understanding of Field Settings.

I want you to independently analyse the entire project, conduct deep research, and determine the best possible solution.

Identify all existing bugs, missing functionality, feature gaps, process gaps, incomplete integrations, architectural problems, and usability issues.

Create a module-by-module and sub-module-by-sub-module integration checklist.

Resolve the identified problems systematically and bring the complete Field Settings system into a proper working condition.

Do not simply implement my examples without understanding the actual requirements.

If you identify an important business decision that requires my approval, explain it to me in simple Gujarati with a practical example and your recommended solution before implementing it.

13. Parallel Development Sessions

Other development sessions are currently working on different Platform Services menus and other modules.

Before making changes, check the Git status of both project repositories, existing changes, shared dependencies, and potential conflicts.

Do not overwrite, revert, delete, or interfere with another session's work.

Be particularly careful because Field Settings may require changes to shared form components, table components, APIs, and database structures used throughout the platform.

Avoid conflicting database migrations and deployment conflicts.

Coordinate necessary changes with other development sessions wherever applicable.

Maintain a separate progress document for this session.

14. Complete End-to-End Testing and Visual Design Review

After implementation, test the complete Field Settings functionality through the actual frontend screens.

Verify that authorised users can create custom fields and that those fields automatically appear in the configured modules, sub-modules, forms, and tables.

Test organisation-specific and global field configurations, field validation, field value storage, editing, visibility, permissions, and tenant isolation.

Verify that changes made through Field Settings are reflected correctly in the actual application.

Check the corresponding backend and database changes.

Create a complete integration and testing report covering every applicable module and sub-module.

In addition to technical testing, perform a proper visual and usability review of the actual frontend screens using the selected design skills.

Check whether a first-time, non-technical user can independently complete the entire process without confusion.

Review the actual rendered screens, not just the frontend source code.

If any screen appears confusing, unnecessarily lengthy, visually crowded, or difficult to operate, improve it before considering the work complete.

Do not manually modify the source code or database to demonstrate that dynamic field creation works.

The complete process must work through the actual frontend without requiring developer intervention for routine field configuration.

Do not claim that functionality is working unless it has actually been tested and verified.

Final Instructions

Think like an experienced enterprise software architect, product designer, frontend engineer, backend engineer, database architect, and real human user.

I want a properly designed, unified, dynamic field management system that allows our platform to be customised according to the requirements of different tenants, institutes, and organisations.

Every applicable module and sub-module should be connected to this system.

I am leaving the detailed design, architecture, and implementation decisions to you. Conduct proper research, understand our existing project, and determine the best solution.

Do not build a prototype, introduce unnecessary static configurations, use mock data, or apply temporary workarounds.

Always remember:

A good backend makes the system work, but a good frontend makes the system understandable and usable. Both are equally important.

The user should understand the functionality through the visual design itself, rather than having to read lengthy explanations about how the system works.

The complete system must be easy to understand, easy to configure, visually intuitive, reliable, secure, scalable, and production-ready.

Once the work is completed, explain to me in simple Gujarati what problems you identified, what decisions you made, what design skills you used, what you improved, how the new system works, and what testing you performed.

Also provide the exact screen URLs and practical step-by-step instructions so that I can independently create custom fields and verify their functionality across different modules and organisations.

# The owner's three answers during planning (15 Dec 2026)

1. Global field: **Offer + ON/OFF**. A platform field is offered to every organisation; each organisation switches it on or off; values always stay in the record's own organisation.
2. Branches: **a per-field choice** ("this organisation" or "this organisation and its branches"); default this organisation.
3. db3 (live database): **dev and db3 together, with safeguards** (each migration to dev first and to db3 once its tests pass; dry run, before-image, undo, one file at a time, SELECT-checked; no deleting data or dropping tables; the owner pushes and deploys).
