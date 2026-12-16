"""Splice mutants (16 Dec 2026, lead): each splice of A-splices.md and the same-day linked-events fix is taken OUT in the scratch copy; Track A2's SpliceReadersTest must go red. Writes support_projects_splice_mutants.json."""
import json
import os

ROOT = "D:/dev/spm/hp_erp"
T = "tests/Feature/SupportProjects/SpliceReadersTest.php"
M = []


def add(mid, desc, file, find, replace, flt):
    M.append({"id": mid, "description": desc, "file": file, "find": find, "replace": replace, "path": T, "tests": flt})


VIS = "\App\Services\TaskManagement\ProjectVisibility"
add("SPL4-search-names-hidden-project", "global search names a hidden Support Project again", "app/Http/Controllers/Api/TaskManagement/GlobalSearchController.php",
    f"        {VIS}::for((int) $context['user_id'], (int) $sid)->whereVisible($projectsQuery, 'task_management_projects');\n", "", "test_a_search_by_name_or_by_code")
add("SPL7a-crm-organisation-tab-leaks", "the organisation's linked projects name a hidden Support Project", "app/Http/Controllers/Api/Crm/CrmOrganizationController.php",
    f"        {VIS}::for((int) $identity['user_id'], (int) $identity['sub_institute_id'])->whereVisible($projectsQuery, 'task_management_projects');\r\n", "", "test_the_linked_projects_of_an_organisation")
add("SPL7b-crm-opportunity-tab-leaks", "the opportunity's linked projects name a hidden Support Project", "app/Http/Controllers/Api/Crm/CrmOpportunityController.php",
    f"        {VIS}::for((int) $identity['user_id'], (int) $identity['sub_institute_id'])->whereVisible($projectsQuery, 'task_management_projects');\r\n", "", "test_the_linked_projects_of_an_organisation")
add("SPL8b-calendar-milestones-leak", "the calendar draws a hidden Support Project's milestones", "app/Services/TaskManagement/CalendarFeedService.php",
    "        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'proj');\n", "", "test_a_milestone_and_a_checkpoint")
add("SPL8c-calendar-checkpoints-leak", "the calendar draws a hidden Support Project's checkpoints", "app/Services/TaskManagement/CalendarFeedService.php",
    "        ProjectVisibility::for($viewerId, $subInstituteId)->whereVisible($query, 'p');\n", "", "test_a_milestone_and_a_checkpoint")
add("SPL9-event-link-to-hidden-project", "an event can be linked to a hidden Support Project", "app/Http/Controllers/Api/TaskManagement/CalendarController.php",
    f"                && {VIS}::for((int) $context['user_id'], (int) $context['sub_institute_id'])->canSeeId($id, (string) $context['syear']),", ",", "test_an_event_can_be_linked")
add("SPL10-bulk-import-into-hidden-project", "the bulk import files tasks into a hidden Support Project", "app/Http/Controllers/front_desk/BulkTaskController.php",
    f"if ($project && ! {VIS}::for((int) $userId, (int) $subInstituteId)->canSee($project)) {{", "if (false) {", "test_a_row_that_names")
add("SPL2-dashboard-save-old-rule", "the Dashboard's save forgets the project manager (and the privileged person)", "app/Http/Controllers/Api/TaskManagement/WorkspaceController.php",
    "return \App\Services\TaskManagement\TaskEditAccess::can((int) $context['user_id'], $task);", "return (int) $task->task_allocated_to === (int) $context['user_id'];", "test_the_dashboards_save")
add("LE1-linked-events-leak", "the calendar's linked-events list names a hidden Support Project's events again (the leak found by A2's probe)", "app/Http/Controllers/Api/TaskManagement/CalendarController.php",
    "        if ($this->linksToHiddenProject($context, $linkedType, $linkedId)) {", "        if (false) {", "test_the_events_linked_to_a_support_project")

out = {"_about": "Splice mutants of the Support Projects back end, 16 Dec 2026 (lead), in the scratch copy.", "root": ROOT, "runner": "phpunit", "php": "php", "phpunit": "vendor/phpunit/phpunit/phpunit", "phpunit_args": [],
       "scan_dirs": ["app"], "lock": "D:/g2g-wpa1-work/phpunit.lock", "state_dir": "D:/dev/sp-scratch/lead/mutate-state-splice", "timeout_s": 600, "mutants": M}
with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "support_projects_splice_mutants.json"), "w", encoding="utf-8") as fh:
    json.dump(out, fh, indent=1)
print(len(M), "splice mutants written")
