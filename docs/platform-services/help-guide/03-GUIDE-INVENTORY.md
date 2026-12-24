# Guide inventory (from the live menu tree, 21 Dec 2026)

Source: `_evidence/p1-menu-tree-mysql-20261221.txt` and `...-db3-...txt` (identical except Knowledge Graph on dev and Price Books on db3). Every guide below must be written by performing it in the real app; a title or link here is a starting point, not proof. If a screen turns out to be a stub or "coming soon", the guide says so (`status: unfinished-feature`) or is dropped from this list with a reason in `tracks/C-content.md`.

Rule: one guide = one journey. One `start_here` per module. Target about 60 guides. `P1` guides are written first in a wave.

Screenshots come only from the synthetic G2G Demo organisations (tenants 18 to 21, people `demo.*@g2g-demo.example`) or from sentinel test organisations. A real person's name, e-mail or phone must never appear in a guide: mask or retake.

## Wave 1 (parallel with the build)

### Organisation and Master Setup (`/module/organizational-management`)
| slug | guide | place_link | P |
|---|---|---|---|
| org-start-here | Start here: set up your organisation (flow: profile, departments, shifts, centres, roles, people) | module | P1 |
| org-guided-setup | Use Guided Setup | /organization/setup | P1 |
| org-profile | Update the organisation profile | .../organization-setup/organization-profile | P1 |
| org-departments | Create and manage departments | .../organization-setup/department-management | P1 |
| org-shifts | Create a work shift | .../organization-setup/shift-master | |
| org-centers | Add a centre | .../organization-setup/centers | |
| org-employees | Add and manage an employee | .../user-management/employee-directory | P1 |
| org-roles-permissions | Give a role access to a screen | .../user-management/role-and-permissions | P1 |
| org-department-documents | Share documents with your department | .../organization-setup/my-department-documents | |
| org-compliance | Use the compliance and disciplinary libraries | .../compliance-and-discipline | |
| org-readiness | Check readiness before go-live | .../readiness-gates | |

### Task Management (`/module/task-management`)
| slug | guide | place_link | P |
|---|---|---|---|
| task-start-here | Start here: tasks, projects and workstreams | module | P1 |
| task-create-assign | Create a task and assign it | .../my-tasks | P1 |
| task-projects | Create a project and its workstreams | .../projects-and-workstreams | P1 |
| task-dependencies | Link tasks with dependencies | .../dependencies-and-workstreams | |
| task-calendar | Plan your week in the Task Calendar | .../task-calendar | |
| task-reports | Read task reports | .../reports-and-analysis | |
| task-admin | Set statuses, priorities and task permissions | .../task-status, task-priority, task-permission | |

### Support (`/module/crm/support`, organisations that have Support)
| slug | guide | place_link | P |
|---|---|---|---|
| support-start-here | Start here: tickets, contracts and assets | module | P1 |
| support-create-ticket | Create a support ticket | .../tickets | P1 |
| support-handle-ticket | Assign, update and close a ticket | .../tickets | P1 |
| support-faq-templates | Keep the FAQ and e-mail templates | .../faq, .../email-templates | |
| support-contracts-assets | Record a service contract and an asset | .../service-contracts, .../assets | |
| support-projects | Plan a support project on the Gantt | .../projects | |
| support-reports | Read support reports | .../reports | |

### Talent Management (`/module/talent-management`)
| slug | guide | place_link | P |
|---|---|---|---|
| talent-start-here | Start here: hiring requirement to onboarding (flow diagram) | module | P1 |
| talent-requisition | Raise a job requisition and post the job | .../recruitment | P1 |
| talent-candidates | Review candidates and schedule interviews | .../recruitment | P1 |
| talent-offer | Make an offer and hire | .../recruitment | P1 |
| talent-onboarding | Onboard a new joiner | .../onboarding | P1 |
| talent-mobility | Move or promote an employee, plan succession | .../mobility-and-succession | |
| talent-offboarding | Offboard a leaver | .../offboarding | |
| talent-dashboard | Read the Talent dashboard | .../talent-dashboard | |

### Capability Intelligence (`/module/capability-intelligence`)
| slug | guide | place_link | P |
|---|---|---|---|
| cap-start-here | Start here: roles, skills, gaps and development | module | P1 |
| cap-roles-skills | Create job roles with their tasks and skills | .../capability-library | P1 |
| cap-competencies | Define competencies and frameworks | .../competency-library, .../competency-framework | |
| cap-assess | Run a competency assessment | /module/lms/assessments | P1 |
| cap-gaps | Find and close competency gaps | /module/lms/training-and-records/capability-gap-inbox | P1 |
| cap-development | Build a development or career plan | /module/talent-management/development-and-career-paths | |
| cap-certifications | Track certifications | /module/talent-management/certifications | |
| cap-my-growth | See your own capability and growth | .../my-growth | |
| cap-approvals | Approve capability changes and read the audit trail | .../audit | |

## Wave 2

### HRMS (`/module/hrit-solutions`)
hrms-start-here, hrms-attendance (tracking, manage employee attendance, my office hours), hrms-leave-request (request and approve), hrms-leave-setup (leave configuration), hrms-payroll-setup (payroll type, salary structure), hrms-payroll-run (monthly payroll, payslip, register), hrms-expenses (claim and approve), hrms-my-hr, hrms-travel.

### LMS (`/module/lms`)
lms-start-here, lms-my-learning (learn, catalogue), lms-assign-training (assignments, sessions and calendar), lms-course-builder, lms-certificates-records, lms-simulation, lms-team-progress.

### Platform Services (`/platform-services`)
platform-start-here (what each service is for and where to find it), platform-workflows (workflows, my workflows, my approvals), platform-schedules, platform-process-builder, platform-field-settings, platform-communication, platform-audit-log, platform-integrations, platform-event-bus (only if it is reachable by a normal admin).

### Document Library (`/documents`)
docs-start-here, docs-upload-organise (folders, upload, move), docs-share-search (share, search, versions, star), docs-add-help-guide (how an author adds and updates a help guide: this is the guide that explains this system).

## Wave 3

### Sales and Marketing (`/module/crm`)
crm-start-here, crm-leads-contacts, crm-campaigns-outreach, crm-opportunities-quotes, crm-orders-invoices, crm-products-services (products, services, price books, sales kit), crm-signals (market signals, ingestion, portfolio), crm-customer-success, crm-reports.

### Agentic AI (`/module/agentic-ai`)
agentic-start-here, agentic-create-agent (library, create agent, run log, analytics).

### Everyone
general-dashboard (Main Dashboard), general-help (how to use Help Guide: three lines, links to the central screen), general-settings.

AI and Intelligence (`/ai`, administrators): one `ai-start-here` and one guide per console area that is not a stub; decided after the wave 2 walkthrough shows what is real.
