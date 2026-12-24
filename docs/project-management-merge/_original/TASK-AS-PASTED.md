# The owner's words as pasted, 22 Dec 2026 (verbatim; two pasted blocks)

## Block 1 — the "deeper, not bigger" template and the standing working instructions

i want a deeper version of this task ,not a bigger one . before rewriting it :
1) say what a top proffetional in this field would do here that i'm not asking for ;
2)name the rawest material  they would start from instead of what has already been digested for me ;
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

Merge Support Projects into Task Management and Integrate the Gantt Chart

I am starting a new development session to consolidate the existing Support Projects functionality into Project Management under Task Management.

1. Remove the Duplicate Support Projects Module

Currently, we have two separate project management systems:

- Support Management → Support Projects.
- Task Management → Project Management.

We no longer require a separate Support Projects module because Project Management already exists under Task Management.

Thoroughly investigate both implementations and merge the necessary Support Projects functionality into the existing Project Management system under Task Management.

Remove the separate Support Projects menu and its redundant frontend, backend, APIs, database architecture, and business logic after successfully migrating all necessary data and dependencies.

Ensure that existing projects, support tickets, tasks, assignments, and related records are preserved.

The final system should have one unified Project Management architecture under Task Management.

2. Integrate the Existing Gantt Chart

We want to retain the interactive Gantt Chart functionality currently available in Support Projects.

Move and properly integrate this functionality into Task Management → Project Management.

The Gantt Chart should display all relevant project-related activities, including:

- Project tasks.
- Employee tasks.
- Assigned tasks.
- Support-related tasks.
- Project-related events.
- Workstream tasks.

Provide appropriate filters so that users can view all relevant activities together or filter them by project, workstream, employee, task type, status, and date range.

Preserve the existing useful Gantt Chart functionality, including drag-and-drop scheduling, task duration resizing, timeline navigation, and expanding or collapsing project groups.

Changes made through the Gantt Chart should be properly saved and reflected across Task Management, My Tasks, Task Calendar, Support Management, and other relevant screens wherever applicable.

Do not create duplicate task records or separate scheduling logic.

3. Frontend Design and User Experience

Pay particular attention to the frontend design and usability.

Conduct web research to identify the best suitable Claude Code design skills and actually use them during the implementation.

Also use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Always remember that real human users interact with the frontend screens. They cannot see the backend, database, APIs, or internal architecture.

The visual design itself should help users understand how to manage projects, view tasks, apply filters, and operate the Gantt Chart without confusion.

The interface should be:

- Clean, compact, and professional.
- Visually intuitive and self-explanatory.
- Consistent with our existing design system.
- Easy to navigate and operate.
- Suitable for everyday project management.
- Industry-standard and production-ready.

Avoid unnecessarily lengthy screens, excessive cards, complicated filters, confusing navigation, unnecessary explanatory paragraphs, and prototype-style designs.

4. Architecture and Implementation

Thoroughly investigate the existing implementation across both project repositories, g2gv0 and hp_erp.

Determine the best approach for consolidating Support Projects into Task Management's existing Project Management architecture.

Properly implement all necessary frontend, backend, API, database, navigation, permission, and module integration changes.

Preserve existing support ticket and task relationships.

Do not introduce temporary fixes, unnecessary hardcoded configurations, duplicate implementations, or workarounds.

Other development sessions may be running in parallel. Do not overwrite or interfere with their work.

5. Fast Execution and Deployment

Complete the development work as quickly and efficiently as possible without compromising implementation quality or design.

Use parallel agents wherever appropriate.

Focus on completing the implementation and deploying the changes to the live environment using our existing deployment process.

Do not include a separate manual testing or comprehensive end-to-end testing phase in the implementation plan at this stage.

Perform only the essential build, compilation, migration safety, and deployment checks required for a safe release.

I will personally review and test the functionality through the live frontend. If I identify any problems, I will provide further instructions.

Perform additional manual or end-to-end testing only when I explicitly request it.

Final Instructions

I want to retain only one Project Management system under Task Management, with all necessary Support Projects functionality properly integrated into it.

The interactive Gantt Chart must become part of the existing Project Management system and provide a unified view of relevant project tasks, employee tasks, assigned tasks, support tasks, and events with appropriate filtering.

I am leaving the detailed architecture and implementation decisions to you after investigating the existing system.

Complete the development, safely deploy the changes to the live environment, and provide me with a short summary in simple Gujarati explaining what was merged, what was removed, and the exact live screen URLs where I can review the changes.

Do not claim that comprehensive testing has been completed. I will perform the manual review myself.
