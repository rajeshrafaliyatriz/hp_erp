# The owner's paste of 23 Dec 2026, saved word for word

Saved by the build session on 23 Dec 2026. The paste had two blocks. The two wrapper tag lines are the only thing removed. Nothing inside the blocks is edited, including the spelling.

- Block 1: the owner's four-question template and his 11 standing execution rules.
- Block 2: the 17-section Organisation Management task (14 requirements, design, architecture, git and PR sections).

The Word file of 12 screenshots he mentions is `C:\Users\vivek\Downloads\Untitled document.docx` (not copied into the repo).

---

## Block 1 (template and standing rules)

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

---

## Block 2 (the task)

Organisation Management – Employee Directory and Organisation Profile Improvements

I am starting a new development session to review and improve the Organisation Management module, particularly the Employee Details drawer, Job Role functionality, and Organisation Profile.

I have attached a Word document containing screenshots of the existing problems. Review the attached document along with the following requirements. The screenshots may not explain everything clearly, so use both sources to understand the issues.

1. Employee Address Tab

The Address tab inside the Employee Details drawer is not working properly. Currently, users are unable to enter or update address information correctly.

The Country, State, City, and PIN Code fields should use appropriate searchable dropdowns with dependent selections.

We already have geographical master data that is being used in Sales Management. Investigate and reuse that existing data and functionality.

Ensure that users can add, edit, save, and view address information properly. Do not create duplicate geographical master data.

2. Employee Details Drawer Size and Layout

The existing Employee Details drawer is too small. Some tabs contain information that cannot be displayed properly within the available space.

Redesign the drawer into a full-size interface with sufficient space to display all employee information comfortably.

Review every tab and sub-tab within the drawer and improve the layout, navigation, spacing, and usability wherever required.

3. Attendance Tab

Currently, the Attendance tab mainly displays shift information. It should also display the employee's actual attendance report and relevant attendance information.

Additionally, there is an Attendance sub-tab under Personal Information and a separate Attendance tab within the Employee Details drawer.

Review both implementations and merge them into one properly designed Attendance section.

Ensure that the employee's attendance records, assigned shifts, office hours, and other relevant information are retrieved from the existing HRIT Management system.

4. Upload Documents and Document Library Integration

The Upload Documents tab must be properly integrated with our existing Document Library.

Users should be able to upload, view, and manage documents associated with the selected employee, subject to their permissions.

Employee-specific documents should appear consistently in both the Employee Details drawer and Document Library wherever applicable.

Do not create separate document storage or duplicate document records.

5. Job Role Skills and KASBA Entries

We have updated our Capability Intelligence architecture, where competencies are defined as bundles of KASBA components.

However, some existing screens still display skills using the old Skill: KABA structure.

Replace the "Job Role Skill" terminology with "Skills" wherever appropriate within the relevant screen.

The Skills section should display actual skills without showing the obsolete KABA structure inside individual skills.

Review the existing Job Role, Skills, KASBA, and Competency relationships and ensure that the frontend follows our updated architecture.

Preserve valid competency mappings and KASBA components within their appropriate functionality.

6. Job Role Tasks – Complete Redesign

The existing Job Role Tasks screen is confusing.

When I open Job Role Tasks, I see Critical Work Functions and Responsibilities, but it is difficult to understand where the actual tasks are and how these entities are related.

Thoroughly investigate the relationships between:

- Job Roles.
- Critical Work Functions.
- Responsibilities.
- Tasks.

Redesign the screen so that users can visually understand the hierarchy and relationships between these entities.

Users should immediately understand which items are work functions, which items are responsibilities, and which items are actual tasks.

Do not compensate for confusing design by adding lengthy notes or explanatory paragraphs. Use proper visual hierarchy, meaningful labels, and intuitive interactions.

7. Level of Responsibility

Investigate whether the Level of Responsibility functionality is working correctly and whether it is properly mapped to employee capabilities.

Review its actual purpose, business logic, database relationships, and integration with Capability Intelligence.

Redesign the relevant screen and ensure that authorised users can add, edit, delete, and manage responsibility levels wherever appropriate.

The feature must have a genuine business purpose and working functionality throughout the relevant process.

8. Competencies and Capability Progress

The Competencies and Capability Progress sections appear to have similar or overlapping functionality.

Thoroughly investigate both sections and understand their actual purpose, data, and business logic.

Merge them into one properly designed section within the Employee Details interface, preserving all useful information and functionality.

Users should be able to easily understand an employee's competencies, proficiency levels, capability gaps, development progress, and overall capability status without navigating through duplicate screens.

Ensure proper integration with the existing Capability Intelligence module.

9. Certificates Tab

Currently, certificates are not being displayed properly in the Certificates tab.

Investigate the root cause and ensure that the employee's actual certificates are displayed correctly.

The Certificates tab must also be properly integrated with Document Library and the existing certification system.

Users should be able to access the relevant employee certificates through the frontend without unnecessary duplicate uploads or records.

10. Transfer History and Employee History

The Transfer History and History tabs are currently not working properly.

Review both sections and determine how they should be organised or consolidated.

The employee's history should display relevant historical information, including:

- Department transfers.
- Job role changes.
- Designation changes.
- Reporting manager changes.
- Employment status changes.
- Employee profile updates.
- Shift assignment changes.
- Other relevant changes throughout the employee's lifecycle.

Integrate this functionality with our existing Audit Log and relevant business records wherever appropriate.

Display meaningful information, previous and updated values, dates, and relevant user names instead of raw technical IDs.

Design the history interface so that users can easily understand what changed, when it changed, and who performed the action.

Do not fabricate historical information that was never recorded.

11. Reporting Method and Reporting Manager

Investigate the purpose and existing functionality of the Reporting Method field within the Reporting sub-tab.

Understand how Reporting Method and Reporting Manager are currently configured and used throughout the platform.

Ensure that both functionalities work correctly and are properly connected to relevant employee reporting, organisational hierarchy, report submission, and approval processes.

Identify and resolve any incomplete functionality or missing integrations.

12. Emergency Contact Details

The Emergency Contact Details functionality has not been implemented properly and needs to be improved.

Users should be able to provide meaningful emergency contact information, including:

- Contact person's name.
- Relationship with the employee.
- Contact number and country code.
- Other relevant contact information.

Relationship options should include appropriate values such as Mother, Father, Spouse, Brother, Sister, Guardian, and other applicable relationships.

Determine the appropriate dynamic configuration using our existing master data wherever available.

Ensure that users can add, edit, and remove emergency contacts properly, with suitable validation and secure employee-specific data storage.

Review all field names, labels, terminology, and spelling across the entire Employee Details interface.

13. Organisation Profile – Sister Companies

Within Organisation Profile, users should be able to edit and delete sister company records and relationships.

Review the existing functionality and implement the missing actions properly.

Ensure that changes are reflected in the database and all related organisational structures.

Handle existing dependencies safely when deleting or removing sister company relationships.

14. Remove Structure Preview

Remove the Structure Preview section from the Organisation Profile tab because we already have a dedicated Structure tab.

Avoid displaying duplicate organisational structure information unnecessarily.

Preserve the existing Structure tab and its useful functionality.

15. Mandatory Design and User Experience Requirements

Pay particular attention to the design of every affected screen, drawer, tab, sub-tab, form, table, and action.

Conduct proper web research to identify the best suitable Claude Code design skills and actually use them during implementation.

Also use our previously approved Unslop design skill:

https://github.com/heydamir/unslop

Always remember that real human users interact with the frontend screens. They cannot see the backend, database, APIs, or internal business logic.

The visual design itself should help users understand how the system works and what they need to do.

Avoid:

- Cluttered interfaces.
- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Long explanatory paragraphs.
- Confusing navigation.
- Duplicate information.
- Unnecessary buttons.
- Technical terminology.
- Incorrect spellings and labels.
- Generic AI-generated designs.
- Prototype-style interfaces.

The design must be professional, compact, visually intuitive, consistent with our existing design system, and easy for any non-technical user to understand and operate.

16. Proper Architecture and Module Integration

Thoroughly investigate both project repositories:

- g2gv0
- hp_erp

Review the actual frontend, backend, APIs, database, business logic, and cross-module dependencies.

Ensure proper integration with Organisation Management, Employee Directory, HRIT Management, Capability Intelligence, Document Library, Audit Log, and other relevant modules.

Use existing shared data, services, and components wherever appropriate.

Do not introduce temporary fixes, hardcoded workarounds, duplicate systems, or incomplete functionality.

Review the attached Word document and independently identify any additional issues directly related to these requirements.

Preserve existing valid data, role-based permissions, and tenant isolation.

Other development sessions may be running in parallel. Do not overwrite or interfere with their work.

17. Fast Development, Git Branches, and Pull Requests

Complete all 14 requirements as quickly and efficiently as possible without compromising implementation quality or frontend design.

Use parallel agents wherever appropriate.

Keep the implementation plan focused on:

1. Reviewing the attached Word document and existing implementation.
2. Analysing the identified problems and dependencies.
3. Completing the frontend, backend, API, and database improvements.
4. Completing the redesign and module integrations.
5. Performing essential build, compilation, and migration safety checks.
6. Committing the completed changes to the appropriate Milan1 and Milan2 branches.
7. Creating the required Pull Requests.

Verify the correct repository and branch mapping before committing changes.

Do not include lengthy automated testing, comprehensive manual testing, or extensive end-to-end testing phases in the current implementation plan.

I want the development work to be completed first.

Prepare the Pull Requests for my review. I will personally merge them and review the functionality through the live frontend.

Do not merge or deploy the Pull Requests on my behalf.

If I identify any problems after reviewing the live application, I will provide further instructions for testing and corrections.

Final Instructions

My objective is to make Organisation Management and the Employee Details interface fully functional, properly integrated, visually intuitive, and production-ready.

I have provided 14 specific requirements and an attached Word document containing screenshots. Understand the actual system and determine the best possible implementation.

Do not apply superficial fixes or simply change the appearance of screens. The underlying functionality, database relationships, and connected business processes must also work correctly.

Complete the development efficiently, maintain a numbered checklist of all 14 requirements, and prepare the required commits and Pull Requests.

Once completed, provide me with a short summary in simple Gujarati containing:

- The status of all 14 requirements.
- The major improvements implemented.
- Relevant frontend screen URLs.
- Git branch and commit details.
- Pull Request links.
- Any remaining limitations or pending work.

Clearly distinguish completed development and basic verification from the final testing and review that I will perform myself.
