# Industry pack build report

- Run: 2026-12-28 06:17:57 (app timezone)
- Connection: `live`, host `128.199.17.97`
- Mode: **APPLY**: packs written as published (frozen)
- Source: the global catalogue only (`s_industries`, `s_jobrole`, `s_jobrole_task`, `s_jobrole_skills`, `master_skills`). No organisation's data was read.
- Competencies, KASBA items and role requirements come from reviewed curation files (`database/industry-packs/curation/`), not from the catalogue; an industry with no file has none.

## Summary (what each pack would hold)

| Industry | Departments | Roles (kept / catalogue) | Tasks (kept / catalogue) | Skills | Role-skill links (kept / catalogue) | Competencies | KASBA items | Role needs | Taxonomy nodes | Frameworks | Level rows | Rows left out |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Accountancy | 11 | 46 / 46 | 790 / 791 | 130 | 1085 / 1085 | 0 | 0 | 0 | 0 | 0 | 25 | 2 |
| Aerospace | 4 | 98 / 102 | 1936 / 1966 | 125 | 3165 / 3197 | 0 | 0 | 0 | 0 | 0 | 25 | 66 |
| Agrifood | 10 | 49 / 49 | 893 / 893 | 58 | 679 / 679 | 0 | 0 | 0 | 0 | 0 | 25 | 1 |
| Air Transport | 18 | 82 / 93 | 1361 / 1481 | 123 | 1823 / 1973 | 0 | 0 | 0 | 0 | 0 | 25 | 282 |
| Arts | 4 | 48 / 48 | 641 / 647 | 46 | 190 / 211 | 0 | 0 | 0 | 0 | 0 | 25 | 27 |
| BioPharmaceuticals Manufacturing | 5 | 26 / 26 | 628 / 654 | 78 | 591 / 619 | 0 | 0 | 0 | 0 | 0 | 25 | 54 |
| Built Environment | 12 | 141 / 141 | 2767 / 2788 | 187 | 2535 / 2565 | 0 | 0 | 0 | 0 | 0 | 25 | 51 |
| Business Management and Administration | 5 | 76 / 76 | 1435 / 1435 | 29 | 1039 / 1039 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Carbon Services and Trading | 0 | 0 / 8 | 0 / 8 | 0 | 0 / 174 | 0 | 0 | 0 | 0 | 0 | 25 | 191 |
| Design | 4 | 25 / 25 | 369 / 369 | 48 | 565 / 572 | 0 | 0 | 0 | 0 | 0 | 25 | 8 |
| Education | 8 | 116 / 116 | 2813 / 3214 | 135 | 2089 / 2098 | 0 | 0 | 0 | 0 | 0 | 25 | 411 |
| Electronics | 2 | 28 / 28 | 432 / 448 | 55 | 554 / 577 | 0 | 0 | 0 | 0 | 0 | 25 | 39 |
| Energy and Chemicals | 7 | 52 / 52 | 955 / 978 | 96 | 1228 / 1252 | 0 | 0 | 0 | 0 | 0 | 25 | 49 |
| Energy and Power | 11 | 105 / 122 | 2065 / 2176 | 137 | 2222 / 2548 | 0 | 0 | 0 | 0 | 0 | 25 | 455 |
| Engineering Services | 6 | 35 / 35 | 731 / 731 | 76 | 1052 / 1052 | 0 | 0 | 0 | 0 | 0 | 25 | 2 |
| Environmental Services | 6 | 28 / 30 | 458 / 462 | 52 | 487 / 545 | 0 | 0 | 0 | 0 | 0 | 25 | 66 |
| Financial Services | 12 | 186 / 186 | 3312 / 3315 | 149 | 2769 / 2769 | 0 | 0 | 0 | 0 | 0 | 25 | 3 |
| Food Manufacturing | 5 | 22 / 27 | 356 / 362 | 72 | 650 / 767 | 0 | 0 | 0 | 0 | 0 | 25 | 129 |
| Food Services | 4 | 30 / 31 | 643 / 653 | 79 | 1142 / 1195 | 0 | 0 | 0 | 0 | 0 | 25 | 64 |
| Government and Public Administration | 6 | 46 / 46 | 549 / 549 | 28 | 413 / 413 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Healthcare | 16 | 193 / 193 | 3923 / 3930 | 174 | 3534 / 3561 | 16 | 108 | 1548 | 14 | 4 | 25 | 34 |
| Hotel and Accommodation Services | 4 | 37 / 37 | 760 / 789 | 90 | 808 / 883 | 0 | 0 | 0 | 0 | 0 | 25 | 106 |
| Human Resource | 12 | 70 / 70 | 1846 / 1847 | 87 | 1181 / 1181 | 0 | 0 | 0 | 0 | 0 | 25 | 4 |
| Information Technology | 12 | 152 / 162 | 3643 / 3795 | 177 | 3279 / 3629 | 28 | 76 | 22 | 10 | 10 | 25 | 514 |
| Intellectual Property | 3 | 11 / 11 | 283 / 283 | 42 | 257 / 273 | 0 | 0 | 0 | 0 | 0 | 25 | 17 |
| Landscape | 5 | 17 / 17 | 370 / 370 | 71 | 398 / 430 | 0 | 0 | 0 | 0 | 0 | 25 | 34 |
| Logistics | 11 | 125 / 125 | 2510 / 2526 | 114 | 1590 / 1604 | 0 | 0 | 0 | 0 | 0 | 25 | 31 |
| Manufacturing | 4 | 149 / 149 | 2762 / 2762 | 35 | 1479 / 1479 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Marine and Offshore | 5 | 29 / 30 | 665 / 665 | 89 | 893 / 893 | 0 | 0 | 0 | 0 | 0 | 25 | 2 |
| Marketing | 5 | 30 / 33 | 572 / 572 | 23 | 374 / 374 | 0 | 0 | 0 | 0 | 0 | 25 | 3 |
| Media | 15 | 153 / 160 | 981 / 981 | 163 | 1355 / 1460 | 0 | 0 | 0 | 0 | 0 | 25 | 112 |
| Precision Engineering | 2 | 15 / 16 | 244 / 244 | 81 | 565 / 565 | 0 | 0 | 0 | 0 | 0 | 25 | 1 |
| Public Transport | 4 | 87 / 87 | 1223 / 1223 | 121 | 2066 / 2189 | 0 | 0 | 0 | 0 | 0 | 25 | 123 |
| Retail | 5 | 24 / 24 | 730 / 736 | 175 | 1336 / 1336 | 0 | 0 | 0 | 0 | 0 | 25 | 7 |
| Science, Technology, Engineering and Mathematics | 2 | 77 / 77 | 1461 / 1461 | 33 | 1340 / 1340 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Sea Transport | 4 | 85 / 85 | 1350 / 1350 | 160 | 1408 / 1408 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Security | 8 | 53 / 53 | 841 / 841 | 61 | 701 / 701 | 0 | 0 | 0 | 0 | 0 | 25 | 0 |
| Social Service | 6 | 63 / 73 | 1335 / 1382 | 69 | 1144 / 1360 | 0 | 0 | 0 | 0 | 0 | 25 | 274 |
| Tourism | 10 | 116 / 116 | 2335 / 3190 | 117 | 1908 / 1908 | 0 | 0 | 0 | 0 | 0 | 25 | 855 |
| Trade Associations and Chambers | 8 | 22 / 22 | 452 / 886 | 65 | 837 / 837 | 0 | 0 | 0 | 0 | 0 | 25 | 434 |
| Training and Adult Education | 5 | 89 / 89 | 2219 / 2617 | 100 | 1518 / 1527 | 0 | 0 | 0 | 0 | 0 | 25 | 408 |
| Wholesale Trade | 4 | 42 / 42 | 932 / 1676 | 76 | 1058 / 1058 | 0 | 0 | 0 | 0 | 0 | 25 | 744 |
| Workplace Safety and Health | 3 | 11 / 11 | 270 / 532 | 54 | 235 / 268 | 0 | 0 | 0 | 0 | 0 | 25 | 295 |

Read "kept / catalogue" as: rows the pack keeps, out of the rows the catalogue holds for that industry before cleaning.

## What was left out, and why

### Accountancy

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Financial Accounting / Management Accounting |
| tasks | same text as another task of the same role | 1 | Audit Manager: Evaluate the impact of changing business environment on clie |

Note: 27 role-skill link(s) carry a word for a level (Basic / Intermediate / Advanced), not a number 1-6: they are kept as written; the copy never guesses a number for them.

### Aerospace

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 4 | General Worker / Operator / Aircraft Maintenance; Store Assistant / Aircraft Maintenance; General Worker / Operator / Manufacturing; Store Assistant / Manufacturing |
| tasks | same text as another task of the same role | 30 | General Worker / Operator: Support implementation of continuous improvement initiatives; General Worker / Operator: Perform tasks to ensure work space efficiency; General Worker / Operator: Perform cleaning and housekeeping tasks; General Worker / Operator: Carry out general duties as assigned; General Worker / Operator: Move aircraft components, equipment and materials from store |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 32 | General Worker / Operator: Workshop Practices Application; General Worker / Operator: Lean Manufacturing; General Worker / Operator: Aviation Legislation Compliance; General Worker / Operator: Knowledge Management; General Worker / Operator: Workplace Safety and Health Framework Development and Implementation |

Note: 1 department name(s) contain " / " and are kept as one department each, because their parts are not departments of their own: Aircraft Engine / Component Maintenance.

### Agrifood

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Agriculture / Aquaculture |

### Air Transport

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 11 | Vice President / Airport Engineering; Vice President / Airport Operations; Vice President / Airside Operations; Vice President / Baggage Services / Flight Operations / Load Control Services / Technical Services / Cargo Operations / Ramp and Technical Ramp Services / Catering Services; Vice President / Cabin Operations |
| tasks | same text as another task of the same role | 120 | Vice President: Strategise organisational workplace safety and/or security p; Vice President: Establish safety and/or security standards for the organisat; Vice President: Collaborate with authorities and other departments to achiev; Vice President: Establish and approve long-term vision and strategies; Vice President: Lead organisational succession planning, capability developm |
| departments | no role of the pack sits in it | 1 | Baggage Services / Flight Operations / Load Control Services / Technical Services / Cargo Operations / Ramp and Technical Ramp Services / Catering Services |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 150 | Vice President: Stakeholder Management; Vice President: Learning and Development; Vice President: Standard Operating Procedures Development; Vice President: Process Improvement and Optimisation; Vice President: Business Negotiation |

### Arts

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 6 | Staging Technician: Operate rigging and motor control boards during performance ; Staging Technician: Perform routine maintenance of technical equipment; Staging Technician: Conduct maintenance to maintain and repair equipment as need; Staging Technician: Identify signs of equipment malfunctions or signal problems; Staging Technician: Conduct regular inventory checks to ensure items are in good |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 21 | Assistant Lighting Designer: Lighting Conceptualisation and Design for Production; Assistant Lighting Designer: Lighting Conceptualisation and Design for Production; Assistant Multimedia Designer: Concept Creation for Production Design; Assistant Multimedia Designer: Multimedia Design; Assistant Multimedia Designer: Multimedia Design |

### BioPharmaceuticals Manufacturing

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 6 | Production Engineer / Biotechnologist: Check equipment parameter records and batch and log sheets; Production Engineer / Biotechnologist: Confirm that waste and rejected by-products are disposed app; Production Executive: Develop SOPs for the calibration and set-up of manufacturing; Production Senior Technician / Production Technician / Assistant Biotechnologist: Dispose waste and rejected by-products appropriately; Production Team Supervisor: Review equipment parameter records and batch and log sheets |
| tasks | orphan: the catalogue has no role of this name for this industry | 20 | Production Manager: Monitor the department's financial inflow and outflow agains; Production Manager: Approve adjustments to manufacturing activities when necessa; Production Manager: Initiate training programmes to build capabilities in the Pr; Production Manager: Delegate production responsibilities to teams across the man; Production Manager: Prepare master production plans to deliver on set productivi |
| role_skills | no role of this name in the pack | 28 | Production Manager: Project Management; Production Manager: Production Optimisation; Production Manager: Process Analytical Technology Implementation; Production Manager: Team Effectiveness Management; Production Manager: Vendor Management |

Note: 1 department name(s) contain " / " and are kept as one department each, because their parts are not departments of their own: Process Development / Manufacturing Science and Technology (MS&T).

### Built Environment

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | orphan: the catalogue has no role of this name for this industry | 21 | Project Manager: Prepare relevant documents to obtain approvals for variation; Project Manager: Manage overall project delivery on time, cost and quality to; Project Manager: Prepare project progress reports; Project Manager: Manage quality standards based on established policies, proc; Project Manager: Manage the various disciplines and project teams to work wit |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 1 | Senior Production Manager: Automation Process Control |
| role_skills | no role of this name in the pack | 29 | Project Manager: Procurement Coordination and Policy Development; Project Manager: Regulatory Submission and Clearance; Project Manager: Asset Management; Project Manager: Design for Maintainability; Project Manager: Workflow Management |

### Business Management and Administration

Nothing was left out.

### Carbon Services and Trading

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | department is empty or "None" in s_industries | 1 | None |
| roles | track is empty or "None" (no department) | 8 | Carbon Accountant / None; Carbon Auditor / None; Carbon Investment Specialist / None; Carbon Project Developer / None; Carbon Trader / None |
| tasks | its role was left out (track is empty or "None" (no department)) | 8 | Carbon Accountant: Perform assigned duties accurately and on time, following or; Carbon Auditor: Perform assigned duties accurately and on time, following or; Carbon Investment Specialist: Perform assigned duties accurately and on time, following or; Carbon Project Developer: Perform assigned duties accurately and on time, following or; Carbon Trader: Perform assigned duties accurately and on time, following or |
| role_skills | no role of this name in the pack | 174 | Carbon Accountant: Quality Assurance Management; Carbon Accountant: Project Execution and Control; Carbon Accountant: Decision Making; Carbon Accountant: Stakeholder Management; Carbon Accountant: Audit Frameworks |

### Design

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Business / Design / Innovation / Technology |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 7 | Creative Technologist: Interaction Design Practice; Creative Technologist: Intellectual Property Management; Creative Technologist: Creative Entrepreneurship; Creative Technologist: Design Sustainability and Ethics Management; Creative Technologist: Design Thinking Practice |

### Education

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Adult Education / Learning Management |
| tasks | same text as another task of the same role | 401 | Centre Leader: Drive buy-in on vision, mission and values within the Centre; Deputy Centre Leader: Align Centre's vision, mission and values across programmes ; Senior Centre Leader: Drive alignment to the organisational vision, mission and va; Assessor: Administer assessment materials to learners in line with imp; Assessor: Analyse assessment data to compile overall and individual re |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 9 | Learning Consultant / Learning Solutionist: Learning Solution Design; Learning Consultant / Learning Solutionist: Workplace Performance Diagnosis; Business Development Manager: Marketing Campaign Management; Business Development Manager: Marketing Communication Plan Development; Learning Quality Manager: Quality Assurance Management |

### Electronics

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | orphan: the catalogue has no role of this name for this industry | 16 | Production Supervisor: Maintain good housekeeping in production areas; Production Supervisor: Apply system indices to manage production process flows; Production Supervisor: Supervise production operations; Production Supervisor: Highlight issues that affect output and operations; Production Supervisor: Interpret information from the networks and/or dashboard for |
| role_skills | no role of this name in the pack | 23 | Production Supervisor: Production Shut-down and Re-start; Production Supervisor: Solutioning; Production Supervisor: Learning and Development; Production Supervisor: Report Writing; Production Supervisor: Production Performance Management |

### Energy and Chemicals

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 2 | Production and Process Engineering / Engineering and Maintenance; Production and Process Engineering / Health, Safety and Environment (HSE) / Engineering and Maintenance / Quality Assurance and Quality Control (QA&QC) / Technical Service, Application and Pr |
| tasks | orphan: the catalogue has no role of this name for this industry | 23 | General Manager / Site Director / Vice President: Ensure the delivery of the organisation's business and annua; General Manager / Site Director / Vice President: Control capital and operational budgets; General Manager / Site Director / Vice President: Recommend changes in production objectives, according to mar; General Manager / Site Director / Vice President: Set strategic objectives for plant maintenance and asset int; General Manager / Site Director / Vice President: Drive the development of new and innovative products to impr |
| role_skills | no role of this name in the pack | 24 | General Manager / Site Director / Vice President: Staff Development Management; General Manager / Site Director / Vice President: Major Hazard Installation Safety Case Management; General Manager / Site Director / Vice President: Business Continuity Management; General Manager / Site Director / Vice President: Environmental Management System Framework Development and Implementation; General Manager / Site Director / Vice President: Technology Road Mapping |

Note: 1 department name(s) contain " / " and are kept as one department each, because their parts are not departments of their own: Quality Assurance and Quality Control (QA&QC) / Technical Service, Application and Product Development / Research and Development (R&D).

### Energy and Power

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Distributed Generation / Electricity Transmission and Distribution / Energy Retail / Energy Trading and Portfolio Management / Gas Systems Operations / Gas Transmission and Distribution / Liq |
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 17 | Network Development Engineer / Gas Transmission and Distribution; Network Development Manager / Gas Transmission and Distribution; Network Development Principal Engineer / Gas Transmission and Distribution; Network Development Senior Technical Officer / Gas Transmission and Distribution; Network Development Technical Officer / Gas Transmission and Distribution |
| tasks | same text as another task of the same role | 111 | Solar PV and ESS Project Development and Asset Maintenance Project Manager: Review overall project plans with construction details and a; Marketing Manager: Manage product performance and end-of-life planning; Network Development Engineer: Lead safety checks in the workplace; Network Development Engineer: Monitor Permits-To-Work; Network Development Engineer: Monitor contractors on safe work practices |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 326 | Network Development Engineer: Continuous Improvement Management; Network Development Engineer: Equipment and Systems Installation and Commissioning Management; Network Development Engineer: Meter and Associated Equipment Maintenance Management; Network Development Engineer: Project Management; Network Development Engineer: Contract Management |

### Engineering Services

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 2 | Engineering Construction and Commissioning / Engineering Design / Engineering Procurement / Project Development; Engineering Construction and Commissioning / Engineering Design / Engineering Procurement / Project Development / Project Financing / Operations and Maintenance |

### Environmental Services

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | department is empty or "None" in s_industries | 1 | None |
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Cleaning Operations / Waste Collection / Materials Recovery / Treatment and Disposal / Environment, Health and Safety |
| roles | track is empty or "None" (no department) | 2 | Waste Management Consultant / None; Waste Process Engineer / None |
| tasks | same text as another task of the same role | 2 | Waste Treatment Supervisor / Waste Disposal Supervisor: Communicate assigned duties to the team; Waste Treatment Supervisor / Waste Disposal Supervisor: Ensure the job and log record entries are updated accurately |
| tasks | its role was left out (track is empty or "None" (no department)) | 2 | Waste Management Consultant: Perform assigned duties accurately and on time, following or; Waste Process Engineer: Perform assigned duties accurately and on time, following or |
| role_skills | no role of this name in the pack | 51 | Waste Management Consultant: Carbon Markets and Decarbonisation Strategies Management; Waste Management Consultant: Waste Treatment Management; Waste Management Consultant: Waste Material Loading and Unloading Administration; Waste Management Consultant: Creative Thinking; Waste Management Consultant: Environmental Management System Policies, Standards, Procedures and Practices Management |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 7 | Pest Control Manager: Customer Management; Pest Control Manager: Workplace Safety and Health Performance Management; Pest Control Manager: Contract Preparation, Evaluation, Negotiation and Tendering; Pest Control Manager: Learning and Development; Pest Control Manager: Contract and Vendor Management |

### Financial Services

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | task text is empty | 1 | Family Office Management Professional:  |
| tasks | same text as another task of the same role | 2 | Family Office Advisor - Private Banking: Assist in determining asset allocation and rebalance portfol; Relationship Management Director - Private Banking / Team Leader: Ensure team members are trained and in compliance with inter |

### Food Manufacturing

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | department is empty or "None" in s_industries | 1 | None |
| roles | track is empty or "None" (no department) | 4 | Bioprocess Engineer (Food Applications) / None; Food Application Scientist and Technologist / None; Food Biotechnologist / None; Food Manufacturing Nutritionist / None |
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 1 | Production Manager / Production |
| tasks | same text as another task of the same role | 2 | Regional Manager / Export Manager: Evaluate effectiveness of customer acquisition and retention; Quality Control Technician / Quality Control Assistant / Laboratory Technician: Maintain integrity, accuracy and completeness of QC data and |
| tasks | its role was left out (track is empty or "None" (no department)) | 4 | Bioprocess Engineer (Food Applications): Perform assigned duties accurately and on time, following or; Food Application Scientist and Technologist: Perform assigned duties accurately and on time, following or; Food Biotechnologist: Perform assigned duties accurately and on time, following or; Food Manufacturing Nutritionist: Perform assigned duties accurately and on time, following or |
| role_skills | no role of this name in the pack | 117 | Bioprocess Engineer (Food Applications): Decision Making; Bioprocess Engineer (Food Applications): Hazards and Risk Control, and Policy Management; Bioprocess Engineer (Food Applications): Production Bioprocess Development; Bioprocess Engineer (Food Applications): Technical Report Writing; Bioprocess Engineer (Food Applications): Food Safety Management |

Note: 1 department name(s) contain " / " and are kept as one department each, because their parts are not departments of their own: Business Development / Production / Quality Assurance and Quality Control / Research and Development.

### Food Services

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 1 | Executive Chef / Pastry and Baking |
| tasks | same text as another task of the same role | 10 | Executive Chef: Develop strategies to improve customer loyalty; Executive Chef: Formulate strategies to leverage emerging technologies to im; Executive Chef: Formulate strategies for continuous improvement; Executive Chef: Develop continuous improvement strategies in line with organ; Executive Chef: Lead relationship building with industry players for busines |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 53 | Executive Chef: Workplace Safety and Health for Food and Beverage Operations; Executive Chef: Food Safety and Hygiene; Executive Chef: E-commerce Management; Executive Chef: Sales Management; Executive Chef: Customer Loyalty and Retention Strategy Design |

### Government and Public Administration

Nothing was left out.

### Healthcare

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 1 | Principal Physiotherapy Manager: Assess risks of work systems, work processes and service del |
| tasks | orphan: the catalogue has no role of this name for this industry | 6 | Business Operations Specialists, All Other: Analyze workflows, coordinate cross-functional teams, develo; Computer Occupations, All Other: Design custom software tools, integrate systems, maintain sp; Information and Record Clerks, All Other: Organize files, input data, verify documents, maintain confi; Office and Administrative Support Workers, All Other: Schedule meetings, manage files, respond to inquiries, assis; Personal Service Managers, All Other: Supervise team members, manage schedules, resolve client con |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 27 | Senior Principal Occupational Therapy Manager: Department Financial Management; Patient Service Assistant Supervisor: Clinical Support for Patient Service Associates; Patient Service Executive: People Management; Patient Service Senior Associate: Clinical Support for Patient Service Associates; Pharmacy Technician: Medication Dispensing |

Note: 5 role-skill link(s) carry a word for a level (Basic / Intermediate / Advanced), not a number 1-6: they are kept as written; the copy never guesses a number for them.

Note: 16 competencies with 108 distinct KASBA items come from the curation file, not from the catalogue. Drafted on 2026-12-26 by Claude at the owner's instruction, WITHOUT a clinical review (the owner chose not to review it). The competencies are generic descriptors, not clinical protocols. Each organisation owns its copy and should adapt it.

### Hotel and Accommodation Services

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 2 | Front Office / Housekeeping; Front Office / Housekeeping / Revenue and Distribution / Sales and Marketing |
| tasks | orphan: the catalogue has no role of this name for this industry | 29 | Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Manage the design and performance of organisation's website ; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Develop communication plans for brand guidelines; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Develop market research parameters to identify market awaren; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Develop strategies to enhance brand reputation and achieve p; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Manage actions to mitigate reputation risk exposure based on |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 53 | Assistant Front Office Manager / Assistant Operations Manager / Duty Manager / Guest Services Manager / Guest Relations Manager: Customer Experience Management; Bell Captain: Technology Adoption and Innovation; Bell Captain: Bell Service Delivery; Butler / Club Floor Officer / Club Floor Agent: Customer Challenges Management; Butler / Club Floor Officer / Club Floor Agent: Workplace Safety and Health Performance Management |
| role_skills | no role of this name in the pack | 22 | Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Data Analytics; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Market Profiling; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Public Relations Management; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Technology Adoption and Innovation; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R: Customer Behaviour Analysis |

### Human Resource

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 3 | Operations and Technology / Performance and Rewards / HR Business Partner / Talent Attraction / Employee Experience and Relations / Talent Management / Learning and Organisation Development; Talent Attraction / Employee Experience and Relations; Talent Management / Learning and Organisation Development |
| tasks | same text as another task of the same role | 1 | Executive, Talent Management and Learning and Organisational Development: Analyse exit interview feedback and provide recommendations |

### Information Technology

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 2 | Infrastructure / Software and Applications / Operations and Support; Strategy and Governance / Infrastructure / Software and Applications |
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 10 | Head of Software Engineering / Software and Applications; Software Architect / Software and Applications; Software Engineering Manager / Software and Applications; Head of Product / Strategy and Governance; Product Manager / Strategy and Governance |
| tasks | same text as another task of the same role | 152 | Chief Data Officer / Chief Artificial Intelligence Officer: Advise the team on new and innovative tools and techniques t; Product Manager: Manage the product line life cycle from strategic planning t; Product Security Engineering Manager: Advise the development of techniques and procedures for the ; Head of Software Engineering: Establish Key Performance Indicators (KPIs) and Service Leve; Head of Software Engineering: Evaluate the suitability of best practices in software devel |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 350 | Associate Security Analyst: Network Administration and Maintenance; Cyber Risk Manager: Learning and Development; Cyber Risk Manager: Cyber Forensics; Cyber Risk Manager: Stakeholder Management; Forensics Investigation Manager: Cyber Forensics |

Note: 28 competencies with 76 distinct KASBA items come from the curation file, not from the catalogue. Frozen on 2026-12-26 from the 28 competencies the owner kept (of 30) in organisation 6, with the categories added by Claude and the frameworks that organisation 6 holds (members that were dropped are left out). Organisation 6 is not read again: this file 

### Intellectual Property

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | IP Legal / Patents Prosecution / IP Strategy |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 16 | Senior IP Legal Associate / IP Legal Associate: Trade Mark Application; Senior IP Legal Associate / IP Legal Associate: Change Management; Senior IP Legal Associate / IP Legal Associate: People Change Management; Senior IP Legal Associate / IP Legal Associate: Organisational Strategy and Policy Realisation; Senior IP Legal Associate / IP Legal Associate: People and Performance Management |

### Landscape

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 2 | Arboriculture / Horticulture and Turf Maintenance / Nursery; Landscape Design / Landscape Implementation / Horticulture and Turf Maintenance / Arboriculture / Nursery |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 32 | Arborist / Arboricultural Consultant: Tree Removal; Arborist / Arboricultural Consultant: Site Assessment and Analysis; Arborist / Arboricultural Consultant: Workplace Safety and Health Policy Development; Arborist / Arboricultural Consultant: Landscape Irrigation Management; Arborist / Arboricultural Consultant: Stakeholder Management |

### Logistics

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Freight Forwarding and Operations / Logistics Process Improvement and Information System / Logistics Solutioning and Programme Management / Sales and Customer Service / Transportation Managem |
| tasks | orphan: the catalogue has no role of this name for this industry | 16 | Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Develop intervention strategies to mitigate gaps in delivery; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Develop risk mitigation plans; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Manage teams in the workplace; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Optimise use of allocated resources within business activiti; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Develop intervention strategies to mitigate gaps in delivery |
| role_skills | no role of this name in the pack | 14 | Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Logistics Solutions Sales; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Stakeholder Management; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Risk Management and Administration; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Strategic Service Excellence; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage: Pricing for Warehouse Services and Operations |

### Manufacturing

Nothing was left out.

### Marine and Offshore

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Design and Engineering / Production Engineering |
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 1 | Project Manager / Project Management |

### Marketing

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | track is not a department of this industry in s_industries | 3 | General Manager / Site Director / Vice President / Production and Process Engineering / Health, Safety and Environment (HSE) / Engineering and Maintenance / Quality Assurance and Quality Control (QA&QC) / Technical Service, Application and Pr; Marketing Communications Manager / Digital Marketing Manager / Public Relations Manager / Assistant Marketing Communications Manager / Assistant Digital Marketing Manager / Assistant Public R / Sales and Marketing; Business Development Manager / Sales and Marketing Manager / Vertical Sales Account Manager / Key Account Manager / Project Cargo Sales Manager / Route Development Manager / Trade Lane Manage / Sales and Customer Service |

### Media

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | no task left after cleaning | 7 | Assistant Director / Content Production and Management; Production Assistant / Content Production and Management; Marketing Executive / Media Business Management; Marketing Manager / Media Business Management; Product Manager / Media Business Management |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 31 | Sound Editor / Sound Engineer: Sound Design and Creation; Supervising Sound Editor (Sound Mixing): Sound Mixing; Director (Single Camera Production, Multiple Camera Production): Production team and Crew Selection; Production Manager (Location Scouting): Production Budget Management; Assistant Producer - Games: Project Management |
| role_skills | no role of this name in the pack | 74 | Assistant Director: Production Operations; Assistant Director: Production Planning and Scheduling; Assistant Director: Emergency Response Management; Assistant Director: Direction; Assistant Director: Emergency Response Management |

### Precision Engineering

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 1 | Production Supervisor / Management |

### Public Transport

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 123 | Senior Technician: Bus Body Work Maintenance; Senior Technician: Bus Engine System Maintenance; Senior Technician: Bus Steering and Suspension Systems Maintenance; Senior Technician: Bus Air-Conditioning Systems Maintenance; Senior Technician: Bus Brake Systems Maintenance |

### Retail

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Retail Operations / Brand Management / Marketing / Merchandising / E-Commerce (Omni-Channel) |
| tasks | same text as another task of the same role | 6 | Brand Executive / Customer Loyalty Executive: Analyse target profiles; Brand Manager / Customer Loyalty Manager: Identify demographics and characteristics of target profiles; Marketing Executive: Produce contents for web, blogs, vlogs, e-newsletters and/or; Marketing Executive: Evaluate emerging technological changes for adaption of mark; Merchandising Director: Set price positioning direction |

### Science, Technology, Engineering and Mathematics

Nothing was left out.

### Sea Transport

Nothing was left out.

### Security

Nothing was left out.

### Social Service

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Social Work / Youth Work / Care and Programme |
| roles | merged into the role of the same name in another department (its tasks and skills are kept on that role) | 10 | Director / Psychology; Manager / Assistant Manager / Psychology; Assistant Director / Senior Manager / Social Work; Deputy Director / Senior Assistant Director / Social Work; Director / Social Work |
| tasks | same text as another task of the same role | 47 | Assistant Manager: Foster professional partnerships across agencies to provide ; Assistant Manager: Support cross-unit and team programmes of the centre or depa; Assistant Manager: Support the cultivation of the agency's values, vision and m; Assistant Manager: Identify capability gaps in the team; Assistant Manager: Implement developmental programmes for the team |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 216 | Care Staff: Support Service to Seniors; Care Staff: Social Service Programme Evaluation; Care Staff: Client Supervision; Care Staff: Reflexive Practice; Care Staff: Intervention Implementation |

### Tourism

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 855 | Marketing Director: Lead development of measures to promote product and service ; Marketing Director: Lead conceptualisation of marketing campaigns across traditi; Marketing Director: Set marketing campaign key performance indicators and target; Marketing Director: Lead enhancement of customer experience across traditional, ; Marketing Director: Develop events' themes through collaboration with internal s |

### Trade Associations and Chambers

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 434 | Branding, Marketing & Communications Director / Assistant Director: Drive relationship building with vendors and creative agenci; Branding, Marketing & Communications Director / Assistant Director: Drive adoption of new digital marketing technologies into ex; Branding, Marketing & Communications Director / Assistant Director: Present the department's annual workplan in line with the or; Branding, Marketing & Communications Director / Assistant Director: Endorse marketing campaign collaterals to ensure alignment w; Branding, Marketing & Communications Director / Assistant Director: Oversee and ensure online and offline advertising and market |

### Training and Adult Education

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| departments | a list of other departments, not a department (its roles go to the first one named) | 1 | Adult Education / Learning Management |
| tasks | same text as another task of the same role | 398 | Assessor: Administer assessment materials to learners in line with imp; Assessor: Analyse assessment data to compile overall and individual re; Assessor: Analyse assessment data and outcomes to evaluate accreditati; Assessor: Communicate assessment process to learners in line with impl; Assessor: Analyse assessment data to identify learning gaps and perfor |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 9 | Learning Consultant / Learning Solutionist: Learning Solution Design; Learning Consultant / Learning Solutionist: Workplace Performance Diagnosis; Business Development Manager: Marketing Campaign Management; Business Development Manager: Marketing Communication Plan Development; Learning Quality Manager: Quality Assurance Management |

### Wholesale Trade

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 744 | Credit Manager: Provide on-the-job training and performance evaluation to su; Credit Manager: Develop corporate governance measures; Credit Manager: Approve credit applications within specified limits, and esc; Credit Manager: Evaluate how workplace technology approach can be revised ba; Credit Manager: Evaluate reports on portfolio credit exposure including revi |

### Workplace Safety and Health

| Component | Reason | Rows | Examples |
|---|---|---:|---|
| tasks | same text as another task of the same role | 262 | Workplace Safety and Health Manager: Update internal and external WSH information, regulations, s; Director / Senior Regional Manager / Senior Corporate Manager: Support development of organisational business goals; Director / Senior Regional Manager / Senior Corporate Manager: Identify principal risks to the organisation; Director / Senior Regional Manager / Senior Corporate Manager: Suggest strategies in attracting new employees based on busi; Director / Senior Regional Manager / Senior Corporate Manager: Conduct key stakeholder analysis to identify key internal an |
| role_skills | same skill already linked to the role (one link per role and skill, at its highest level) | 33 | Occupational Hygiene Officer: Local Exhaust Ventilation System Management; Occupational Hygiene Officer: Confined Space Management; Occupational Hygienist: Local Exhaust Ventilation System Management; Workplace Safety and Health Coordinator: Workplace Safety and Health Management in Manufacturing Industry; Workplace Safety and Health Coordinator: Workplace Safety and Health Management in Construction Industry |
