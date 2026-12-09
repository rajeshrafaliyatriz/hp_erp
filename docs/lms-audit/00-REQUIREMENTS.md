# LMS audit: original requirements (verbatim)

Saved 2026-12-09 from the owner's paste. The text under "Part 1" and "Part 2" is copied unchanged. Only this header and the narrowing below were added.

## Narrowing by the owner, 2026-12-09 (said in chat, Hinglish)

> "abhi courcera per ame sirf research karna hai amare project me uske related koi developmnet nahi karn ahai"

Meaning: for Coursera there is research only for now; no development in our project related to it. Applied here to requirement 2.1.6 as a whole: Coursera and every other external learning platform (Unacademy, Udemy Business, LinkedIn Learning, MCP connectors) are a written research deliverable only. No code, table, config, route, menu row or API call from our project. If the owner later asks for a specific provider to be built, that is a new instruction.

## Part 1: the owner's process request and process rules (verbatim)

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

## Part 2: the task (verbatim)

# 2. Learning Management System (LMS)

## 2.1 Feature Enhancements and Module Improvements

### 1. LMS Sidebar Restructuring and Navigation Improvement

Currently, the LMS module consists of multiple submodules, nested submodules, menus, tabs, and features. However, the existing arrangement of these sections in the navigation sidebar is not properly structured, making it difficult for users to understand the module and navigate between different functionalities.

The entire LMS sidebar should be reviewed and restructured according to the actual functionality, workflow, and operational requirements of the LMS module.

The following improvements are required:

- Review all existing submodules, nested submodules, menus, tabs, screens, and their respective functionalities.
- Arrange all submodules in a logical and systematic order according to the LMS workflow.
- Group related functionalities under appropriate parent menus and submenus.
- Identify whether any existing menu or submodule is placed under an incorrect section.
- Identify and reorganize unnecessary, duplicate, or misplaced navigation options.
- Ensure that users can easily understand where a particular functionality is available and how to access it.
- Maintain consistency in menu names, page names, icons, and navigation hierarchy.
- Ensure that the navigation structure is suitable for employees, managers, trainers, and LMS administrators based on their respective roles and permissions.

The main objective is to restructure the LMS sidebar based on the actual functionality and operational workflow of the module rather than simply rearranging the existing menu items.

### 2. Complete LMS Module Review and Feature Gap Analysis

The entire LMS module should be reviewed in detail to identify missing functionalities, incomplete implementations, non-functional components, and existing feature gaps.

Every submodule, page, screen, tab, button, dropdown, form, and interactive component should be individually reviewed and tested to verify whether it is functioning properly.

There may be certain functionalities where the frontend interface has already been developed, but the corresponding backend functionality has not been implemented. Similarly, there may be functionalities where the backend implementation is available, but the corresponding frontend interface has not been developed or integrated.

The following activities are required:

- Identify buttons, actions, and interactive components that are visible on the frontend but do not perform their intended functionality.
- Identify features where the frontend has been developed, but the backend functionality or API integration is missing.
- Identify existing backend functionalities that are not accessible through the frontend.
- Identify incomplete or partially implemented features.
- Review all forms, dropdowns, filters, search functionalities, tables, and action buttons.
- Verify whether Create, View, Edit, Delete, Assign, Approve, and other available actions are functioning correctly wherever applicable.
- Identify hardcoded or placeholder data that should be connected to actual backend data.
- Identify functionalities that exist but are not properly connected with other relevant LMS features.
- Identify missing validations, error messages, success messages, and loading states.
- Identify missing features that are necessary to complete the overall LMS workflow.
- Review existing UI/UX issues that affect the usability of the module.

The main objective is to ensure that the LMS module is not limited to visually developed screens but functions as a complete and operational system with proper frontend and backend integration.

### 3. End-to-End LMS Workflow Review and Improvement

The complete operational workflow of the LMS module should be reviewed from both the employee's and the administrator's perspectives.

Although functionalities such as course creation, course allocation, employee learning, and course completion may already exist, it is necessary to verify whether all these functionalities are properly connected and working together throughout the entire learning lifecycle.

For example, when a course is allocated to an employee, the employee should be able to access the allocated course, start learning, track progress, complete the required activities, participate in assessments, and successfully complete the course without encountering any non-functional or incomplete features.

The following end-to-end workflow should be reviewed and tested wherever applicable:

1. Course creation and configuration.
2. Course content and learning material management.
3. Course allocation to employees.
4. Course availability in the employee's My Learning section.
5. Employee enrollment and commencement of learning.
6. Learning progress tracking.
7. Assessment, quizzes, and evaluation.
8. Course completion.
9. Certification and learning history management.
10. LMS reports and analytics.

Each stage of the workflow should be individually tested to identify missing connections, incomplete functionalities, unnecessary manual processes, and operational issues.

The review should also identify whether any additional functionality is required between two existing stages to complete the overall learning process.

The main objective is to establish a seamless and complete learning lifecycle within the LMS module, ensuring that users can complete the entire process without interruptions caused by missing or incomplete functionalities.

### 4. Screen-to-Screen Connectivity and Data Synchronization

The LMS module consists of multiple interconnected screens, features, and submodules. Any action performed on a particular screen may directly or indirectly affect other screens or functionalities within the module.

Therefore, every screen should be reviewed not only as an individual page but also in relation to its upstream and downstream dependencies.

Whenever a functionality is performed on a particular screen, the system should ensure that the relevant changes are automatically reflected across all associated screens and functionalities.

For each screen, the following aspects should be reviewed:

- From which screen or functionality the data originates.
- Which previous screens or functionalities are connected to the current screen.
- Which subsequent screens or functionalities depend on the current screen.
- Where the data created or modified on the screen is being utilized.
- Which other screens should be updated when an action is performed.
- Whether Create, Update, Delete, Assign, and other actions are properly reflected across dependent screens.
- Whether the related frontend and backend functionalities are properly synchronized.
- Whether data consistency is maintained across all interconnected submodules.
- Whether changes are reflected across dependent screens without unnecessary manual intervention.

**Example 1: Course Allocation**

When an administrator allocates a course to an employee, the allocation should be reflected in the employee's My Learning section, course allocation records, administrator dashboard, and relevant reports.

**Example 2: Learning Progress**

When an employee completes a lesson or learning activity, the updated progress should be reflected on the course details page, employee learning dashboard, administrator tracking screen, and relevant learning reports.

**Example 3: Course Completion**

When an employee successfully completes a course, the completion status should be updated across all relevant functionalities, including the employee's learning history, course completion records, certification section, and LMS reports, wherever applicable.

**Example 4: Course Modification**

When an administrator modifies a course's information, configuration, or learning content, the changes should be reflected across all relevant screens where the course is displayed or utilized, subject to applicable course versioning and completion rules.

The main objective is to ensure that all LMS functionalities operate as an interconnected system rather than independent screens, and that any relevant action performed within the module is reflected across all associated functionalities.

### 5. Research and Benchmarking of Existing LMS Platforms

Research should be conducted on existing K-12, professional education, and corporate Learning Management Systems to understand their functionalities, operational workflows, navigation structures, and learning methodologies.

Major learning platforms such as Coursera and Unacademy should also be studied to understand how they provide learning experiences for different users, professionals, organizations, and industries.

The research should focus on the following areas:

- LMS module structure and navigation hierarchy.
- Course creation and content management.
- Course allocation and enrollment processes.
- Employee learning experience.
- Learning paths and structured learning programs.
- Assessments, quizzes, and evaluations.
- Certification and course completion management.
- Corporate training and employee development.
- Industry-specific learning requirements.
- Learning progress monitoring and reporting.
- Personalized learning recommendations.
- Competency-based learning and skill development.
- Role-based learning and training programs.

Based on this research, a detailed comparison should be conducted between the existing LMS module and other established learning platforms to identify missing features, workflow improvements, and opportunities for enhancement.

It is also necessary to understand how established learning platforms provide corporate learning solutions for different industries and how their learning programs are structured according to professional requirements.

The main objective is not to directly replicate other learning platforms but to understand their best practices and implement relevant functionalities that improve the existing LMS module according to organizational and industry requirements.

### 6. Third-Party Learning Platform and MCP Integration

The possibility of integrating external learning platforms such as Coursera, Unacademy, and other professional learning platforms should be explored.

These platforms provide professionally developed learning content, structured learning programs, and certification courses that could potentially be utilized within the existing LMS ecosystem.

Research should be conducted to understand whether these platforms provide official APIs, MCP (Model Context Protocol) connectors, enterprise integrations, or other supported integration mechanisms.

The following possibilities should be explored:

- Access external professional courses through the existing LMS module.
- Utilize professionally developed and industry-specific learning content.
- Allocate relevant external courses to employees.
- Recommend courses based on employee job roles, competencies, and skill gaps.
- Track external course enrollment, learning progress, and completion wherever supported.
- Maintain external course completion records and certifications within the employee's learning profile.
- Explore integration with the Capability Intelligence module for competency-based course recommendations.
- Evaluate integration requirements, licensing, subscription costs, data accessibility, and technical feasibility.

The main objective is to utilize professionally developed learning content and certification courses from established learning platforms wherever possible, instead of requiring the organization to manually develop every learning course internally.

The availability of APIs, MCP connectors, and other supported integration mechanisms should be verified during the research phase before implementation.

## 2.2 LMS Functional Audit and Gap Analysis Process

A systematic functional audit should be conducted for every existing LMS submodule, nested submodule, page, screen, tab, and feature.

Each identified issue or requirement should be classified into the following categories:

- **Frontend Gap:** Backend functionality exists, but the corresponding frontend interface is missing.
- **Backend Gap:** Frontend functionality exists, but the corresponding backend implementation is missing.
- **Integration Gap:** Frontend and backend functionalities are available but are not properly connected.
- **Dead Component:** A visible button, action, or component does not perform its intended functionality.
- **Feature Gap:** A necessary LMS functionality is completely missing.
- **Workflow Gap:** Individual features exist, but the end-to-end operational process is incomplete.
- **Synchronization Issue:** Changes made on one screen are not reflected on other associated screens.
- **Navigation Issue:** Menus, submodules, or screens are incorrectly structured or difficult to access.
- **UI/UX Issue:** Existing functionality requires usability or interface improvements.
- **Functional Bug:** An implemented feature does not function as expected.

For every identified issue, the following information should be documented:

- Module and submodule name.
- Page or screen name.
- Feature or component name.
- Existing functionality and current behavior.
- Identified issue or feature gap.
- Expected functionality and behavior.
- Frontend implementation status.
- Backend implementation status.
- Associated and dependent screens.
- Required improvements.
- Implementation priority.

This audit will help the development team understand the current state of the LMS module, identify technical and functional dependencies, and systematically plan the required improvements.

## 2.3 Overall Objective

The overall objective is to transform the existing LMS module into a fully functional, well-structured, interconnected, and scalable Learning Management System.

The focus should not be limited to developing new features or redesigning existing screens. The entire module should be reviewed from a functional, technical, operational, and user experience perspective.

The expected outcomes include:

- A properly structured and user-friendly navigation sidebar.
- Logical organization of submodules and nested submodules.
- Fully functional frontend and backend components.
- Elimination of dead buttons and incomplete functionalities.
- Proper connectivity between all LMS screens and submodules.
- Consistent data synchronization across dependent functionalities.
- A seamless end-to-end employee learning lifecycle.
- Identification and implementation of missing LMS features.
- Improved corporate learning and employee development capabilities.
- Potential integration with external professional learning platforms.
- A strong foundation for future integration with the Capability Intelligence module.

Ultimately, the LMS module should operate as a complete learning ecosystem where course management, course allocation, employee learning, assessments, certifications, progress tracking, reporting, and competency development are properly connected and function together as a unified system.
