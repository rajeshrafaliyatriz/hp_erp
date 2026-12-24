# Front end <-> API contract check (Talent), 24 Dec 2026

Front end calls read from `services/talent, hooks, components/domain/talent, lib/talent, app`; routes from `php artisan route:list --json --path=api` (2261 routes).

| | count |
|---|---:|
| `apiClient` calls found | 216 |
| matched a real route (method and path) | 216 |
| **DEAD CALLS** (no route: the screen would get a 404) | **0** |
| URL is not a literal (not checked) | 0 |
| back-end routes of Talent controllers no screen calls (information) | 58 |

## Dead calls

None.


## Not checked: the URL is not a string literal


## Back-end routes of Talent controllers that no screen calls (information)

- GET `candidate-assessment/{p}` -> talent\CandidateAssessmentResponseController@show
- POST `candidate-assessment/{p}/answer` -> talent\CandidateAssessmentResponseController@saveAnswer
- POST `candidate-assessment/{p}/submit` -> talent\CandidateAssessmentResponseController@submit
- GET `candidate-pipeline` -> talent\talent_interviewschedulescontroller@candidatepipeline
- GET `careers/track/{p}` -> talent\CareersController@track
- GET `careers/{p}` -> talent\CareersController@organisation
- GET `careers/{p}/poster-content` -> talent\PosterController@content
- GET `careers/{p}/poster.pdf` -> talent\PosterController@pdf
- GET `careers/{p}/postings/{p}` -> talent\CareersController@posting
- POST `careers/{p}/postings/{p}/apply` -> talent\CareersController@apply
- GET `interview-schedules` -> talent\talent_interviewschedulescontroller@index
- PUT `interview-schedules` -> talent\talent_interviewschedulescontroller@customUpdate
- GET `interview-schedules/create` -> talent\talent_interviewschedulescontroller@create
- DELETE `interview-schedules/{p}` -> talent\talent_interviewschedulescontroller@destroy
- GET `interview-schedules/{p}` -> talent\talent_interviewschedulescontroller@show
- PATCH `interview-schedules/{p}` -> talent\talent_interviewschedulescontroller@update
- GET `interview-schedules/{p}/edit` -> talent\talent_interviewschedulescontroller@edit
- GET `interviewers` -> talent\InterviewController@getInterviewers
- POST `job-applications` -> talent\talent_jobapplicationcontroller@store
- GET `job-applications/candidate/{p}` -> talent\talent_jobapplicationcontroller@getCandidateApplications
- GET `job-applications/create` -> talent\talent_jobapplicationcontroller@create
- GET `job-applications/shortlisted` -> talent\talent_jobapplicationcontroller@getShortlistedCandidates
- DELETE `job-applications/{p}` -> talent\talent_jobapplicationcontroller@destroy
- PATCH `job-applications/{p}` -> talent\talent_jobapplicationcontroller@update
- GET `job-applications/{p}/edit` -> talent\talent_jobapplicationcontroller@edit
- POST `job-applications/{p}/status` -> talent\talent_jobapplicationcontroller@updateStatus
- GET `job-postings/create` -> talent\talent_jobpostingcontroller@create
- GET `job-postings/{p}` -> talent\talent_jobpostingcontroller@show
- PATCH `job-postings/{p}` -> talent\talent_jobpostingcontroller@update
- GET `job-postings/{p}/edit` -> talent\talent_jobpostingcontroller@edit
- GET `mobility/jobs/{p}` -> Api\Mobility\MobilityJobController@show
- GET `mobility/promotions/{p}/readiness` -> Api\Mobility\MobilityPromotionController@readiness
- GET `mobility/transfers/{p}/department-skill-impact` -> Api\Mobility\MobilityTransferController@departmentSkillImpact
- POST `offboarding/cases/{p}/documents/{p}/upload` -> Api\Offboarding\OffboardingController@uploadDocument
- GET `offer-response/{p}` -> talent\OfferResponseController@show
- POST `offer-response/{p}` -> talent\OfferResponseController@respond
- POST `onboarding/documents/{p}` -> Api\Onboarding\OnboardingDocumentController@update
- GET `onboarding/next-steps` -> Api\Onboarding\NextStepsController@index
- POST `onboarding/next-steps/dismiss` -> Api\Onboarding\NextStepsController@dismiss
- POST `onboarding/next-steps/restore` -> Api\Onboarding\NextStepsController@restore
- POST `performance/reviews/{p}/attachments` -> Api\Performance\PerformanceActivityController@storeAttachment
- GET `performance/reviews/{p}/narrative` -> Api\Performance\PerformanceReviewController@narrative
- POST `platform/field-settings/fields/{p}/offer` -> Api\Fields\FieldDefinitionController@offer
- GET `platform/onboarding/journeys/{p}` -> Platform\OnboardingController@journey
- GET `platform/onboarding/overview` -> Platform\OnboardingController@overview
- GET `platform/onboarding/people` -> Platform\OnboardingController@people
- POST `platform/onboarding/seen` -> Platform\OnboardingController@seen
- POST `platform/onboarding/steps/{p}` -> Platform\OnboardingController@step
- GET `positions` -> talent\InterviewController@getPositions
- GET `reports/hiring-analytics` -> Reports\HiringAnalyticsController@getHiringTrends
- POST `talent-acquisition/dropoff` -> talent\TalentAcquisition\CandidateDropoffController@getDropoff
- POST `talent-acquisition/kpis` -> talent\TalentAcquisition\TalentAcquisitionController@getKpis
- GET `talent-offer-letter/{p}` -> talent\TalentOfferController@getOfferLetter
- GET `talent/admin/audit-logs` -> Api\Talent\AdminWorkflowController@auditLogs
- GET `talent/admin/workflows` -> Api\Talent\AdminWorkflowController@index
- GET `talent/admin/workflows/{p}` -> Api\Talent\AdminWorkflowController@show
- DELETE `talent/resume-screenings/{p}` -> talent\ResumeScreeningController@destroy
- PUT `talent/resume-screenings/{p}` -> talent\ResumeScreeningController@update
