<?php

namespace App\Services\Import;

use App\Enums\DocumentAccessLevel;
use App\Enums\ImportBatchStatus;
use App\Enums\ImportRowAction;
use App\Enums\Priority;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Services\CompanyRoleSyncer;
use App\Support\Access\AccessProfileCache;
use App\Support\TaskDueDateExtension;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes a validated ImportBatch's import_rows to the real tables, one
 * stage per sheet-group, each in its own transaction, in the fixed order
 * the spec requires: Companies -> Departments -> Users -> Company Roles
 * (full resync) -> Projects -> Tasks+Subtasks+Task Documents+Task
 * Comments (the last three only depend on Tasks, so they share a stage).
 *
 * Every stage resolves cross-sheet references (Company name, Project
 * name, Task Ref, ...) against ImportCommitResolution — ids ACTUALLY
 * written moments earlier in this same commit — never against
 * import_rows.raw_data text. A stage failing after earlier stages
 * succeeded leaves the batch partially_committed with completed_stages
 * recorded, rather than the whole commit silently rolling everything
 * back to nothing.
 */
class ImportCommitService
{
    public function __construct(
        private readonly EmployeeIdGenerator $employeeIdGenerator,
        private readonly CompanyRoleSyncer $companyRoleSyncer,
    ) {}

    public function commit(ImportBatch $batch, User $importer): ImportCommitSummary
    {
        $batchUuid = (string) Str::uuid();
        app()->instance('import.current_batch_id', $batchUuid);

        $resolution = new ImportCommitResolution;
        $summary = new ImportCommitSummary($batch);
        $completedStages = [];

        try {
            $this->commitCompanies($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'companies';

            $this->commitDepartments($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'departments';

            $this->commitUsers($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'users';

            $this->commitCompanyRoles($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'company_roles';

            $this->commitProjects($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'projects';

            $this->commitTasksAndChildren($batch, $importer, $batchUuid, $resolution, $summary);
            $completedStages[] = 'tasks_and_children';

            $batch->update([
                'status' => ImportBatchStatus::Committed,
                'uuid' => $batchUuid,
                'completed_stages' => $completedStages,
                'committed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $batch->update([
                'status' => ImportBatchStatus::PartiallyCommitted,
                'uuid' => $batchUuid,
                'completed_stages' => $completedStages,
            ]);

            throw $e;
        } finally {
            app()->forgetInstance('import.current_batch_id');
        }

        return $summary;
    }

    // -- stages --------------------------------------------------

    private function commitCompanies(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $rows = $this->commitEligibleRows($batch, 'Companies');

            foreach ($rows as $row) {
                $data = $row->raw_data;
                $name = $data['name'];
                $idCode = $data['id'] ?? null;

                if ($idCode) {
                    $organizationId = ImportIdCodec::decode(ImportIdCodec::COMPANY_PREFIX, $idCode);
                    $organization = Organization::findOrFail($organizationId);
                    $before = $organization->name;
                    $organization->update(['name' => $name]);

                    if ($before !== $name) {
                        $this->writeAuditLog($importer, $batchUuid, $organization->id, 'organization.updated', 'organization', $organization->id, [
                            'name' => ['old' => $before, 'new' => $name],
                        ]);
                        $summary->increment('Companies', 'updated');
                    } else {
                        $summary->increment('Companies', 'unchanged');
                    }
                } else {
                    $organization = Organization::create([
                        'name' => $name,
                        'slug' => Organization::generateUniqueSlug($name),
                    ]);
                    $this->writeAuditLog($importer, $batchUuid, $organization->id, 'organization.created', 'organization', $organization->id, ['name' => $name]);
                    $summary->increment('Companies', 'created');
                }

                $resolution->organizationIdsByName[$resolution->normalize($name)] = $organization->id;
                $row->update(['entity_id' => $organization->id]);
            }
        });
    }

    private function commitDepartments(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $rows = $this->commitEligibleRows($batch, 'Departments');

            foreach ($rows as $row) {
                $data = $row->raw_data;
                $name = $data['name'];
                $companyName = $data['company'];
                $idCode = $data['id'] ?? null;
                $organizationId = $this->resolveOrganizationId($companyName, $resolution);

                if ($idCode) {
                    $departmentId = ImportIdCodec::decode(ImportIdCodec::DEPARTMENT_PREFIX, $idCode);
                    $department = Department::withoutGlobalScopes()->findOrFail($departmentId);
                    $before = ['name' => $department->name, 'organization_id' => $department->organization_id];
                    $department->update(['name' => $name, 'organization_id' => $organizationId]);

                    $diff = collect($before)
                        ->filter(fn ($old, $key) => $old !== $department->getAttribute($key))
                        ->mapWithKeys(fn ($old, $key) => [$key => ['old' => $old, 'new' => $department->getAttribute($key)]])
                        ->all();

                    if (! empty($diff)) {
                        $this->writeAuditLog($importer, $batchUuid, $organizationId, 'department.updated', 'department', $department->id, $diff);
                        $summary->increment('Departments', 'updated');
                    } else {
                        $summary->increment('Departments', 'unchanged');
                    }
                } else {
                    $department = Department::create(['organization_id' => $organizationId, 'name' => $name]);
                    $this->writeAuditLog($importer, $batchUuid, $organizationId, 'department.created', 'department', $department->id, ['name' => $name, 'organization_id' => $organizationId]);
                    $summary->increment('Departments', 'created');
                }

                $resolution->departmentIdsByKey[$resolution->departmentKey($companyName, $name)] = $department->id;
                $row->update(['entity_id' => $department->id]);
            }
        });
    }

    private function commitUsers(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $rows = $this->commitEligibleRows($batch, 'Users');

            // Users are global (not tenant-scoped), but audit_log.
            // organization_id is a required FK — use the first company
            // this username is mentioned for on the Company Roles tab in
            // this same file as the audit entry's scope.
            $firstCompanyByUsername = $this->commitEligibleRows($batch, 'Company Roles')
                ->groupBy(fn (ImportRow $row) => $row->raw_data['username'])
                ->map(fn ($rows) => $rows->first()->raw_data['company']);

            foreach ($rows as $row) {
                $data = $row->raw_data;
                $username = $data['username'];
                $existing = User::where('username', $username)->first() ?? User::where('email', $data['email'])->first();

                $type = ucfirst(strtolower($data['type']));
                $employeeId = $data['employee_id'] ?? null;
                if (empty($employeeId)) {
                    $employeeId = $this->employeeIdGenerator->next(strtolower($type));
                }

                $plainPassword = $data['password'] ?? null;
                if (empty($plainPassword) && ! $existing) {
                    $plainPassword = Str::password(16);
                    $summary->temporaryPasswords[$username] = $plainPassword;
                }

                $attributes = [
                    'username' => $username,
                    'name' => $data['name'],
                    'employee_id' => $employeeId,
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                ];

                if ($existing) {
                    $before = [
                        'username' => $existing->username,
                        'name' => $existing->name,
                        'employee_id' => $existing->employee_id,
                        'email' => $existing->email,
                        'phone' => $existing->phone,
                    ];
                    $existing->update($plainPassword ? [...$attributes, 'password' => $plainPassword] : $attributes);
                    $user = $existing;

                    $diff = collect($attributes)
                        ->filter(fn ($new, $key) => $before[$key] !== $new)
                        ->mapWithKeys(fn ($new, $key) => [$key => ['old' => $before[$key], 'new' => $new]])
                        ->all();
                    $action = 'user.updated';
                    $kind = 'updated';
                } else {
                    $user = User::create([...$attributes, 'password' => $plainPassword, 'is_active' => true]);
                    $diff = $attributes;
                    $action = 'user.created';
                    $kind = 'created';
                }

                $companyName = $firstCompanyByUsername[$username] ?? null;
                if ($companyName && (! empty($diff))) {
                    $organizationId = $this->resolveOrganizationId($companyName, $resolution);
                    $this->writeAuditLog($importer, $batchUuid, $organizationId, $action, 'user', $user->id, $diff);
                }

                $summary->increment('Users', empty($diff) ? 'unchanged' : $kind);
                $resolution->userIdsByUsername[$username] = $user->id;
                $row->update(['entity_id' => $user->id]);
            }
        });
    }

    private function commitCompanyRoles(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $rows = $this->commitEligibleRows($batch, 'Company Roles');
            $rowsByUsername = $rows->groupBy(fn (ImportRow $row) => $row->raw_data['username']);
            $roleSlugsByName = Role::assignableInCompany()->get()->keyBy(fn (Role $role) => strtolower($role->name));

            foreach ($rowsByUsername as $username => $userRows) {
                $userId = $this->resolveUserId($username, $resolution);
                $user = User::findOrFail($userId);

                $roles = [];
                foreach ($userRows as $row) {
                    $companyName = $row->raw_data['company'];
                    $roleSlug = $roleSlugsByName[strtolower(trim($row->raw_data['role']))]->slug;
                    $organizationId = $this->resolveOrganizationId($companyName, $resolution);
                    $roles[$organizationId] = $roleSlug;
                }

                $changes = $this->companyRoleSyncer->sync($user, $roles);

                foreach ($changes as $organizationId => $kind) {
                    $action = match ($kind) {
                        'created' => 'org_member.created',
                        'updated' => 'org_member.updated',
                        'deleted' => 'org_member.deleted',
                    };
                    $this->writeAuditLog($importer, $batchUuid, $organizationId, $action, 'org_member', $organizationId, [
                        'user_id' => $user->id,
                        'role' => $roles[$organizationId] ?? null,
                    ]);
                    $summary->increment('Company Roles', $kind);
                }

                if (empty($changes)) {
                    $summary->increment('Company Roles', 'unchanged');
                }

                foreach ($userRows as $row) {
                    $row->update(['entity_id' => $user->id]);
                }
            }
        });
    }

    private function commitProjects(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $rows = $this->commitEligibleRows($batch, 'Projects');

            foreach ($rows as $row) {
                $data = $row->raw_data;
                $name = $data['name'];
                $companyName = $data['company'];
                $idCode = $data['id'] ?? null;
                $organizationId = $this->resolveOrganizationId($companyName, $resolution);

                $clientUsername = $data['client_username'] ?? null;
                $clientUserId = $clientUsername ? $this->resolveUserId($clientUsername, $resolution) : null;

                $attributes = [
                    'organization_id' => $organizationId,
                    'name' => $name,
                    'description' => $data['description'],
                    'is_external' => (bool) $clientUserId,
                    'status' => $data['status'] ? $this->resolveEnumValue(ProjectStatus::cases(), $data['status']) : ProjectStatus::Open->value,
                    'priority' => $data['priority'] ? $this->resolveEnumValue(Priority::cases(), $data['priority']) : Priority::Medium->value,
                ];

                $before = null;

                if ($idCode) {
                    $projectId = ImportIdCodec::decode(ImportIdCodec::PROJECT_PREFIX, $idCode);
                    $project = Project::withoutGlobalScopes()->findOrFail($projectId);
                    $before = [
                        'organization_id' => $project->organization_id,
                        'name' => $project->name,
                        'description' => $project->description,
                        'is_external' => $project->is_external,
                        'status' => $project->status->value,
                        'priority' => $project->priority->value,
                    ];
                    $project->update($attributes);
                    $kind = 'updated';
                    $action = 'project.updated';
                } else {
                    $project = Project::create($attributes);
                    $kind = 'created';
                    $action = 'project.created';
                }

                $staffIds = collect(explode(',', $data['staff_usernames'] ?? ''))
                    ->map(fn ($u) => trim($u))
                    ->filter()
                    ->map(fn ($username) => $this->resolveUserId($username, $resolution))
                    ->filter()
                    ->all();

                $staffSync = $project->staff()->sync($staffIds);
                $clientSync = $project->clients()->sync($clientUserId ? [$clientUserId] : []);
                $pivotsChanged = ! empty($staffSync['attached']) || ! empty($staffSync['detached'])
                    || ! empty($clientSync['attached']) || ! empty($clientSync['detached']);

                // Only the CLIENT pivot feeds the access profile, and only
                // when it actually moved. Flushing on every row would make
                // the next scoped query in the loop rebuild the importer's
                // own profile from scratch — a few hundred times over a
                // large import, mostly for syncs that changed nothing.
                // project_staff isn't in the profile at all.
                if (! empty($clientSync['attached']) || ! empty($clientSync['detached'])) {
                    AccessProfileCache::flushAll();
                }

                $diff = $attributes;
                if ($before !== null) {
                    $diff = collect($attributes)
                        ->filter(fn ($new, $key) => $before[$key] !== $new)
                        ->mapWithKeys(fn ($new, $key) => [$key => ['old' => $before[$key], 'new' => $new]])
                        ->all();

                    if (empty($diff) && ! $pivotsChanged) {
                        $kind = 'unchanged';
                    }
                }

                if ($kind !== 'unchanged') {
                    $this->writeAuditLog($importer, $batchUuid, $organizationId, $action, 'project', $project->id, $diff);
                }
                $summary->increment('Projects', $kind);

                $resolution->projectIdsByKey[$resolution->projectKey($companyName, $name)] = $project->id;
                $row->update(['entity_id' => $project->id]);
            }
        });
    }

    private function commitTasksAndChildren(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        DB::transaction(function () use ($batch, $importer, $batchUuid, $resolution, $summary) {
            $this->commitTasks($batch, $resolution, $summary);
            $this->commitSubtasks($batch, $resolution, $summary);
            $this->extendTaskDueDates($resolution, $summary);
            $this->commitTaskDocuments($batch, $importer, $batchUuid, $resolution, $summary);
            $this->commitTaskComments($batch, $importer, $resolution, $summary);
        });
    }

    private function commitTasks(ImportBatch $batch, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        $rows = $this->commitEligibleRows($batch, 'Tasks');
        /** @var array<int, array<string, int>> project id => title key => task id */
        $taskIdsByTitle = [];

        foreach ($rows as $row) {
            $data = $row->raw_data;
            $taskRef = (int) $data['task_ref'];
            $companyName = $data['company'];
            $projectName = $data['project_name'];

            $organizationId = $this->resolveOrganizationId($companyName, $resolution);
            $projectId = $this->resolveProjectId($companyName, $projectName, $resolution);
            $departmentId = $this->resolveDepartmentId($companyName, $data['department'], $resolution);

            $assigneeUsername = $data['assignee_username'] ?? null;
            $assigneeId = $assigneeUsername ? $this->resolveUserId($assigneeUsername, $resolution) : null;

            $attributes = [
                'organization_id' => $organizationId,
                'project_id' => $projectId,
                'department_id' => $departmentId,
                'assignee_id' => $assigneeId,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'priority' => $this->resolveEnumValue(Priority::cases(), $data['priority']),
                'status' => $this->resolveEnumValue(TaskStatus::cases(), $data['status']),
                'due_date' => $this->parseDate($data['due_date'] ?? null),
                'start_date' => $this->parseDate($data['start_date'] ?? null),
            ];

            // Import's Assignee column accepts ANY company member
            // regardless of role — broader than the in-app form's
            // project-staff-only restriction — so a resolved assignee not
            // already on the project is auto-attached, otherwise the
            // task would carry an assignee invisible to every other
            // staff-scoped UI surface (Kanban filters, etc.).
            if ($assigneeId) {
                $project = Project::withoutGlobalScopes()->find($projectId);
                $alreadyOnProject = $project->staff()->where('users.id', $assigneeId)->exists()
                    || $project->clients()->where('users.id', $assigneeId)->exists();
                if (! $alreadyOnProject) {
                    $project->staff()->syncWithoutDetaching([$assigneeId]);
                }
            }

            // SOL-0026: matched by ExistingTaskChildren::titleKey() in PHP,
            // exactly as the review does, not in SQL, where MySQL's collation
            // and SQLite's LOWER() would each match differently. Each
            // project's titles are loaded once; a task created earlier in
            // this loop joins its project's list (the validator already
            // refuses two rows with the same Project and Title in one file).
            $titleKey = ExistingTaskChildren::titleKey($data['title']);
            $taskIdsByTitle[$projectId] ??= ExistingTaskChildren::projectTaskIdsByTitle($projectId);
            $existingTaskId = $taskIdsByTitle[$projectId][$titleKey] ?? null;
            $existingTask = $existingTaskId ? Task::withoutGlobalScopes()->find($existingTaskId) : null;

            if ($existingTask) {
                $existingTask->update($attributes);
                $task = $existingTask;
                $kind = $existingTask->wasChanged() ? 'updated' : 'unchanged';
            } else {
                $task = Task::create($attributes);
                $kind = 'created';
                $taskIdsByTitle[$projectId][$titleKey] = $task->id;
            }

            $summary->increment('Tasks', $kind);
            $summary->recordTask($task->id, $kind);

            $resolution->taskIdsByRef[$taskRef] = $task->id;
            $row->update(['entity_id' => $task->id]);
        }
    }

    private function commitSubtasks(ImportBatch $batch, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        $rows = $this->commitEligibleRows($batch, 'Subtasks');
        // SOL-0026: what each task already has, checked again here (the
        // source of truth: the review may be stale, e.g. another batch
        // committed in between). One query for all the file's tasks.
        $existing = ExistingTaskChildren::subtasks($this->taskIdsFor($rows, $resolution));

        foreach ($rows as $row) {
            $data = $row->raw_data;
            $task = Task::withoutGlobalScopes()->find($resolution->taskIdsByRef[(int) $data['task_ref']]);
            $titleKey = ExistingTaskChildren::titleKey($data['title']);

            // Already on the task: not created again, its dates and
            // assignee untouched, so it can't move the task's due date.
            if ($existingId = $existing[$task->id][$titleKey] ?? null) {
                $summary->increment('Subtasks', 'skipped');
                $row->update(['entity_id' => $existingId]);

                continue;
            }

            if ($this->wasAlreadyOnTask($row)) {
                $summary->increment('Subtasks', 'skipped');

                continue;
            }

            $subtask = $task->subtasks()->create([
                'title' => $data['title'],
                'assignee_id' => ! empty($data['assignee_username'])
                    ? $this->resolveUserId($data['assignee_username'], $resolution)
                    : $task->assignee_id,
                'due_date' => $this->parseDate($data['due_date'] ?? null) ?? $task->due_date,
                'start_date' => $this->parseDate($data['start_date'] ?? null) ?? $task->start_date,
            ]);

            $existing[$task->id][$titleKey] = $subtask->id;
            $summary->increment('Subtasks', 'created');
            $row->update(['entity_id' => $subtask->id]);
        }
    }

    /**
     * SOL-0022: a task is never left due before one of its subtasks. In
     * the app the user confirms moving the date; an import can't ask, so
     * every task this file touched is moved out to its latest subtask's
     * due date (subtasks it already had included), as the review page
     * warned (ImportValidator). Saved through the model, so the audit log
     * records it, tagged with this batch.
     */
    private function extendTaskDueDates(ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        foreach (array_unique($resolution->taskIdsByRef) as $taskId) {
            $task = Task::withoutGlobalScopes()->find($taskId);
            // SOL-0026: a task the row left unchanged but whose due date
            // moves out here was changed after all.
            if ($task && TaskDueDateExtension::extend($task) !== null) {
                $summary->markTaskUpdated($task->id);
            }
        }
    }

    private function commitTaskDocuments(ImportBatch $batch, User $importer, string $batchUuid, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        $rows = $this->commitEligibleRows($batch, 'Task Documents');
        // SOL-0026: the links each task already has (see commitSubtasks()).
        $existing = ExistingTaskChildren::documents($this->taskIdsFor($rows, $resolution));

        foreach ($rows as $row) {
            $data = $row->raw_data;
            $task = Task::withoutGlobalScopes()->find($resolution->taskIdsByRef[(int) $data['task_ref']]);
            $linkKey = ExistingTaskChildren::linkKey($data['link']);

            if ($existingId = $existing[$task->id][$linkKey] ?? null) {
                $summary->increment('Task Documents', 'skipped');
                $row->update(['entity_id' => $existingId]);

                continue;
            }

            if ($this->wasAlreadyOnTask($row)) {
                $summary->increment('Task Documents', 'skipped');

                continue;
            }

            $document = Document::create([
                'organization_id' => $task->organization_id,
                'uploaded_by' => $importer->id,
                'name' => $data['name'],
                'link' => $data['link'],
                'access_level' => DocumentAccessLevel::Internal,
                // task #73 phase 2 origin-coverage fix.
                'origin_task_id' => $task->id,
            ]);
            $task->documents()->syncWithoutDetaching([$document->id]);

            $this->writeAuditLog($importer, $batchUuid, $task->organization_id, 'document.created', 'document', $document->id, [
                'name' => $data['name'],
                'link' => $data['link'],
                'access_level' => DocumentAccessLevel::Internal->value,
            ]);

            $existing[$task->id][$linkKey] = $document->id;
            $summary->increment('Task Documents', 'created');
            $row->update(['entity_id' => $document->id]);
        }
    }

    private function commitTaskComments(ImportBatch $batch, User $importer, ImportCommitResolution $resolution, ImportCommitSummary $summary): void
    {
        $rows = $this->commitEligibleRows($batch, 'Task Comments');
        // SOL-0026: the comments each task already has with one of this
        // file's bodies (see commitSubtasks()). Only comments that existed
        // before this commit count: the same comment twice in one file is
        // allowed and both are created.
        $existing = ExistingTaskChildren::comments(
            $this->taskIdsFor($rows, $resolution),
            $rows->pluck('raw_data.body')->filter()->values()->all(),
        );

        foreach ($rows as $row) {
            $data = $row->raw_data;
            $task = Task::withoutGlobalScopes()->find($resolution->taskIdsByRef[(int) $data['task_ref']]);

            if ($existingId = $existing[$task->id][ExistingTaskChildren::bodyKey($data['body'])] ?? null) {
                $summary->increment('Task Comments', 'skipped');
                $row->update(['entity_id' => $existingId]);

                continue;
            }

            if ($this->wasAlreadyOnTask($row)) {
                $summary->increment('Task Comments', 'skipped');

                continue;
            }

            $comment = $task->comments()->create([
                'user_id' => $importer->id,
                'body' => $data['body'],
            ]);

            $summary->increment('Task Comments', 'created');
            $row->update(['entity_id' => $comment->id]);
        }
    }

    // -- shared helpers --------------------------------------------------

    /**
     * SOL-0026: a child row the review showed as already on its task
     * (no_change) that no longer is: removed in the app before Import was
     * clicked. It isn't created again: whoever removed it likely meant to,
     * and the review skipped its date checks (they don't apply to a row
     * that's skipped), so creating it now would add values nobody checked.
     */
    private function wasAlreadyOnTask(ImportRow $row): bool
    {
        return $row->resolved_action === ImportRowAction::NoChange;
    }

    /**
     * SOL-0026: the tasks a child sheet's rows belong to (by Task Ref).
     *
     * @param  Collection<int, ImportRow>  $rows
     * @return list<int>
     */
    private function taskIdsFor(Collection $rows, ImportCommitResolution $resolution): array
    {
        return $rows
            ->map(fn (ImportRow $row) => $resolution->taskIdsByRef[(int) $row->raw_data['task_ref']] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, ImportRow>
     */
    private function commitEligibleRows(ImportBatch $batch, string $sheetName): Collection
    {
        return $batch->importRows()
            ->where('sheet_name', $sheetName)
            ->where('validation_status', '!=', 'error')
            // A Subtask/Task Document/Task Comment can be 'blocked' with a
            // 'valid' status — its own fields are fine, but its parent Task
            // failed, so it still can't commit (there's no task to attach
            // it to). Filtering on status alone would let it through.
            ->where('resolved_action', '!=', 'blocked')
            ->orderBy('row_number')
            ->get();
    }

    private function resolveOrganizationId(string $companyName, ImportCommitResolution $resolution): int
    {
        $key = $resolution->normalize($companyName);

        return $this->resolveId(
            $resolution->organizationIdsByName[$key] ?? null,
            "org:{$key}",
            $resolution,
            fn () => Organization::where('name', $companyName)->value('id'),
        );
    }

    private function resolveDepartmentId(string $companyName, string $departmentName, ImportCommitResolution $resolution): int
    {
        $key = $resolution->departmentKey($companyName, $departmentName);

        return $this->resolveId(
            $resolution->departmentIdsByKey[$key] ?? null,
            "dept:{$key}",
            $resolution,
            fn () => Department::withoutGlobalScopes()
                ->whereHas('organization', fn ($query) => $query->where('name', $companyName))
                ->where('name', $departmentName)
                ->value('id'),
        );
    }

    private function resolveProjectId(string $companyName, string $projectName, ImportCommitResolution $resolution): int
    {
        $key = $resolution->projectKey($companyName, $projectName);

        return $this->resolveId(
            $resolution->projectIdsByKey[$key] ?? null,
            "project:{$key}",
            $resolution,
            fn () => Project::withoutGlobalScopes()
                ->whereHas('organization', fn ($query) => $query->where('name', $companyName))
                ->where('name', $projectName)
                ->value('id'),
        );
    }

    private function resolveUserId(string $username, ImportCommitResolution $resolution): ?int
    {
        $key = $resolution->normalize($username);

        return $this->resolveId(
            $resolution->userIdsByUsername[$username] ?? null,
            "user:{$key}",
            $resolution,
            fn () => User::where('username', $username)->value('id'),
        );
    }

    /**
     * Shared by all four resolve*Id() methods above: return the id already
     * known from this commit (something written moments earlier in the
     * SAME commit), or fall back to a DB lookup — memoized per cache key
     * so a name referenced many times across a large file only triggers
     * one fallback query.
     */
    private function resolveId(?int $mapped, string $cacheKey, ImportCommitResolution $resolution, \Closure $fallbackQuery): ?int
    {
        if ($mapped !== null) {
            return $mapped;
        }

        if (! array_key_exists($cacheKey, $resolution->fallbackIdCache)) {
            $resolution->fallbackIdCache[$cacheKey] = $fallbackQuery();
        }

        return $resolution->fallbackIdCache[$cacheKey];
    }

    /**
     * @param  array<int, \BackedEnum&object{label(): string}>  $cases
     */
    private function resolveEnumValue(array $cases, string $label): string
    {
        return ImportFieldResolver::resolveEnumValue($cases, $label);
    }

    private function parseDate(?string $value): ?string
    {
        return ImportFieldResolver::parseDate($value);
    }

    private function writeAuditLog(User $importer, string $batchUuid, int $organizationId, string $action, string $entityType, int $entityId, array $changes): void
    {
        AuditLog::create([
            'organization_id' => $organizationId,
            'user_id' => $importer->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'import_batch_id' => $batchUuid,
            'changes' => array_merge($changes, ['source' => 'import']),
        ]);
    }
}
