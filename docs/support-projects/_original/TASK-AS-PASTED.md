# The owner's words, exactly as pasted (15 Dec 2026)

Saved so a session that lost its context can read what was really asked. Typos are the owner's. Nothing here is edited.
The sharpened version of this task is `../PROMPT.md`; the running log is `../00-PROGRESS.md`.

The paste had two blocks: (A) a "deeper, not bigger" request plus the owner's standing execution protocol, and (B) the task itself.

---

## Block A — the request and the standing execution protocol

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

## Block B — the task

Support Management – Support Projects, Task Integration, and Interactive Gantt Chart

I am starting a new development session to work on the Support Management module.

I want to introduce a new sub-module called Support Projects, which must be properly integrated with our existing Task Management, Projects, Workstreams, Tasks, Support Tickets, and Task Calendar functionality.

I have explained the requirements below based on my current understanding. I want you to independently analyse the existing system, conduct deep research, and determine the best possible architecture and implementation.

1. Understand the Existing System

First, thoroughly investigate the existing functionality across both project repositories, including:

- Support Management.
- Support Tickets.
- Task Management.
- Projects.
- Workstreams.
- My Tasks.
- Task Calendar.
- Organisation and Department Management.
- Roles and Permissions.
- Existing relationships between projects, tasks, and support tickets.

Understand the existing frontend, backend, APIs, database structure, business logic, and module integrations before making any changes.

Do not create a new independent project management system without understanding our existing Project Management functionality.

2. Understand the Support Project Requirement

Currently, we already have Projects and Workstreams under Task Management, where employees can create and manage their tasks.

However, support team members may receive implementation projects that involve multiple tasks, support tickets, responsibilities, and deadlines.

For example, we already have a project called G2G under Task Management, which contains its own workstreams, tasks, and linked support tickets.

Now suppose a support person receives a requirement to implement the HRMS and Task Management modules for a particular organisation using G2G.

The support person should be able to create a Support Project such as:

G2G – HRMS and Task Management Implementation for Organisation A

This Support Project should be connected to the existing G2G project under Task Management.

Within this Support Project, the support person should be able to create, assign, manage, and track multiple tasks and support tickets related to the implementation.

For example:

- Organisation configuration.
- Employee data migration.
- HRMS configuration.
- Task Management configuration.
- User account setup.
- Roles and Permissions configuration.
- Employee training.
- Implementation testing.
- Support tickets raised during implementation.
- Final implementation and handover.

These are only practical examples to explain my requirements. Investigate the actual system and determine what functionality is necessary.

3. Relationship Between Support Projects and Task Management Projects

The Support Projects functionality must be properly connected to our existing Task Management Projects.

Investigate and determine:

- What is the difference between a regular project and a support project?
- Should a Support Project be a specialised project type, a child project, a linked project, or another suitable structure?
- How should multiple support implementation projects be connected to one existing main project?
- How should workstreams, tasks, tickets, milestones, and project progress be managed?
- How should responsibilities and deadlines be assigned?
- How should support project progress relate to the main project?

I am not asking you to implement a predefined database relationship or architecture.

Conduct proper industry research and analyse our existing codebase before deciding on the best approach.

Do not create duplicate project records, disconnected systems, or unnecessary duplicate business logic.

4. Task and Support Ticket Integration

Users should be able to create and link tasks and support tickets directly within a Support Project.

All applicable tasks and assigned ticket-related work must be properly integrated with the existing platform functionality, including:

- Task Management.
- My Tasks.
- Task Calendar.
- Projects.
- Workstreams.
- Support Management.
- Other relevant screens.

For example, if a support manager assigns an HRMS configuration task to an employee from within a Support Project, that task should automatically appear in the employee's My Tasks and Task Calendar.

If the employee updates or completes the task through My Tasks, the updated status should also appear within the Support Project.

Similarly, if a support ticket is linked to a Support Project, its status and related work should be reflected correctly across all relevant screens.

Investigate the distinction between support tickets and tasks, and determine when a ticket should be directly displayed, linked to an existing task, or converted into actionable work.

Do not unnecessarily create duplicate tasks for every support ticket.

The relevant information, assignments, dates, statuses, and progress should remain consistent across all connected modules.

5. Dynamic Department and Organisation Structure

One important requirement is that we must not hardcode the Support Department or Sales Department into this functionality.

In one organisation, Support Management may be handled by the Support Department.

In another organisation, it may be handled by the Sales Department, Customer Success Department, Implementation Department, IT Department, or another department with a completely different name.

Every organisation may have its own taxonomy, department structure, roles, naming conventions, and responsibilities.

Therefore, do not implement functionality that depends on fixed department names, hardcoded department IDs, specific role names, or static organisation structures.

Investigate our existing Organisation Management, Department Management, Roles and Permissions, and taxonomy architecture.

Determine how organisations can dynamically configure:

- Which departments manage Support Projects.
- Which users can create Support Projects.
- Which users can manage and monitor projects.
- Which employees can be assigned tasks and support tickets.
- Which users can access project information.
- How responsibilities are distributed across multiple departments.

The solution must work correctly regardless of how an organisation names or structures its departments.

Respect tenant isolation, organisation-specific configurations, and role-based permissions.

6. Interactive Gantt Chart – Mandatory Requirement

One of my main requirements is a proper, fully functional Gantt Chart within Support Projects.

I do not want a static timeline, a read-only chart, or a prototype that only looks like a Gantt Chart.

Conduct deep web research on how industry-leading project management applications implement interactive Gantt Charts.

Also investigate suitable production-grade Gantt Chart libraries that are compatible with our existing technology stack.

Review their functionality, licensing, performance, maintainability, accessibility, and compatibility before selecting the appropriate solution.

The Gantt Chart should provide a clear visual representation of project timelines, tasks, relevant tickets, dependencies, progress, and deadlines wherever applicable.

I want the Gantt Chart to support functionality such as:

- Viewing individual Support Projects and their timelines.
- Viewing tasks grouped under their respective projects and workstreams.
- Viewing multiple projects together where appropriate.
- Dragging and dropping tasks to change their scheduled dates.
- Moving tasks forward or backward on the timeline.
- Resizing task bars to change their duration.
- Expanding and collapsing projects, workstreams, and task groups.
- Viewing task start dates and end dates.
- Viewing task progress and completion status.
- Viewing assigned employees.
- Viewing overdue tasks and important deadlines.
- Viewing task dependencies and milestones wherever required.
- Switching between appropriate timeline scales, such as days, weeks, and months.
- Opening and editing task details directly from the Gantt Chart.
- Filtering projects, employees, statuses, and relevant work.

Investigate how our existing Task Calendar handles task movement, date changes, drag-and-drop interactions, and data updates.

The Gantt Chart should provide a similarly reliable and intuitive interactive experience, but in a proper project timeline format.

When a user moves or resizes a task within the Gantt Chart, the updated dates must be saved to the actual backend and database.

The changes must also be reflected automatically in Task Calendar, My Tasks, Task Management, and other connected screens.

Similarly, changes made to task dates through other screens should be reflected in the Gantt Chart.

Handle permissions, date validation, dependencies, scheduling conflicts, and failed updates properly.

Do not implement drag-and-drop interactions that only change the visual position of a task without updating the actual data.

The Gantt Chart should be designed as a reusable capability wherever appropriate, so that we do not need to create separate Gantt Chart implementations for every project-related module.

I am leaving the detailed Gantt Chart architecture, library selection, and interaction design to you after proper research.

7. Web Research and Mandatory Design Skills

Before starting the frontend design, conduct proper web research to find the best available Claude Code design skills and UI/UX resources suitable for production-grade enterprise software and project management applications.

Review their documentation and select the most suitable design skills.

You must actually use these skills during the design, implementation, and visual review of the frontend.

Also review and use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Research how professional project management and customer support platforms handle implementation projects, support tickets, project timelines, task assignments, and Gantt Charts.

Do not blindly copy another application's interface or create an arbitrary design based solely on your own assumptions.

Use your research, our existing design system, and the actual project requirements to determine the best possible user experience.

8. Mandatory Human-Centred Design Rules

Always remember that real human users interact with the frontend screens. They cannot see the backend, database, APIs, internal architecture, or business logic.

Even if the backend is technically excellent, the system is not useful if users cannot easily understand and operate it.

The visual design itself should explain how the system works.

A first-time user should be able to understand simply by looking at the screen:

- How to create a Support Project.
- Which main project it is connected to.
- Which organisation the implementation is for.
- Who is responsible for the project.
- How to create and assign tasks.
- How to create and link support tickets.
- What work has been completed.
- What work is currently pending.
- Which tasks are overdue.
- How to view and manage the project timeline.
- How to move or reschedule a task in the Gantt Chart.
- What needs to happen next.

The user should not need to read lengthy explanatory paragraphs or technical documentation just to understand the interface.

Use proper visual hierarchy, intuitive navigation, meaningful labels, clear status indicators, appropriate visual interactions, and consistent design patterns.

Avoid:

- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Excessive scrolling.
- Long explanatory paragraphs.
- Complicated forms.
- Confusing navigation.
- Duplicate information.
- Unnecessary buttons.
- Technical database terminology.
- Raw IDs instead of meaningful names.
- Generic AI-generated designs.
- Prototype-style interfaces.
- Placeholder functionality.

The entire Support Projects experience should be visually intuitive, compact, professional, understandable, and easy to use.

The Gantt Chart should also be designed for real everyday use, not simply to demonstrate technical functionality.

9. Proper Architecture and Independent Analysis

I have explained my requirements based on my current understanding.

I want you to independently investigate the existing system, conduct deep research, and determine the best possible solution.

Review and improve the necessary frontend, backend, APIs, database architecture, permissions, and module integrations.

Identify any existing bugs, feature gaps, process gaps, architectural problems, or missing integrations that could prevent Support Projects from working correctly.

Resolve those problems properly.

Preserve existing valid project data, tasks, workstreams, support tickets, and useful functionality.

Do not use hardcoded configurations, temporary fixes, shortcuts, duplicate implementations, or workarounds.

If an important business decision requires my approval, explain it to me in simple Gujarati with a practical example and your recommended solution.

10. Parallel Development Sessions

Other Claude Code sessions are currently working on different modules and Platform Services menus.

Before making any changes, check the current Git status of both project repositories, existing uncommitted changes, shared dependencies, and potential conflicts.

Be particularly careful when modifying existing Project Management, Task Management, Task Calendar, Support Management, and shared components.

Do not overwrite, revert, delete, or interfere with another session's work.

Avoid conflicting database migrations, deployment conflicts, and duplicate architectural changes.

Maintain a separate progress document for this session containing all important findings, decisions, changes, testing results, and pending work.

11. Complete End-to-End Testing

After implementation, test the entire Support Projects functionality through the actual frontend screens.

Use a practical implementation project scenario to verify the complete process:

1. Create a Support Project.
2. Connect it to an existing Task Management project.
3. Select the relevant organisation.
4. Configure the responsible department and employees.
5. Create and assign multiple tasks.
6. Create and link support tickets.
7. Verify that assigned work appears in My Tasks, Task Calendar, and Task Management wherever applicable.
8. Open the Support Project Gantt Chart.
9. Move tasks to different dates using drag and drop.
10. Resize tasks to change their duration.
11. Verify that the updated dates are saved in the backend and database.
12. Verify that the same changes appear in all connected screens.
13. Complete tasks and resolve tickets.
14. Verify that the Support Project progress updates correctly.

Also test multiple Support Projects connected to the same main project, different organisation and department structures, role-based permissions, tenant isolation, and scheduling consistency.

Perform a proper visual and usability review of the actual rendered screens using the selected design skills.

Do not consider the work complete simply because the code compiles or the frontend screen is displayed.

The entire business process must work correctly through the actual application.

Do not claim that functionality is working unless it has actually been tested and verified.

Final Instructions

Think like an experienced enterprise software architect, project management expert, support operations manager, product designer, developer, and real human user.

I want a properly designed, fully integrated, industry-standard, production-ready Support Projects system with a genuinely functional and interactive Gantt Chart.

I do not want another independent or disconnected Project Management system.

Support Projects, Task Management Projects, Workstreams, Tasks, Support Tickets, My Tasks, Task Calendar, and the Gantt Chart must work together consistently.

The system must support different organisations, department structures, and responsibilities without hardcoded assumptions.

I am leaving the detailed architecture, technical decisions, and frontend design to you. Conduct proper research, understand our existing project, and determine the best possible solution.

Do not build a prototype, use mock data, introduce temporary workarounds, or report unverified results.

Once the work is completed, explain to me in simple Gujarati:

- What problems you identified.
- What industry research and design skills you used.
- What architecture you selected and why.
- How Support Projects connect with existing Task Management Projects.
- How tasks and support tickets are managed.
- How different organisations and departments can configure their responsibilities.
- How the interactive Gantt Chart works.
- What frontend, backend, and database changes you made.
- What testing you performed.
- Whether any issues or limitations remain.

Also provide exact screen URLs and practical step-by-step instructions so that I can independently test the complete Support Projects functionality and Gantt Chart through the actual frontend.
