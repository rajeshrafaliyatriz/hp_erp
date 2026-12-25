# The task, word for word, as pasted on 24 Dec 2026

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



# G2G – Product-Project Integration, Customer Implementation Tracking and Customer Portal

I want you to understand our existing G2G platform and independently develop a complete, integrated Customer Portal that connects Sales & Marketing Intelligence, Product Portfolio, Project Management, Customer Implementation, and Support Management.

This is an overnight development task. Work independently throughout the night without waiting for my responses. I will review the completed work tomorrow morning.

## 1. Understand the Existing G2G Platform

Thoroughly investigate both project repositories:

- g2gv0
- hp_erp

Understand the existing frontend, backend, APIs, database architecture, and relationships between:

- Sales & Marketing Intelligence.
- GTM → Product Portfolio.
- Leads.
- Opportunities and Deals.
- Customer Organisations.
- Organisation Contacts.
- Quotations.
- Sales Orders.
- Invoices.
- Customer Success.
- Support Management.
- Task Management.
- Project Management.
- Workstreams.
- Task Calendar.
- Gantt Chart.

Reuse existing functionality and architecture wherever appropriate.

## 2. Connect Product Portfolio with Project Management

Currently, the products available under CRM → Sales & Marketing Intelligence → GTM → Product Portfolio are not properly connected to the projects available under Task Management → Project Management.

For example, an organisation may have three products and three corresponding projects:

- Product A → Project A.
- Product B → Project B.
- Product C → Project C.

I want users to be able to link their products with the corresponding projects through the frontend.

Investigate and determine the correct architecture for this relationship.

The relationship should be properly reflected wherever product and project information is used throughout the platform.

Do not introduce a separate Project Management system or create unnecessary duplicate project records.

## 3. Complete the Lead-to-Customer Process

Our existing sales process follows this general journey:

Product Portfolio → Lead → Opportunity → Customer Organisation → Product Implementation → Customer Support.

When a lead is generated for a particular product and successfully converted into an opportunity and eventually into a customer, the relationship between the purchased product and customer organisation must be maintained.

The customer organisation is already available in Support Management.

Ensure that the entire process remains properly connected and that the support team can easily identify:

- Which organisation purchased the product.
- Which products the organisation purchased.
- Which projects are associated with those products.
- Which implementation activities are required.
- Which employees are responsible for implementation.
- The current implementation status.

Avoid unnecessary duplicate data entry.

## 4. Customer Product Implementation Management

For example, suppose ABC Company purchases Product A.

The support team receives the responsibility to implement Product A for ABC Company within 20 days.

Using our existing Project Management, Task Management, Task Calendar, and Gantt Chart functionality, the support team should be able to create and manage implementation activities such as:

- Initial setup.
- Product configuration.
- Data migration.
- Employee or user configuration.
- Customer training.
- Implementation tasks.
- Support tickets.
- Final handover.

These are only examples. Determine the best implementation process based on our existing platform.

Each customer should have their own implementation progress, tasks, milestones, deadlines, and related tickets, even when multiple customers purchase the same product.

The support team should be able to manage multiple customer implementations without mixing their tasks, timelines, or progress.

The existing Gantt Chart should support the relevant implementation activities and provide a consistent timeline.

Do not create another independent task or project management system.

## 5. Create a Separate Customer Portal

Our G2G users may have customers who do not use G2G themselves.

Therefore, I want a separate, externally accessible Customer Portal where these customers can log in and view their purchased products, implementation progress, support tickets, quotations, invoices, and related information.

Customers should not need access to the main G2G application.

The Customer Portal should provide the following functionality:

### Dashboard

Display a meaningful overview of the customer's products, implementation progress, pending activities, support tickets, and recent updates.

### My Products

Display the products purchased by the customer organisation, along with relevant product details and current status.

### Implementation and Timeline

Customers should be able to understand:

- When implementation started.
- The expected completion date.
- Overall implementation progress.
- Completed activities.
- Activities currently in progress.
- Pending activities.
- Upcoming milestones.
- Expected delivery timelines.
- Relevant delays and updates.

Provide a clean, visually understandable timeline or Gantt Chart view suitable for external customers.

Customers should only see implementation activities and information intended for customer visibility.

### Support Tickets

Customers should be able to:

- Create new support tickets.
- Select the relevant purchased product.
- Describe their issue.
- Upload relevant attachments.
- View existing tickets.
- Track ticket status.
- View responses from the support team.
- Provide additional replies and information.

### Quotations

Display the quotations associated with the customer organisation.

Customers should be able to view and download relevant quotations.

### Invoices

Display the customer's invoices, payment status, and relevant invoice information.

Customers should be able to view and download their invoices.

### FAQ and Help

Provide relevant frequently asked questions, product guidance, and help information.

### Updates

Display relevant product, implementation, and support updates for the customer.

Investigate and determine the most suitable navigation structure and screen organisation for the complete Customer Portal.

## 6. Customer Portal Login and Account Creation

I have attached a screenshot showing the existing People tab within a customer organisation in Sales & Marketing Intelligence.

We already maintain customer contacts within:

Sales & Marketing Intelligence → Sales → Organisations → Organisation Details → People.

For example, if a customer organisation has five contacts, each of those five contacts should have their own Customer Portal account.

The login process should remain simple:

- Login ID: Registered mobile number or email address.
- Requested initial password: customer.

Use the existing organisation contacts as the source of customer accounts. Do not ask administrators to manually enter the same contact information again.

However, the common initial password must not provide unrestricted access to confidential customer information. Implement secure first-time account activation using a verified contact or secure invitation, and require customers to set their own password before accessing private information.

The password “customer” may be used for isolated development or demonstration accounts.

Investigate and implement an appropriate account management mechanism supporting existing and newly added customer contacts.

Customer Portal accounts should remain separate from internal G2G employee accounts.

Each contact should be correctly connected to their customer organisation, and portal access should respect their authorised responsibilities.

## 7. Two-Way Integration Between G2G and Customer Portal

The Customer Portal must use the existing G2G system as its source of business information.

Ensure proper two-way integration.

For example:

- When a support employee completes an implementation task in G2G, the corresponding customer-visible implementation progress should update in the Customer Portal.
- When the implementation team changes a delivery date, the updated timeline should be reflected in the portal.
- When a customer creates a support ticket through the portal, the existing G2G Support Management module should automatically receive that ticket.
- The support team should be able to identify the customer organisation, customer contact, and associated product.
- When the support team responds to a ticket, the customer should see the response in the portal.
- When a customer replies, the support team should receive the reply through G2G.
- When relevant quotations or invoices are created or published in G2G, they should become available to the authorised customer contacts.
- Product and implementation information should remain consistent across both interfaces.

Do not create duplicate ticketing, invoicing, quotation, project, or task management systems.

The Customer Portal should be an external customer-facing interface connected to the existing G2G business functionality.

Ensure proper tenant isolation, customer organisation isolation, contact-level permissions, and protection of internal confidential information.

## 8. Conduct Web Research and Find the Best Design Skills

Before designing the Customer Portal, conduct proper web research on industry-leading customer self-service portals, customer onboarding platforms, customer success platforms, implementation tracking systems, and support portals.

Also search the web for the best available Claude Code design skills suitable for creating modern, production-grade customer portals.

Select the most suitable design skills after reviewing their documentation and capabilities.

Actually use the selected skills throughout the design and implementation process.

**Do not use the Unslop design skill for this task.** Find and use other suitable, high-quality design skills through your own research.

I am leaving the design direction and design skill selection to you.

Do not create a random frontend design without proper research and consideration of the actual user experience.

## 9. Mandatory Human-Centred Design

The Customer Portal will be used by external customers who may have no technical knowledge and may have never used G2G.

Therefore, frontend design and usability are extremely important.

Always remember that human users interact with screens. They cannot see the backend, database, APIs, or internal architecture.

The visual design itself should help customers understand:

- Which products they have purchased.
- How much implementation work has been completed.
- When their product will be ready.
- What is currently pending.
- Whether any action is required from them.
- How to raise a support ticket.
- Where to find invoices and quotations.
- How to obtain assistance.

Use meaningful visual hierarchy, intuitive navigation, clear labels, progress indicators, timelines, and appropriate visual representations.

Avoid:

- Unnecessarily lengthy screens.
- Excessive cards and sections.
- Excessive scrolling.
- Long explanatory paragraphs.
- Confusing navigation.
- Complicated forms.
- Unnecessary technical terminology.
- Raw technical IDs.
- Generic AI-generated designs.
- Prototype-style interfaces.
- Placeholder buttons and functionality.

The entire Customer Portal should feel like a professional, modern, trustworthy, and fully functional enterprise product.

Internal G2G screens affected by this implementation should also be properly designed and easy to use.

## 10. Complete Architecture and Production-Ready Development

I am leaving the detailed architecture, database design, frontend structure, backend implementation, API design, and business logic decisions to you.

Thoroughly understand the existing product and independently determine the best possible solution.

Identify and resolve any feature gaps, process gaps, or missing integrations that prevent the complete customer lifecycle from working properly.

Ensure that the entire system is dynamic and genuinely connected to existing business records.

Do not use mock data, hardcoded records, temporary fixes, shortcuts, duplicate implementations, or prototype functionality.

Preserve existing valid data and working features.

If other development sessions are modifying the same repositories, manage shared dependencies and avoid overwriting their work.

## 11. Overnight Autonomous Development

I will be unavailable throughout the night.

I want you to continue working independently without asking me routine questions, requesting unnecessary confirmations, or waiting for my responses.

Use your own judgement to make appropriate technical, architectural, design, and implementation decisions.

When multiple implementation options are available, analyse them and select the most suitable one based on our existing platform and industry research.

Use parallel agents wherever appropriate for independent research, architecture analysis, implementation, and frontend design.

Maintain a progress document containing important decisions, completed work, remaining work, and implementation details.

Do not stop after preparing a research document or implementation plan.

Continue directly with the actual development and integration work.

If you encounter a genuine blocker, document it, continue other independent work, and return to it when possible.

My expectation is that the complete development work will be ready for my review tomorrow morning.

## 12. Development First – Minimal Testing

The main priority of this overnight session is to complete the development.

Do not spend unnecessary time on comprehensive automated testing, lengthy manual testing, or extensive end-to-end testing.

Perform a quick one-to-two-minute functional smoke check wherever practical, together with the essential build, database migration safety, and access-control checks required for the implementation.

Focus your time on:

1. Understanding the existing system.
2. Conducting relevant research.
3. Designing the architecture and interface.
4. Completing the frontend.
5. Completing the backend and database implementation.
6. Connecting all relevant modules.
7. Completing the Customer Portal.
8. Performing essential verification.
9. Preparing the completed work for my review.

I will personally deploy the completed work and test the actual live frontend.

If I identify any problems or additional requirements, I will provide further instructions.

Do not claim that comprehensive testing or production verification has been completed.

## Final Instructions

Think like an experienced enterprise software architect, product designer, customer success specialist, sales and marketing expert, support operations manager, and full-stack developer.

I want a complete, industry-standard, production-ready Customer Self-Service and Product Implementation Portal connected to our existing G2G platform.

The complete journey should work as one interconnected system:

Product Portfolio → Linked Project → Lead → Opportunity → Customer Organisation → Purchased Product → Product Implementation → Customer Portal → Ongoing Customer Support.

Do not depend on my availability during the night. Independently analyse the system, make appropriate decisions, and complete the development as efficiently as possible.

Do not deploy unfinished changes to the live environment. Prepare the completed implementation for my review and subsequent deployment.

By tomorrow morning, provide me with a clear summary in simple Gujarati explaining:

- What you implemented.
- What architectural decisions you made.
- How Product Portfolio and Project Management are connected.
- How customer implementation management works.
- How customer contact accounts and portal login work.
- How the Customer Portal is connected to G2G.
- Which design skills you researched and used.
- Frontend, backend, and database changes.
- Git branch and commit status.
- Customer Portal URLs and practical usage instructions.
- Any remaining work or limitations.

Start the investigation and development now, and continue working independently until the implementation is complete.
