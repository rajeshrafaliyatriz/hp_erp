<?php

namespace App\Http\Controllers\front_desk;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\ResolvesTaskDuty;
use App\Http\Requests\TaskManagement\BulkTaskImportRequest;
use App\Models\front_desk\taskModel;
use App\Models\user\tbluserModel;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;

class BulkTaskController extends Controller
{
    use ResolvesApiIdentity;
    /*
     * THE THIRD PLACE A TASK IS CREATED, AND THE LAST ONE TO LEARN THE RULE.
     *
     * ResolvesTaskDuty's own docblock names this controller as one of three
     * places a `task` row is born, "so the rule has to be identical in all
     * three" — and this was the one that never used it. Every task imported from
     * a spreadsheet was written with no link to the job role duty it came from,
     * so the employee opening it saw an empty "How to do this" panel even when
     * the organisation had already written the procedure.
     *
     * Bulk import is in fact the BEST-informed of the three paths: the file
     * carries a `jobrole` column and the row names the assignee, so where the
     * assign form has to infer, this usually has the answer stated outright.
     */
    use ResolvesTaskDuty;

    /**
     * Bulk Task Import (supports CSV file or JSON task_details)
     */
    public function import(BulkTaskImportRequest $request)
    {
        try {
            $type = $request->type;
            $user_id = $request->user_id;
            $sub_institute_id = ($type == "API")
                ? $this->apiTenantId($request)
                : $request->session()->get("sub_institute_id");

            if ($request->formType != "BulkTask") {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'Invalid formType. Use BulkTask'
                ], 400);
            }

            $insertCount = 0;
            $taskDetails = [];
            $skippedTasks = [];

            // Priority 1: CSV File Upload
            if ($request->hasFile('csv_file')) {
                $file = $request->file('csv_file');
                if (($handle = fopen($file->getRealPath(), "r")) !== false) {
                    $headers = fgetcsv($handle, 1000, ",");
                    if ($headers && count($headers) > 0) {
                        $headers = array_map(function ($header) {
                            $header = (string) $header;
                            $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);

                            return trim($header);
                        }, $headers);
                    }
                    $rowNum = 2;
                    while (($row = fgetcsv($handle, 1000, ",")) !== false) {
                        if (count($headers) === count($row)) {
                            $rowAssoc = array_combine($headers, $row);
                            $rowAssoc['_row_num'] = $rowNum;
                            $taskDetails[] = $rowAssoc;
                        } else {
                            $skippedTasks[] = [
                                'row' => $rowNum,
                                'reason' => 'Row column count does not match header column count'
                            ];
                        }
                        $rowNum++;
                    }
                    fclose($handle);
                }
            }
            // Priority 2: JSON input
            elseif ($request->has('task_details')) {
                $taskDetails = json_decode($request->task_details, true) ?: [];
            }

            if (empty($taskDetails)) {
                return response()->json([
                    'status_code' => 0,
                    'message' => 'No task data provided'
                ], 400);
            }

            foreach ($taskDetails as $index => $taskValue) {
                $rowNum = $taskValue['_row_num'] ?? ($index + 1);
                $taskValue = $this->normalizeTaskRow($taskValue);

                // One row can name several people (semicolon-separated) so a
                // single task gets fanned out to all of them in one insert pass.
                $assignedNamesRaw = trim((string) $this->getTaskFieldValue($taskValue, [
                    'assigned_to',
                    'employee_name_assigned_to',
                    'employee_name',
                    'calendar_assigned_to',
                    'calendar_assignedto',
                ], ''));
                $departmentName = trim((string) $this->getTaskFieldValue($taskValue, ['department'], ''));
                $jobRoleName = trim((string) $this->getTaskFieldValue($taskValue, ['jobrole', 'job_role'], ''));
                $observerName = trim((string) $this->getTaskFieldValue($taskValue, ['observer', 'observation_point'], ''));
                $projectRef = trim((string) $this->getTaskFieldValue($taskValue, ['project', 'project_code', 'project_name'], ''));

                $taskTitle = trim((string) $this->getTaskFieldValue($taskValue, [
                    'task_title',
                    'calendar_subject',
                ], ''));

                $taskDesc = trim((string) $this->getTaskFieldValue($taskValue, [
                    'task_description',
                    'calendar_description',
                ], ''));

                $completionRemarks = trim((string) $this->getTaskFieldValue($taskValue, [
                    'taskcompletation_remarks',
                    'calendar_event_completion_remarks',
                ], ''));

                // Resolve name → user ID
                // Remove extra spaces in case of "John  Doe"
                if ($taskTitle === '') {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Task title is missing', [
                        'assigned_to' => $assignedNamesRaw,
                    ]);
                    continue;
                }

                if ($assignedNamesRaw === '') {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Assigned employee name is missing', [
                        'task_title' => $taskTitle,
                    ]);
                    continue;
                }

                $assignedNames = array_values(array_filter(array_map(
                    'trim',
                    explode(';', $assignedNamesRaw)
                ), fn ($name) => $name !== ''));

                if (empty($assignedNames)) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Assigned employee name is missing', [
                        'task_title' => $taskTitle,
                    ]);
                    continue;
                }

                $projectId = null;
                if ($projectRef !== '') {
                    $projectId = $this->resolveProjectId($sub_institute_id, $projectRef);
                    if ($projectId === null) {
                        $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Project code not found for this tenant', [
                            'task_title' => $taskTitle,
                            'assigned_to' => $assignedNamesRaw,
                        ]);
                        continue;
                    }
                }

                $task_type = $this->normalizeTaskType((int) $sub_institute_id, $this->getTaskFieldValue($taskValue, [
                    'task_type',
                    'task_priority',
                ], 'Medium'));

                $rawTaskDate = $this->getTaskFieldValue($taskValue, [
                    'task_date',
                    'task_deadline',
                    'calendar_start_date_time',
                ]);
                $parsedTaskDate = $this->parseTaskDate($rawTaskDate);
                if (!empty($rawTaskDate) && $parsedTaskDate === null) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Invalid task date format', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'task_date' => $rawTaskDate,
                    ]);
                    continue;
                }
                $task_date = $parsedTaskDate ?? date('Y-m-d');

                $rawRepeatDays = $this->getTaskFieldValue($taskValue, [
                    'repeat_days',
                    'repeat_once_in_every_days',
                ], 1);
                if ($rawRepeatDays !== null && $rawRepeatDays !== '' && (!is_numeric($rawRepeatDays) || (int) $rawRepeatDays < 1)) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Repeat days must be a number greater than 0', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'repeat_days' => $rawRepeatDays,
                    ]);
                    continue;
                }
                $repeat_days = max((int) $rawRepeatDays, 1);

                $rawRepeatUntil = $this->getTaskFieldValue($taskValue, [
                    'repeat_until',
                    'calendar_end_date_time',
                ]);
                $repeat_until = $this->parseTaskDate($rawRepeatUntil);
                if (!empty($rawRepeatUntil) && $repeat_until === null) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Invalid repeat until date format', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'repeat_until' => $rawRepeatUntil,
                    ]);
                    continue;
                }
                if (!empty($repeat_until) && $repeat_until < $task_date) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Repeat until date cannot be earlier than task date', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'task_date' => $task_date,
                        'repeat_until' => $repeat_until,
                    ]);
                    continue;
                }

                $rawStartDate = $this->getTaskFieldValue($taskValue, [
                    'start_date',
                    'planned_start_date',
                    'task_start_date',
                ], '');
                $plannedStartDate = $rawStartDate !== '' ? $this->parseTaskDate($rawStartDate) : null;
                if ($rawStartDate !== '' && $plannedStartDate === null) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Invalid start date format', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'start_date' => $rawStartDate,
                    ]);
                    continue;
                }

                $rawStartTime = $this->getTaskFieldValue($taskValue, ['start_time', 'time_start'], '');
                $timeStart = $rawStartTime !== '' ? $this->parseTaskTime($rawStartTime) : null;
                if ($rawStartTime !== '' && $timeStart === null) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Invalid start time format (use HH:MM)', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'start_time' => $rawStartTime,
                    ]);
                    continue;
                }

                $rawEndTime = $this->getTaskFieldValue($taskValue, ['end_time', 'time_end'], '');
                $timeEnd = $rawEndTime !== '' ? $this->parseTaskTime($rawEndTime) : null;
                if ($rawEndTime !== '' && $timeEnd === null) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Invalid end time format (use HH:MM)', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'end_time' => $rawEndTime,
                    ]);
                    continue;
                }

                if ($timeStart !== null && $timeEnd !== null && $timeEnd <= $timeStart) {
                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'End time must be after start time', [
                        'task_title' => $taskTitle,
                        'assigned_to' => $assignedNamesRaw,
                        'start_time' => $timeStart,
                        'end_time' => $timeEnd,
                    ]);
                    continue;
                }

                $calendarStatus = trim((string) $this->getTaskFieldValue($taskValue, ['calendar_status'], ''));
                $taskStatus = $this->mapTaskStatus($calendarStatus);

                // The walk is the same for every priority. It used to be asked of a word that could only be High, Medium or Low, and a row now keeps Urgent or one of the organisation's own
                // priorities, which must step by the repeat days exactly as they did when they were turned into Medium.
                $dates = $this->getDatesWithoutSundays(in_array($task_type, ['High', 'Medium', 'Low'], true) ? $task_type : 'Medium', $task_date, $repeat_days, $repeat_until);

                /*
                 * WHICH DUTY IS THIS? The tenant-ownership check runs ONCE per
                 * row (it doesn't depend on who the task is assigned to), but
                 * the catalogue-matching fallback runs per assignee below,
                 * since resolveTaskDuty() needs the allocated user's id.
                 *
                 * The spreadsheet may also name the duty outright. If it does,
                 * the id is verified against THIS organisation before it is
                 * trusted, exactly as taskController does: an id belonging to
                 * another tenant is discarded rather than refused, so the task is
                 * still imported as ordinary work instead of failing the row.
                 */
                $claimedDutyId = (int) $this->getTaskFieldValue($taskValue, ['jobrole_task_id', 'duty_id'], 0);
                $verifiedDutyId = null;

                if ($claimedDutyId > 0) {
                    $ownsIt = \Illuminate\Support\Facades\DB::table('s_user_jobrole_task')
                        ->where('id', $claimedDutyId)
                        ->where('sub_institute_id', $sub_institute_id)
                        ->whereNull('deleted_at')
                        ->exists();

                    if ($ownsIt) {
                        $verifiedDutyId = $claimedDutyId;
                    } else {
                        Log::warning('Bulk import named a job-role task it does not own', [
                            'tenant'          => $sub_institute_id,
                            'jobrole_task_id' => $claimedDutyId,
                            'row'             => $rowNum,
                        ]);
                    }
                }

                // Fan one row out to every assignee it named, so an admin can
                // put one task in front of a whole team in a single CSV row.
                foreach ($assignedNames as $assigneeName) {
                    $resolvedUser = $this->resolveTaskUser($sub_institute_id, $assigneeName, $departmentName, $jobRoleName);
                    $matchedUser = $resolvedUser['user'];

                    if (!$matchedUser) {
                        $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, $resolvedUser['reason'], [
                            'task_title' => $taskTitle,
                            'assigned_to' => $assigneeName,
                            'department' => $departmentName,
                            'job_role' => $jobRoleName,
                        ]);
                        continue;
                    }

                    $allocatedUserId = $matchedUser->id;
                    $dutyId = $verifiedDutyId ?? $this->resolveTaskDuty(
                        (int) $sub_institute_id,
                        $taskTitle,
                        (int) $allocatedUserId,
                        $jobRoleName
                    );

                    $baseTask = [
                        'sub_institute_id'         => $sub_institute_id,
                        'jobrole_task_id'          => $dutyId,
                        'SYEAR'                    => $request->syear ?? date('Y'),
                        'task_title'               => $taskTitle,
                        'task_description'         => $taskDesc,
                        'taskcompletation_remarks' => $completionRemarks,
                        'observation_point'        => $observerName ?: null,
                        'repeat_days'              => $repeat_days,
                        'task_type'                => $task_type,
                        'planned_start_date'       => $plannedStartDate,
                        'time_start'               => $timeStart,
                        'time_end'                 => $timeEnd,
                        'TASK_ALLOCATED'           => $user_id,
                        'TASK_ALLOCATED_TO'        => $allocatedUserId,
                        'created_by'               => $user_id,
                        'STATUS'                   => $taskStatus,
                        'CREATED_IP_ADDRESS'       => $request->ip(),
                        'created_at'               => now(),
                        'updated_at'               => now(),
                    ];

                    $insertedTaskIds = [];

                    if (!empty($dates)) {
                        foreach ($dates as $date) {
                            $data = $baseTask;
                            $data['TASK_DATE'] = $date;

                            try {
                                $insert = $this->createTask($data);
                                if ($insert) {
                                    $insertCount++;
                                    $insertedTaskIds[] = $insert->id;
                                    $this->sendTaskNotification($allocatedUserId, $taskTitle, $user_id, $insert->id);
                                } else {
                                    $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Task insert failed for this generated date', [
                                        'task_title' => $taskTitle,
                                        'assigned_to' => $assigneeName,
                                        'task_date' => $date,
                                    ]);
                                }
                            } catch (\Exception $e) {
                                $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, $e->getMessage(), [
                                    'task_title' => $taskTitle,
                                    'assigned_to' => $assigneeName,
                                    'task_date' => $date,
                                ]);
                            }
                        }
                    } else {
                        $baseTask['TASK_DATE'] = $task_date;
                        try {
                            $insert = $this->createTask($baseTask);
                            if ($insert) {
                                $insertCount++;
                                $insertedTaskIds[] = $insert->id;
                                $this->sendTaskNotification($allocatedUserId, $taskTitle, $user_id, $insert->id);
                            } else {
                                $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, 'Task insert failed', [
                                    'task_title' => $taskTitle,
                                    'assigned_to' => $assigneeName,
                                    'task_date' => $task_date,
                                ]);
                            }
                        } catch (\Exception $e) {
                            $skippedTasks[] = $this->buildSkippedTaskDetail($rowNum, $e->getMessage(), [
                                'task_title' => $taskTitle,
                                'assigned_to' => $assigneeName,
                                'task_date' => $task_date,
                            ]);
                        }
                    }

                    if ($projectId !== null) {
                        foreach ($insertedTaskIds as $insertedTaskId) {
                            $this->attachTaskToProject($projectId, $insertedTaskId, $user_id);
                        }
                    }
                }
            }

            return response()->json([
                'status_code'     => $insertCount > 0 ? 1 : 0,
                'message'         => $insertCount > 0 ? "$insertCount tasks imported successfully" : "No tasks were imported",
                'imported'        => $insertCount,
                'skipped_count'   => count($skippedTasks),
                'skipped_details' => $skippedTasks
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'status_code' => 0,
                'error'       => $e->getMessage(),
                'file'        => $e->getFile(),
                'line'        => $e->getLine(),
            ], 500);
        }
    }

    /**
     * Calculate task dates without Sundays
     */
    private function getDatesWithoutSundays($type = "", $task_date = '', $repeat_days = 1, $repeat_until = null)
    {
        $startDate = $task_date ? Carbon::parse($task_date) : Carbon::now();
        $endDate = $repeat_until
            ? Carbon::parse($repeat_until)
            : ($task_date ? Carbon::parse($task_date) : Carbon::create($startDate->year, $startDate->month)->endOfMonth());

        $dates = [];

        if (in_array($type, ['High', 'Medium', 'Low'])) {
            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDays($repeat_days)) {
                if (!$date->isSunday()) {
                    $dates[] = $date->format('Y-m-d');
                }
            }
        } else {
            $period = \Carbon\CarbonPeriod::create($startDate, $endDate);
            foreach ($period as $date) {
                if (!$date->isSunday()) {
                    $dates[] = $date->format('Y-m-d');
                }
            }
        }

        return $dates;
    }

    private function buildSkippedTaskDetail(int $rowNum, string $reason, array $context = []): array
    {
        return array_merge(
            ['row' => $rowNum, 'reason' => $reason],
            array_filter($context, function ($value) {
                return $value !== null && $value !== '';
            })
        );
    }

    private function normalizeTaskRow(array $row): array
    {
        $normalizedRow = [];

        foreach ($row as $key => $value) {
            if ($key === '_row_num') {
                $normalizedRow[$key] = $value;
                continue;
            }

            $normalizedRow[$this->normalizeFieldKey($key)] = is_string($value)
                ? trim($value)
                : $value;
        }

        return $normalizedRow;
    }

    private function normalizeFieldKey($key): string
    {
        $key = strtolower((string) $key);

        return preg_replace('/[^a-z0-9]+/', '', $key);
    }

    private function getTaskFieldValue(array $row, array $possibleKeys, $default = null)
    {
        foreach ($possibleKeys as $key) {
            $normalizedKey = $this->normalizeFieldKey($key);
            if (array_key_exists($normalizedKey, $row) && $row[$normalizedKey] !== '' && $row[$normalizedKey] !== null) {
                return $row[$normalizedKey];
            }
        }

        return $default;
    }

    /**
     * The priority of a row, as the key that is stored. A file is written with the words people read, so the key ("Urgent"), the organisation's own word for it ("P1") and the name of one of
     * its own priorities all work, in any capitals; a word that is none of them is Medium, as it always was. Urgent used to be Medium here too (only High, Medium and Low were read), which
     * made Urgent and every renamed word impossible to import: a fault, fixed.
     */
    private function normalizeTaskType(int $tenant, $taskType): string
    {
        return app(TaskSla::class)->keyForWord($tenant, (string) $taskType) ?? 'Medium';
    }

    private function parseTaskDate($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $formats = [
            'Y-m-d',
            'd-m-Y',
            'd/m/Y',
            'Y/m/d',
            'm/d/Y',
            'd-m-y',
            'd/m/y',
            'Y-m-d H:i:s',
            'd-m-Y H:i:s',
            'd/m/Y H:i:s',
            'd-m-Y h:i A',
            'd/m/Y h:i A',
            'Y-m-d H:i',
        ];

        foreach ($formats as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->format('Y-m-d');
            } catch (\Exception $e) {
            }
        }

        $timestamp = strtotime($value);

        return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
    }

    private function parseTaskTime($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        foreach (['H:i', 'H:i:s', 'h:i A', 'h:i a', 'g:i A'] as $format) {
            try {
                return Carbon::createFromFormat($format, $value)->format('H:i');
            } catch (\Exception $e) {
            }
        }

        return null;
    }

    private function mapTaskStatus(string $calendarStatus): string
    {
        if ($calendarStatus === '') {
            return 'PENDING';
        }

        if (strcasecmp($calendarStatus, 'Planned') === 0 || strcasecmp($calendarStatus, 'Pending') === 0) {
            return 'Pending';
        }

        if (strcasecmp($calendarStatus, 'Held') === 0 || strcasecmp($calendarStatus, 'Completed') === 0) {
            return 'COMPLETED';
        }

        if (strcasecmp($calendarStatus, 'In Progress') === 0) {
            return 'IN PROGRESS';
        }

        if (strcasecmp($calendarStatus, 'On Hold') === 0) {
            return 'ON HOLD';
        }

        return 'PENDING';
    }

    private function resolveTaskUser($subInstituteId, string $assignedName, string $departmentName = '', string $jobRoleName = ''): array
    {
        $assignedName = trim(preg_replace('/\s+/', ' ', $assignedName));

        $searchAttempts = [];
        if ($departmentName !== '' || $jobRoleName !== '') {
            $searchAttempts[] = [$departmentName, $jobRoleName];
            if ($departmentName !== '') {
                $searchAttempts[] = [$departmentName, ''];
            }
            if ($jobRoleName !== '') {
                $searchAttempts[] = ['', $jobRoleName];
            }
        }
        $searchAttempts[] = ['', ''];

        foreach ($searchAttempts as [$departmentFilter, $jobRoleFilter]) {
            $query = tbluserModel::query()
                ->from('tbluser as u')
                ->leftJoin('hrms_departments as hd', 'hd.id', '=', 'u.department_id')
                ->leftJoin('s_user_jobrole as uj', 'uj.id', '=', 'u.allocated_standards')
                ->where('u.sub_institute_id', $subInstituteId)
                ->where('u.status', 1)
                ->select('u.*')
                ->where(function ($nameQuery) use ($assignedName) {
                    $nameQuery
                        ->whereRaw("LOWER(TRIM(CONCAT_WS(' ', COALESCE(u.first_name, ''), COALESCE(u.middle_name, ''), COALESCE(u.last_name, '')))) = ?", [strtolower($assignedName)])
                        ->orWhereRaw("LOWER(TRIM(CONCAT_WS(' ', COALESCE(u.first_name, ''), COALESCE(u.last_name, '')))) = ?", [strtolower($assignedName)])
                        ->orWhereRaw("LOWER(TRIM(u.first_name)) = ?", [strtolower($assignedName)]);
                });

            if ($departmentFilter !== '') {
                $query->whereRaw('LOWER(TRIM(hd.department)) = ?', [strtolower(trim($departmentFilter))]);
            }

            if ($jobRoleFilter !== '') {
                $query->whereRaw('LOWER(TRIM(uj.jobrole)) = ?', [strtolower(trim($jobRoleFilter))]);
            }

            $matches = $query->get();

            if ($matches->count() === 1) {
                return [
                    'user' => $matches->first(),
                    'reason' => null,
                ];
            }

            if ($matches->count() > 1) {
                return [
                    'user' => null,
                    'reason' => 'Multiple active users matched this employee name. Please make the employee name unique in the CSV.'
                ];
            }
        }

        return [
            'user' => null,
            'reason' => 'User not found in this sub institute with the given employee name, department, and job role'
        ];
    }

    private function createTask(array $data)
    {
        return taskModel::withoutEvents(function () use ($data) {
            return taskModel::create($data);
        });
    }

    /**
     * Match a CSV "project" cell against this tenant's projects — code first
     * (unique per tenant), name as a fallback for sheets filled in by hand.
     */
    private function resolveProjectId($subInstituteId, string $projectRef): ?int
    {
        $projectRef = strtolower(trim($projectRef));

        $project = \Illuminate\Support\Facades\DB::table('task_management_projects')
            ->where('sub_institute_id', $subInstituteId)
            ->whereRaw('LOWER(code) = ?', [$projectRef])
            ->first();

        if (!$project) {
            $project = \Illuminate\Support\Facades\DB::table('task_management_projects')
                ->where('sub_institute_id', $subInstituteId)
                ->whereRaw('LOWER(name) = ?', [$projectRef])
                ->first();
        }

        return $project ? (int) $project->id : null;
    }

    /**
     * Link an imported task to its project the same way ProjectController::attachTask
     * does — upsert on (project_id, task_id), since that pair is the table's only
     * unique constraint (a task may sit in more than one project).
     */
    private function attachTaskToProject(int $projectId, int $taskId, $userId): void
    {
        $existing = \Illuminate\Support\Facades\DB::table('task_management_project_tasks')
            ->where('project_id', $projectId)
            ->where('task_id', $taskId)
            ->first();

        if ($existing) {
            return;
        }

        \Illuminate\Support\Facades\DB::table('task_management_project_tasks')->insert([
            'project_id' => $projectId,
            'task_id' => $taskId,
            'workstream_id' => null,
            'created_by' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Send FCM notification
     */
    private function sendTaskNotification($assigneeId, $taskTitle, $assignerId, $taskId)
    {
        $assignee = tbluserModel::find($assigneeId);
        if (!$assignee || empty($assignee->fcm_token)) {
            return;
        }

        try {
            $firebaseKeyPath = storage_path('app/firebase/gapstogrowth-ba988-firebase-adminsdk-fbsvc.json');
            if (!file_exists($firebaseKeyPath)) return;

            $factory = (new Factory)->withServiceAccount($firebaseKeyPath);
            $messaging = $factory->createMessaging();

            $assignerName = tbluserModel::where('id', $assignerId)->value('first_name');

            $message = CloudMessage::withTarget('token', $assignee->fcm_token)
                ->withNotification([
                    'title' => 'New Task Assigned',
                    'body'  => 'You have been assigned: ' . $taskTitle
                ])
                ->withData([
                    'type'       => 'task_assigned',
                    'task_title' => $taskTitle,
                    'assigned_by' => $assignerName,
                    'task_id'    => $taskId,
                    'employee_id' => $assigneeId
                ]);

            $messaging->send($message);
        } catch (\Exception $e) {
            Log::error("Bulk Task Notification Error: " . $e->getMessage());
        }
    }
}
