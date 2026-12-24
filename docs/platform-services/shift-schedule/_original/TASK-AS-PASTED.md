# Original task, as pasted by the owner on 2026-12-22 (verbatim, do not edit)

## Part 1: the prompt-sharpening template he pasted first

i want a deeper version of this task ,not a bigger one . before rewriting it :
1) say what a top proffetional in this field would do here that i'm not asking for ;
2)name the rawest material  they would start from instead of what has already been digested for me ;
3)name the specific methods and tools they would use ;
4)say what , other than you or me , would show the result is right . then write my prompt  to ask for exactly that and use for the complete task

## Part 2: the execution rules (11 sections), as pasted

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

## Part 3: the task, as pasted

# Merge Shift Master, Attendance, and Schedule Management

I am starting a new development session to consolidate the existing Shift Master, Attendance, and Schedule Management functionality into one unified system under HRIT Management.

## 1. Existing Problem

Currently, we have duplicate shift management functionality in different areas of our platform:

- Organisation Management → Shift Master.
- Employee Directory → Employee Details Drawer.
- HRIT Management → Manage Employee Attendance → Office Hours tab.
- HRIT Management → My Office Hours.

Existing screen URLs:

https://g2gv0.vercel.app/module/hrit-solutions/attendance-management/manage-employee-attendance

https://g2gv0.vercel.app/module/hrit-solutions/attendance-management/my-office-hours

Thoroughly investigate these existing implementations, understand their functionality, architecture, database relationships, and dependencies, and consolidate them into a single, properly integrated system under HRIT Management.

## 2. Unified Shift, Attendance, and Schedule Management

The unified system should support configurable shift names and classifications, such as Morning Shift, Evening Shift, Night Shift, General Shift, and custom shifts based on each organisation's requirements.

Investigate how shift creation, employee shift assignments, office hours, work schedules, attendance, and related business processes should work together.

Ensure proper integration between:

- Talent Management.
- Organisation Management.
- Employee Directory.
- HRIT Management.

For example, when an employee is hired through Talent Management or added directly through Organisation Management, the appropriate shift and work schedule should be assigned and reflected correctly throughout the relevant modules.

Remove duplicate functionality after preserving all useful features, existing data, and valid relationships.

I am leaving the detailed architecture, database structure, business logic, and implementation decisions to you after proper investigation and research.

## 3. Frontend Design and User Experience

Conduct web research to identify suitable Claude Code design skills and actually use them during the redesign.

Also use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Follow our existing design system and create a professional, visually intuitive, compact, and production-ready interface.

Always remember that real human users interact with the frontend screens. They cannot see the backend, database, APIs, or internal business logic.

The visual design itself should help users understand what to do without confusion or lengthy explanatory paragraphs.

The entire process, from creating shifts and assigning employees to managing schedules and attendance, must be accessible and fully functional through the frontend.

## 4. Implementation and Testing

Identify and resolve any existing bugs, feature gaps, process gaps, duplicate functionality, and missing integrations.

Implement the necessary frontend, backend, API, and database changes properly.

Do not introduce temporary fixes, hardcoded workarounds, duplicate systems, or prototype functionality.

Preserve existing data, maintain dynamic role-based permissions and tenant isolation, and ensure that changes do not interfere with other parallel development sessions.

Test the complete end-to-end process through the actual frontend and verify that all connected modules display consistent and accurate information.

## 5. Execution Time and Quality

Work as quickly and efficiently as possible, targeting completion within two hours.

Use parallel agents wherever appropriate for independent analysis, research, implementation, design, and testing.

Do not waste time on unnecessary discussions or repeated investigations. Continue independently unless an important business decision or genuine blocker requires my input.

Do not compromise functionality, architecture, design quality, security, data integrity, or testing to meet the time target. Clearly report any remaining work if complete verification requires more time.

## Final Instructions

I want a unified, industry-standard, production-ready Shift, Attendance, and Schedule Management system under HRIT Management, properly integrated with Talent Management and Organisation Management.

The entire business process must work through the actual frontend screens. Having a working backend and database alone is insufficient.

Once completed, explain the changes, complete workflow, testing results, and any remaining issues in simple Gujarati, along with the relevant screen URLs so that I can independently verify the functionality.

## Part 4: his three answers (2026-12-22, to my questions)

1. Pay effect: **Pay-neutral first.** The new system must reproduce the OLD lateness and payable-days numbers exactly; grace and working-week rules ship as per-organisation switches, OFF by default, effective from the next payroll month only.
2. Databases: **Dev and db3 together** (with the safeguards: dry run, `zz_probe_` rehearsal, before-image, undo, one file at a time; no drops or deletes).
3. Time target: "first try to complete the full development then if time is remain for you you can test small number of then we will live" = finish full development first; then a SMALL set of the most important tests; then he goes live (he pushes and deploys).
