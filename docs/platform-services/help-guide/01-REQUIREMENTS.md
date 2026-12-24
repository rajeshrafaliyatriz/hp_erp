# Original requirements (verbatim, pasted by the owner on 21 Dec 2026)

Kept here so a reset or compaction cannot lose them. Do not edit; add clarifications to `00-PROGRESS.md`.

## Block 1: the "deeper, not bigger" template

i want a deeper version of this task ,not a bigger one . before rewriting it :
1) say what a top proffetional in this field would do here that i'm not asking for ;
2)name the rawest material  they would start from instead of what has already been digested for me ;
3)name the specific methods and tools they would use ;
4)say what , other than you or me , would show the result is right . then write my prompt  to ask for exactly that and use for the complete task

Complete all the assigned tasks properly, one by one, in a systematic and organized manner.

Before starting the implementation, create a detailed execution plan and divide the entire work into clear, manageable steps.

Follow these instructions throughout the execution:

1. **Plan before execution.** Understand all requirements, create a step-by-step plan, identify dependencies and what can run in parallel.
2. **Consistent effort and quality.** Same effort and accuracy in every step; later tasks must not get less care.
3. **Documentation and progress tracking.** A dedicated progress document with: original requirements, detailed plan, completed and pending tasks, current status, important technical decisions, modified files and components, issues and solutions, testing and verification results. Update and save it after each significant step.
4. **Context preservation.** The work may span sessions; save complete progress and relevant context in the documentation; do not rely on the conversation alone.
5. **Resume without context loss.** On a new session or compaction, read the saved documentation, review the original requirements, understand progress, continue without repeating completed work.
6. **Avoid hallucinations and unsupported assumptions.** Verify existing functionality, codebase, architecture, dependencies, database structure and requirements before changing anything.
7. **Parallel agent execution.** Use multiple agents where independent: clear boundaries, no duplicate work, no conflicting changes, shared progress document, review and integrate the work.
8. **Efficient testing and validation.** Plan testing first; test targeted changes and dependents; run development and testing in parallel; quick validation after each step, broader regression at milestones; do not repeat successful tests without a code change; fix critical bugs immediately.
9. **No shortcuts or incomplete work.** Do not skip requirements; every requirement gets equal importance; save time by planning and parallelism, not by lowering quality.
10. **Continuous execution.** Keep going until all tasks are implemented, tested and verified. If a session limit or genuine blocker stops work, save exact progress and the remaining work.
11. **Final verification and completion report.** Review the original requirements against the final implementation. The report lists implemented features, resolved bugs, modified files and components, testing and verification results, integration and compatibility status, and remaining issues. Do not mark a task complete unless it was implemented and verified.

Overall objective: a complete, reliable, production-ready implementation in the shortest reasonable time, with parallel agents, efficient testing, proper documentation and continuous development, without hallucinations or incomplete implementations.

## Block 2: Platform Services, Help Guide / Support

I am starting a new development session to introduce a new menu called **Help Guide / Support** under Platform Services, similar to the functionality available in our K12 project.

The objective is to build a complete, properly integrated, user-friendly, and production-ready Help Guide system that helps users understand and independently operate our entire platform.

### 1. Review the existing K12 Help Guide system
Investigate the Help Guide and Support functionality in our K12 projects (`C:\Users\MILAN\Downloads\next_lms_erp`, `C:\Users\MILAN\Downloads\lms_k12`): design, architecture, functionality, document management, module-wise integration. Use it as a reference and adapt it to our current product's actual requirements.

### 2. Centralised and decentralised Help Guide
Follow our existing centralised and decentralised Platform Services architecture.
- **Centralised:** a dedicated Help Guide / Support menu under Platform Services, reached through the nine-grid navigation button. Users reach help documents and user guides for all authorised modules and sub-modules from this one place, properly categorised.
- **Decentralised:** Help Guide / Support in the existing decentralised dropdown (down arrow in the navigation bar). Inside a module, show that module's guides (for example Talent Management). Where appropriate, also guidance for the sub-module or screen in use.
- Both interfaces use the same document records, APIs, permissions and business logic. Do not create separate Help Guide systems for individual modules.

### 3. Integration with the existing Document Library
Authorised users create or upload help documents directly through the Document Library. Example: a document added under the Help Guide / Support category and associated with the Task Management module appears automatically in the relevant Help Guide section. The same document is reachable through the Document Library, the centralised Help Guide / Support and the decentralised module-specific Help Guide. Users do not upload the same document in several places. Investigate how documents are categorised, associated with modules and sub-modules, published, updated and made available. An update made in the Document Library is reflected in the Help Guide. Respect document permissions, organisation-specific visibility, tenant isolation and user access rights. No duplicate storage, no second Document Library.

### 4. Create complete platform user guides
Prepare the initial help documents for the whole platform. Investigate both repositories (g2gv0 and hp_erp): every module, sub-module, screen, tab, feature and real business process. Create practical guides for daily operations through the frontend. Examples: add and manage employees; create departments and job roles; create and assign tasks; create projects and workstreams; manage recruitment and onboarding; identify and improve employee competency gaps; create and manage support tickets; configure organisation-specific Master Setup; use the different Platform Services; other relevant processes. These are only examples; independently investigate every module and decide which guides are required.

### 5. Short, visual, process-based documents
Users must not read long documents for a simple process. Small, focused documents, each explaining one activity or user journey. Where appropriate include: step-by-step instructions, process flow diagrams, flowcharts, meaningful screenshots of real frontend screens, visual explanations, screen names and URLs, button names, required form fields, practical example values, expected results. Example: Hiring Requirement, Job Requisition, Candidate Application, Interview, Selection, Offer, Hiring, Onboarding. Users get the whole process quickly and open individual guides for detail. Do not invent screens, buttons, features or workflows. If a process is incomplete or unavailable, say its actual status.

### 6. Save the initial help documents
Do not leave documents in chat or in files users cannot reach. Create and save them through the Document Library architecture, associated with their module, sub-module, feature or process. They must be available through the new Help Guide / Support menu. Verify in the real frontend that users can open, read, search and access them. Authorised users can create, update and publish more guides later.

### 7. Web research and mandatory design skills
Before designing, research how leading enterprise SaaS applications implement help centres, product documentation, contextual help and module-specific guidance. Research the best Claude Code design skills and UI/UX resources for production enterprise applications, choose the most appropriate and actually use them in design, implementation and visual review. Also use the previously approved Unslop design skill: https://github.com/heydamir/unslop . No arbitrary design. Follow design principles, industry standards, accessibility requirements and our design system.

### 8. Mandatory human-centred design rules
Real people use the frontend; they cannot see the backend, database or APIs. The design itself must teach how to use the Help Guide. A first-time non-technical user must easily understand: where to find help, how to find guidance for a module, how to search for a feature, which document answers the question, how to follow the instructions, where to go next in the application. Investigate the best approach for module-wise categorisation, sub-module-wise categorisation, search, contextual help, document navigation, process-based guidance, related help documents and document previews (suggestions only). Avoid: unnecessarily lengthy screens, excessive cards and sections, excessive scrolling, confusing navigation, long paragraphs, unnecessary buttons, duplicate information, technical terminology, generic AI-generated designs, prototype-style interfaces, placeholder functionality. It should be so intuitive that nobody needs another help guide for it: clean, professional, compact, visually understandable, easy to use.

### 9. Proper architecture and implementation
Independently analyse the system and decide the best architecture after research. Frontend, backend, APIs, database, Document Library integration, search, categorisation and permissions must all work. No duplicate document management. No unnecessary hard-coded configuration, temporary fixes, shortcuts or workarounds. New modules, sub-modules, features and help documents must be easy to add later. If an important business or architectural decision is needed, explain it to the owner in simple Gujarati with a practical example and a recommendation.

### 10. Parallel development sessions and fast execution
Other sessions may be working on other modules and Platform Services menus. Before changing anything check the Git status of both repositories, uncommitted changes, shared dependencies and potential conflicts. Do not overwrite, revert, delete or interfere with another session's work. Be careful with the Document Library, shared navigation, permissions and common components. Keep a separate progress document for this session. Work fast without lowering quality; use parallel agents for independent research, module analysis, document preparation, design, implementation and testing.

### 11. Complete end-to-end testing
Test through the real frontend that: users reach the centralised Help Guide menu; users reach module-specific help through the decentralised dropdown; authorised users create and upload help documents through the Document Library; documents appear in the right Help Guide categories automatically; document updates show consistently on all screens; search and module-wise filtering work; process diagrams, screenshots and help documents display properly; users see only documents they are authorised to view; organisation-specific documents stay isolated; existing Document Library functionality still works. Verify that the initial guides accurately describe the real application. Do a visual and usability review with the chosen design skills. Do not claim anything works unless tested and verified.

### Final instructions
A complete, unified, production-ready Help Guide / Support system for the whole platform, like the K12 project but adapted to the current product, integrated with the Document Library, with centralised and decentralised access. Create the initial module-wise and sub-module-wise guides with simple process diagrams, visual explanations and short practical user guides, saved so users reach them directly in the application. Architecture, design, categorisation, document structure and implementation decisions are left to the assistant after research. No prototype, no temporary workarounds. The system must be understandable by looking at the screens. Finish as fast as possible without lowering design quality, functionality, documentation accuracy or testing.

When finished, explain to the owner in simple Gujarati:
- How the Help Guide / Support system works.
- How it is connected to the Document Library.
- How centralised and decentralised access works.
- Which module-wise help documents were created.
- How users can add and update help documents.
- What design skills were used.
- What testing was performed.
- Whether any issues remain.

Also give the relevant screen URLs so the owner can verify the whole thing in the real frontend.
