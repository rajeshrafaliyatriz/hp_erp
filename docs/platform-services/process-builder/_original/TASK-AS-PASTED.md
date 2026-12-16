# The owner's words, exactly as pasted (15 Dec 2026)

Two pasted blocks, in this order. Nothing is edited, shortened or corrected below. After any context compaction, re-read this file, then `PROMPT.md`, then `00-PROGRESS.md`.

## Block 1 — the instruction about HOW to restate the task, followed by the standing execution rules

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

## Block 2 — the task

Platform Services – Process Builder: Complete Analysis, Redesign, and Improvement

I am starting a new development session to work on the Process Builder menu under Platform Services, accessible through the nine-grid navigation button.

Currently, Process Builder does not appear to support all modules properly. Its functionality and design do not seem to be industry-standard or production-ready, and the user experience is confusing.

I want you to independently analyse the entire system, conduct deep research, identify the existing problems, and determine the best possible solution.

1. Research and Design Skills

Before starting the redesign, conduct proper web research to find the best available Claude Code design skills and UI/UX resources for production-grade enterprise applications.

Select the most suitable design skills and actually use them during the redesign.

Also, review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Do not create an arbitrary design based only on your assumptions. Follow proper design principles, industry standards, and our existing design system.

2. Understand the Existing Process Builder System

Currently, we have process-related functionality in two different areas:

- Platform Services → Process Builder, which follows our centralised and decentralised architecture.
- Department Management → Department → Process tab.

Based on my current understanding, the Process tab under Department Management is used to define departmental processes, including standard procedures for common departmental activities.

The Process Builder under Platform Services appears to be used for defining processes within the system and assigning tasks as part of those processes.

However, this is only my understanding based on the existing frontend screens. I am not completely sure whether this is the actual intended functionality.

You must independently investigate both implementations and understand their actual purpose, frontend, backend, database structure, business logic, and relationships with other modules.

Determine:

- What is the actual purpose of each existing process system?
- What is the difference between departmental processes and platform-level processes?
- Are these two independent features, or should they be part of the same Process Builder architecture?
- What types of processes can exist within our platform?
- How should users create, manage, assign, perform, and track these processes?
- How should centralised and decentralised process management work?

Conduct deep research into how industry-leading enterprise applications handle process management and process builders.

Do not limit your thinking to my current understanding. Analyse the actual requirements and determine the most appropriate solution yourself.

3. Problems I Have Identified

While creating a process through the existing Process Builder, I noticed the following problems:

Module Selection

The process creation form contains a module selection dropdown.

However, many module selections appear to be static or hardcoded. The Process Builder does not seem to support every module and sub-module properly.

Investigate this problem and determine how module selection should work dynamically across the entire platform.

Module Process Group

The process creation form contains a Module Process Group dropdown.

The available process groups appear to be static or predefined.

If a user wants to create a custom process group according to their organisation's or department's requirements, they currently appear to have no proper way to do so.

Review this functionality and determine how process groups should be created, categorised, managed, and reused.

Procedure

There is also a Procedure field that appears to have similar limitations.

Users must select from predefined dropdown options, which appear to be static.

Additionally, procedure instructions are entered through a text input box. If a user makes a mistake while entering instructions or formatting the procedure, it may cause confusion or incorrect process execution.

Investigate whether this is the correct way to define procedures.

Research and determine a better, more structured, visual, and user-friendly approach that allows users to define and understand procedures without unnecessary complexity or dependence on manually formatted text.

These are only the problems I have personally noticed. You must independently investigate the entire Process Builder and identify any additional bugs, feature gaps, process gaps, architectural problems, and usability issues.

4. Design a Unified Process Management System

I want all relevant processes across our platform to be manageable through Platform Services → Process Builder.

This may include departmental processes, platform-level processes, module-specific processes, and other types of processes that you identify during your research.

The system should follow our existing centralised and decentralised architecture.

Authorised users should be able to manage processes centrally through Platform Services and access relevant processes directly from individual modules, departments, and other applicable screens.

Investigate how the existing departmental process functionality should be connected to the central Process Builder.

If both systems contain duplicate or overlapping functionality, consolidate them properly wherever appropriate.

Also review the relationship between Process Builder and our existing Workflows and Schedules system to avoid duplicate functionality or conflicting responsibilities.

I am leaving the architectural decisions to you. First understand the existing system, conduct proper research, and then determine the best approach.

The solution must be properly implemented across the frontend, backend, APIs, and database wherever necessary.

5. Task Management Integration

Any tasks created or assigned through Process Builder must be properly integrated with our existing Task Management system.

Wherever applicable, these tasks should automatically appear in:

- Task Management
- My Tasks
- Task Calendar
- Other relevant task-related screens

Users should be able to perform and track their assigned process-related tasks through the existing Task Management functionality.

The task status and process progress should remain properly connected and synchronised.

Do not create a separate task management system inside Process Builder or duplicate existing task functionality.

Investigate the complete relationship between processes, procedures, task assignments, task completion, and process progress, and implement the correct integration.

6. Frontend Design and Human User Experience

The existing Process Builder design is confusing, and I want it to be redesigned properly.

Always remember that real users interact with the frontend screens. They cannot see the backend, database, APIs, or internal business logic.

A user should be able to understand visually:

- What the screen is for.
- How to create a process.
- How to define its procedures and steps.
- How to assign responsibilities and tasks.
- How to perform the process.
- What has been completed.
- What is currently pending.
- What needs to happen next.

The design itself should communicate how the system works.

Do not depend on lengthy explanatory paragraphs or excessive instructional text to compensate for a confusing interface.

Use proper visual hierarchy, meaningful labels, intuitive navigation, structured interactions, and appropriate visual representations.

Avoid unnecessarily lengthy screens, excessive cards, complicated forms, unnecessary scrolling, confusing dropdowns, and technical terminology.

The interface should be easy to understand and operate, even for a non-technical user who is using Process Builder for the first time.

It must look and function like a professional, industry-standard enterprise application, not a prototype or an AI-generated demonstration.

Use the researched design skills to determine and implement the most suitable user experience.

7. Independent Analysis and Implementation

I have explained the problems and requirements based on my current understanding.

I want you to use your own technical knowledge, research, and understanding of our actual project to determine the complete solution.

Thoroughly analyse both project repositories, the database, existing modules, and their dependencies.

Identify and resolve existing bugs, missing functionality, incomplete processes, incorrect business logic, and architectural problems.

Do not simply implement what I have described without understanding the actual system.

If you identify an important business decision that requires my approval, explain it to me in simple Gujarati with a practical example and your recommended solution.

Do not use temporary fixes, hardcoded workarounds, duplicate implementations, or shortcuts.

Preserve existing valid data and useful functionality while improving the system.

8. Parallel Development Sessions

Other development sessions are currently working on different Platform Services menus and other areas of the project.

Check the existing Git status, shared dependencies, and ongoing changes before starting implementation.

Do not overwrite, revert, or interfere with another session's work.

Avoid conflicting database migrations, shared component changes, and deployment conflicts.

Coordinate any necessary integration with Workflows, Schedules, Audit Log, Communication, Roles and Permissions, and other relevant systems without duplicating their functionality.

Maintain a separate progress document for this session.

9. Complete Testing and Verification

After completing the necessary improvements, test the entire Process Builder functionality through the actual frontend screens.

Verify that processes can be created, configured, assigned, performed, and tracked successfully.

Verify the centralised and decentralised functionality, departmental process integration, module-level integration, and Task Management integration.

Check the corresponding backend and database changes.

Ensure that permissions, tenant isolation, data consistency, and existing functionality work correctly.

Do not claim that something is working unless you have actually tested and verified it.

Final Instructions

Think like an experienced enterprise software architect, product designer, developer, and real human user.

I am not asking you to follow a predefined implementation or design. I want you to independently analyse, research, understand, and determine the best possible solution for our platform.

The final Process Builder must be fully functional, easy to understand, visually intuitive, properly integrated, scalable, and production-ready.

Do not build a prototype, use mock data, or introduce temporary workarounds.

Once the work is completed, explain to me in simple Gujarati what problems you identified, what decisions you made, what you improved, how the new system works, and what testing you performed.

Also provide the relevant screen URLs and practical steps so that I can independently verify the functionality.

## The owner's answers to my three questions (15 Dec 2026, in the plan-approval step)

1. Task timing — his words (Roman-script Gujarati): "task i think ek sathe bani jay to ek process create thay jay pn ek pachi ek assign thava joi ee ek puro thayo task pachi bijo em assign thay". Read as: the process may be created in one go (all its steps exist together), but the assignment must go one after another — when one task is completed, the next one is assigned.
2. Database changes: **dev + live (db3), with safeguards** (the option offered: dry-run, scratch-table probe, tested undo, one migration file at a time, verify by SELECT, one DB-CHANGELOG row each; nothing deleted or dropped; no deploy by me).
3. Git: **my own files only, by explicit path, on `Milan-2` (hp_erp) and `milan1` (g2gv0); never push; no new branch; never `git add -A`**.
