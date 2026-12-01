<?php

namespace App\Models;

use App\Enums\Priority;
use App\Enums\TaskStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Observers\TaskObserver;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Fillable(['organization_id', 'project_id', 'department_id', 'assignee_id', 'title', 'description', 'priority', 'status', 'due_date', 'start_date'])]
#[ObservedBy(TaskObserver::class)]
class Task extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'start_date' => 'date',
            // Not fillable: only TaskObserver::saving() and the
            // tasks:backfill-completed-at command set it.
            'completed_at' => 'datetime',
            'priority' => Priority::class,
            'status' => TaskStatus::class,
            'task_number' => 'integer',
        ];
    }

    /**
     * task #118: the task's code, e.g. BGS-0012: its company's 3-letter
     * code and its number within that company (TaskObserver::creating()).
     * Null only for a task with no company or number, which the database
     * doesn't allow.
     */
    protected function code(): Attribute
    {
        return Attribute::get(fn () => self::formatCode($this->organization?->code, $this->task_number));
    }

    /**
     * task #118 phase 3: the title as it's shown in plain text, code first
     * ("BGS-0012 Fix invoice PDF layout"), or the title alone without a
     * code: browser tab titles, title="" tooltips, JSON for scripts. The
     * HTML places use <x-task-code> before the title instead. Never
     * stored: tasks.title stays the title only.
     *
     * Wherever tasks are listed, give them their company first —
     * Task::useOrganization() when the page already has it, else eager-load
     * 'organization:id,code' — or each task loads its company separately.
     */
    protected function displayTitle(): Attribute
    {
        return Attribute::get(fn () => $this->code === null ? $this->title : $this->code.' '.$this->title);
    }

    /**
     * task #118 phase 3: gives every task in $tasks the company the page
     * already has, so their codes cost no query at all. For pages that
     * list one company's tasks (Kanban, the Tasks list, Dashboard,
     * Calendar, a project's drilldown); elsewhere eager-load
     * 'organization:id,code'. Every task must belong to $organization.
     *
     * @template T of iterable<Task>
     *
     * @param  T  $tasks
     * @return T
     */
    public static function useOrganization(iterable $tasks, Organization $organization): iterable
    {
        foreach ($tasks as $task) {
            $task->setRelation('organization', $organization);
        }

        return $tasks;
    }

    /**
     * The one place the task code's format lives: the company code, a
     * hyphen, and the number padded to four digits. Never truncated —
     * 10000 is SLV-10000.
     */
    public static function formatCode(?string $organizationCode, ?int $taskNumber): ?string
    {
        if ($organizationCode === null || $taskNumber === null) {
            return null;
        }

        return sprintf('%s-%04d', $organizationCode, $taskNumber);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * withoutGlobalScope('active'): a task's department relation must
     * resolve regardless of whether that department is CURRENTLY active —
     * Department::HidesInactiveFromNonAdmins (meant for LISTS/dropdowns a
     * non-admin picks a department from) would otherwise make this
     * relation silently resolve to null for a non-admin the moment the
     * department is deactivated, even though the foreign key is still
     * perfectly valid and the task itself can still be legitimately
     * visible (e.g. via scopeVisibleTo()'s own assignee-anywhere bypass).
     * Every view that renders $task->department->badgeText()/name
     * (Dashboard, Task List, the Projects page's drilldown) would then
     * fatal-error on a null relation instead of just showing a task whose
     * department happens to be deactivated — a real, previously-latent
     * crash, not merely a display nicety.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withoutGlobalScope('active');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Subtask::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function documents(): BelongsToMany
    {
        // withTimestamps(): see Document::tasks()'s own docblock.
        return $this->belongsToMany(Document::class, 'task_documents')->withTimestamps();
    }

    /**
     * task #73 phase 4: folders attached whole, alongside individual files
     * (documents() above) — task_folder_links, not task_documents.
     * withPivot('linked_by') exposes who linked it via $folder->pivot;
     * TaskDocumentLinker::attachFolder() is what actually writes it, this
     * is just the read side.
     */
    public function folders(): BelongsToMany
    {
        return $this->belongsToMany(DocumentFolder::class, 'task_folder_links', 'task_id', 'folder_id')
            ->withPivot('linked_by')
            ->withTimestamps();
    }

    /**
     * Which tasks in $organizationId are visible to $user. Global roles and
     * management see everything; a client sees only their attached
     * projects' tasks; everyone else (staff) is department-gated via
     * access_permissions, with an assignee-anywhere bypass — a task (or one
     * of its subtasks) assigned to them is visible even outside their
     * granted departments, since being the assignee is its own access
     * path, independent of department scope. This is the single source of
     * truth for task visibility — the Task List, Dashboard, Kanban, and
     * Calendar pages, plus the Projects page's own count/drilldown, all
     * filter through this scope rather than re-deriving it.
     *
     * task #73 (visibility consolidation): now mirrors TaskPolicy::view()
     * in the two ways it used to disagree — the view_tasks permission gate
     * up front (a user with that permission revoked for this org sees no
     * tasks at all, not just a department-filtered subset), and excluding
     * a deactivated department from the department-access branch (a
     * staff member's access_permissions row can still say "allowed" for a
     * department an owner has since deactivated; that grant no longer
     * counts, same as hasDepartmentAccess() already enforces for the
     * single-task check). See TaskViewableIdsParityTest for the batched
     * equivalent's own, already-correct version of this same logic.
     */
    public function scopeVisibleTo(Builder $query, User $user, int $organizationId): Builder
    {
        $query->where('organization_id', $organizationId);

        if (! $user->hasPermission('view_tasks', $organizationId)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin() || $user->isOwner() || $user->isManagementInOrg($organizationId)) {
            return $query;
        }

        if ($user->isClientInOrg($organizationId)) {
            $clientProjectIds = $user->projectsAsClient()->where('organization_id', $organizationId)->pluck('projects.id');

            return $query->whereIn('project_id', $clientProjectIds);
        }

        // Active-department access only — mirrors hasDepartmentAccess()'s
        // own is_active filter, unlike the bare allowedDepartmentIds()
        // this used to call, which never excluded a deactivated department.
        $allowedDepartmentIds = $user->accessPermissions()
            ->where('organization_id', $organizationId)
            ->where('allowed', true)
            ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_active', true))
            ->pluck('department_id');

        return $query->where(function ($q) use ($allowedDepartmentIds, $user) {
            $q->whereIn('department_id', $allowedDepartmentIds)
                ->orWhere('assignee_id', $user->id)
                ->orWhereHas('subtasks', fn ($sq) => $sq->where('assignee_id', $user->id));
        });
    }

    /**
     * Orders by an enum-backed column (priority, status) in the enum's
     * DECLARED case order — High, Medium, Low; Pending … Completed — not
     * alphabetically. Shared by the Tasks list sort (task #72 phase 4) and
     * the Kanban column order (phase 5).
     *
     * On MySQL the columns are ENUMs declared from the enum's own values()
     * in case order, so the bare column already sorts that way and an index
     * on it stays usable (don't wrap it in FIELD()/CASE there). On SQLite
     * they are plain strings, so a CASE built from the enum cases stands in.
     *
     * @param  class-string<\BackedEnum>  $enum
     */
    public function scopeOrderByEnum(Builder $query, string $column, string $enum, string $direction = 'asc'): Builder
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';

        if ($query->getConnection()->getDriverName() !== 'sqlite') {
            return $query->orderBy('tasks.'.$column, $direction);
        }

        $cases = $enum::cases();
        $whens = implode(' ', array_map(fn ($rank) => 'WHEN ? THEN '.$rank, array_keys($cases)));

        return $query->orderByRaw(
            "CASE tasks.{$column} {$whens} END {$direction}",
            array_map(fn ($case) => $case->value, $cases),
        );
    }

    /**
     * task #72 phase 10: this task's place in its Kanban column as a string
     * that sorts (as plain text, ascending) exactly like the column's SQL
     * order in KanbanController::columnPage(), so the board can place a
     * changed card among the cards it already has.
     *
     *  - Open columns: priority rank (High 0, Medium 1, Low 2), then due
     *    date with no date last ("0Y-m-d" before "1"), then id.
     *  - Completed: completed_at DESC with no date last, then id DESC —
     *    both counted down from 9999999999 so ascending text reads newest
     *    first.
     *
     * Ids and times are zero-padded to 10 digits so text order is numeric
     * order. The id ends every key, so no two cards share one.
     */
    public function kanbanSortKey(): string
    {
        $pad = fn (int $number) => str_pad((string) $number, 10, '0', STR_PAD_LEFT);

        if ($this->status === TaskStatus::Completed) {
            $completed = $this->completed_at ? '0'.$pad(9999999999 - $this->completed_at->getTimestamp()) : '1';

            return $completed.'|'.$pad(9999999999 - $this->id);
        }

        $rank = array_search($this->priority, Priority::cases(), true);
        $due = $this->due_date ? '0'.$this->due_date->format('Y-m-d') : '1';

        return $rank.'|'.$due.'|'.$pad($this->id);
    }

    /**
     * Soonest due first, no due date last, then title (case-insensitive),
     * then id. The Tasks list's due date sort (its default) and the
     * Dashboard sections both use this, so a section and the list it links
     * to read the same way (task #72 phase 8). With 'desc', no due date
     * still goes last and the title/id tie-break stays ascending.
     *
     * MySQL's columns are utf8mb4_unicode_ci, already case-insensitive;
     * SQLite needs COLLATE NOCASE.
     */
    public function scopeOrderByDueSoonest(Builder $query, string $direction = 'asc'): Builder
    {
        $title = $query->getConnection()->getDriverName() === 'sqlite' ? 'tasks.title COLLATE NOCASE' : 'tasks.title';

        return $query->orderByRaw('tasks.due_date IS NULL')
            ->orderBy('tasks.due_date', $direction)
            ->orderByRaw($title.' asc')
            ->orderBy('tasks.id');
    }

    /**
     * task #72 phase 7: the completed-tasks window. The working pages
     * (Kanban, Tasks list, Dashboard, Projects) hide tasks completed
     * before the company's window start (Organization::completedWindowStart())
     * unless asked to show all. A display rule only — it removes tasks
     * from a page, never adds one, so it always sits on top of
     * scopeVisibleTo(), never in place of it.
     *
     * "Recent" means: not Completed, or Completed at or after $since. A
     * Completed task with no completed_at counts as recent, so nothing is
     * hidden without a date (phase 6's backfill should leave none).
     *
     * Both scopes share completedWithinCondition(), so the rule lives in
     * one place. EXPLAIN on the 2,000-task perf data: the IS NULL OR >=
     * form still reads a range of tasks_org_status_completed_at_index.
     */
    public function scopeOpenOrCompletedWithin(Builder $query, DateTimeInterface $since): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('tasks.status', '!=', TaskStatus::Completed->value)
            ->orWhere(fn (Builder $completed) => $this->completedWithinCondition($completed, $since)));
    }

    /**
     * Completed tasks inside the window (the Kanban Completed column and
     * its header count; the "N older" count is all completed minus this).
     */
    public function scopeCompletedWithin(Builder $query, DateTimeInterface $since): Builder
    {
        return $query->where(fn (Builder $q) => $this->completedWithinCondition($q, $since));
    }

    private function completedWithinCondition(Builder $query, DateTimeInterface $since): Builder
    {
        return $query->where('tasks.status', TaskStatus::Completed->value)
            ->where(fn (Builder $q) => $q->whereNull('tasks.completed_at')->orWhere('tasks.completed_at', '>=', $since));
    }

    /**
     * task #73 phase 2: batched TaskPolicy::view(), for a viewer checking
     * many tasks at once (the Documents page's origin column, the edit/
     * delete dialogs' linked-task lists) without one Gate::allows() query
     * set per task. Mirrors TaskPolicy::view() branch-for-branch — see
     * TaskViewableIdsParityTest, which asserts the two never disagree
     * across a matrix of roles/states — so a caller can use whichever is
     * more convenient without risking a different answer.
     *
     * Deliberately NOT built on scopeVisibleTo(): at the time this was
     * written, that scope disagreed with TaskPolicy::view() in two ways
     * (no hasPermission('view_tasks') gate, and allowedDepartmentIds()
     * didn't filter out a deactivated department) — a decision to leave
     * alone that phase, not something this helper should inherit. Both
     * gaps were later fixed directly in scopeVisibleTo() itself (task #73,
     * visibility consolidation), so the two no longer disagree — this
     * method just wasn't refactored to depend on that scope after the
     * fact, since it already independently agreed with TaskPolicy::view()
     * and had its own passing parity test.
     *
     * One query per branch per organization represented in $taskIds, not
     * one per task — grouping by organization_id first is what makes that
     * possible, since hasPermission()/isManagementInOrg()/isClientInOrg()
     * are all themselves org-scoped checks.
     *
     * @param  array<int, int>  $taskIds
     * @return Collection<int, int> the subset of $taskIds this user can view
     */
    public static function viewableIdsFor(User $user, array $taskIds): Collection
    {
        $taskIds = array_values(array_unique($taskIds));

        if (empty($taskIds)) {
            return collect();
        }

        $tasks = static::query()->whereIn('id', $taskIds)
            ->get(['id', 'organization_id', 'department_id', 'assignee_id', 'project_id']);

        $viewableIds = collect();

        foreach ($tasks->groupBy('organization_id') as $organizationId => $orgTasks) {
            $organizationId = (int) $organizationId;

            if (! $user->hasPermission('view_tasks', $organizationId)) {
                continue;
            }

            if ($user->isSuperAdmin() || $user->isOwner() || $user->isManagementInOrg($organizationId)) {
                $viewableIds->push(...$orgTasks->pluck('id'));

                continue;
            }

            // Active-department access — one query for every department
            // this batch of tasks touches in this org, mirroring
            // User::hasDepartmentAccess()'s own is_active filter exactly.
            $allowedDepartmentIds = $user->accessPermissions()
                ->where('organization_id', $organizationId)
                ->where('allowed', true)
                ->whereHas('department', fn ($query) => $query->where('is_active', true))
                ->pluck('department_id');

            // Client-of-project — one query, only if this user actually
            // holds the Client role in this org at all.
            $clientProjectIds = $user->isClientInOrg($organizationId)
                ? $user->projectsAsClient()->where('organization_id', $organizationId)->pluck('projects.id')
                : collect();

            // Subtask-assignee — one grouped query for every task in this
            // org, not one per task.
            $subtaskAssigneeTaskIds = Subtask::whereIn('task_id', $orgTasks->pluck('id'))
                ->where('assignee_id', $user->id)
                ->pluck('task_id');

            foreach ($orgTasks as $task) {
                if ($allowedDepartmentIds->contains($task->department_id)
                    || $task->assignee_id === $user->id
                    || $subtaskAssigneeTaskIds->contains($task->id)
                    || $clientProjectIds->contains($task->project_id)) {
                    $viewableIds->push($task->id);
                }
            }
        }

        return $viewableIds->values();
    }

    /**
     * task #70 (unified eligibility): the ONE definition of "who's
     * eligible for this task" — the Assignee dropdown (task and subtask),
     * the @mention autocomplete's base set (see viewableUsers() below),
     * and ValidatesTaskAssignment::isAssignableStaffForProject() (the
     * actual server-side acceptance check) all delegate to this single
     * method now, replacing what used to be two independently-evolving
     * rules (BuildsAssigneeOptions::staffOptionsByProject()'s pure
     * project-membership check, and this same method's own former
     * department-access-alone check) that disagreed in both directions.
     *
     * A user is eligible if ANY of:
     *   1. super_admin or owner (global roles) — always.
     *   2. management in $project's organization — always, no department
     *      restriction (an explicit exception, not an oversight — matches
     *      how management already works everywhere else in this app).
     *   3. this project's client.
     *   4. staff holding BOTH project_staff membership on $project AND
     *      active department access (mirrors hasDepartmentAccess()'s own
     *      is_active check) to $departmentId — neither alone is enough
     *      under this rule, unlike either of the two rules it replaces.
     *
     * Deliberately does NOT gate on hasPermission('view_tasks', ...) the
     * way the old viewableUsers() did — that's specific to the reverse
     * "can this person view the task" lookup (see viewableUsers()'s own
     * docblock for why it re-applies that gate itself), not a concept
     * "who can be assigned" needs.
     *
     * Takes the already-loaded Project (code-review follow-up), not a
     * bare project id — every real caller already has it in hand
     * (ValidatesTaskAssignment, viewableUsers() via $this->project), so
     * this no longer re-fetches it with its own Project::find() query.
     * See eligibleAssigneesForPairs() below for the batched version used
     * to build dropdown OPTIONS across many (project, department)
     * combinations at once, which avoids calling this once per
     * combination for the same reason.
     *
     * @return Collection<int, User>
     */
    public static function eligibleAssigneesFor(Project $project, int $departmentId): Collection
    {
        $organizationId = $project->organization_id;

        $candidateIds = collect();

        // 1. Global roles.
        $candidateIds->push(...User::withGlobalRole()->pluck('id'));

        // 2. Management in this org — no department restriction.
        $candidateIds->push(...User::whereHas(
            'orgMemberships',
            fn ($query) => $query->where('organization_id', $organizationId)
                ->whereHas('role', fn ($roleQuery) => $roleQuery->where('slug', Role::MANAGEMENT))
        )->pluck('id'));

        // 3. The project's client(s).
        $candidateIds->push(...$project->clients()->pluck('users.id'));

        // 4. Staff holding BOTH project_staff membership AND active
        // department access — the intersection, not the union.
        $projectStaffIds = DB::table('project_staff')->where('project_id', $project->id)->pluck('user_id');
        $activeDepartmentAccessIds = AccessPermission::where('organization_id', $organizationId)
            ->where('department_id', $departmentId)
            ->where('allowed', true)
            ->whereHas('department', fn ($query) => $query->where('is_active', true))
            ->pluck('user_id');
        $candidateIds->push(...$projectStaffIds->intersect($activeDepartmentAccessIds));

        $candidateIds = $candidateIds->map(fn ($id) => (int) $id)->unique()->values();

        if ($candidateIds->isEmpty()) {
            return collect();
        }

        return User::whereIn('id', $candidateIds)->orderBy('name')->get();
    }

    /**
     * task #70 (code-review follow-up): batched eligibleAssigneesFor(),
     * for building assignee-dropdown OPTIONS across many (project,
     * department) combinations at once (the Add/Edit Task page's own
     * department cascade, Kanban, the Task List drilldown) — without the
     * N+1 that calling eligibleAssigneesFor() once per combination causes
     * (multiple queries each, even though most of what it computes —
     * global roles, management-per-organization — is identical across
     * every pair that shares an organization). Batches the SAME four rule
     * branches in one pass instead: global roles are looked up once
     * total; management, project_staff, and department access are each
     * looked up once per distinct organization/project/department rather
     * than once per pair.
     *
     * See TaskEligibleAssigneesPairsParityTest, which asserts this never
     * disagrees with calling eligibleAssigneesFor() once per pair — so a
     * caller can use whichever is more convenient without risking a
     * different answer, the same guarantee viewableIdsFor() gives against
     * Gate::allows('view', ...).
     *
     * @param  Collection<int, array{project: Project, departmentId: int}>  $pairs
     * @return array<int, array<int, Collection<int, User>>> keyed by project id, then department id
     */
    public static function eligibleAssigneesForPairs(Collection $pairs): array
    {
        $uniquePairs = $pairs->unique(fn (array $pair) => $pair['project']->id.':'.$pair['departmentId'])->values();

        if ($uniquePairs->isEmpty()) {
            return [];
        }

        $organizationIds = $uniquePairs->map(fn (array $pair) => $pair['project']->organization_id)->unique()->values();
        $projectIds = $uniquePairs->map(fn (array $pair) => $pair['project']->id)->unique()->values();
        $departmentIds = $uniquePairs->map(fn (array $pair) => $pair['departmentId'])->unique()->values();

        // 1. Global roles — the same candidate set for every pair, so
        // looked up exactly once regardless of how many pairs there are.
        $globalRoleUserIds = User::withGlobalRole()->pluck('id')->map(fn ($id) => (int) $id);

        // 2. Management, grouped by organization — one query for every
        // organization these pairs touch, not one per pair.
        $managementIdsByOrg = DB::table('org_members')
            ->join('roles', 'roles.id', '=', 'org_members.role_id')
            ->where('roles.slug', Role::MANAGEMENT)
            ->whereIn('org_members.organization_id', $organizationIds)
            ->get(['org_members.organization_id', 'org_members.user_id'])
            ->groupBy('organization_id')
            ->map(fn ($rows) => $rows->pluck('user_id'));

        // 3. Project clients, grouped by project.
        $clientIdsByProject = DB::table('project_clients')
            ->whereIn('project_id', $projectIds)
            ->get(['project_id', 'user_id'])
            ->groupBy('project_id')
            ->map(fn ($rows) => $rows->pluck('user_id'));

        // 4a. project_staff, grouped by project.
        $staffIdsByProject = DB::table('project_staff')
            ->whereIn('project_id', $projectIds)
            ->get(['project_id', 'user_id'])
            ->groupBy('project_id')
            ->map(fn ($rows) => $rows->pluck('user_id'));

        // 4b. Active department access, grouped by organization+department
        // (department ids alone aren't unique across organizations).
        $activeAccessIdsByOrgDepartment = AccessPermission::whereIn('organization_id', $organizationIds)
            ->whereIn('department_id', $departmentIds)
            ->where('allowed', true)
            ->whereHas('department', fn ($query) => $query->where('is_active', true))
            ->get(['organization_id', 'department_id', 'user_id'])
            ->groupBy(fn ($row) => $row->organization_id.':'.$row->department_id)
            ->map(fn ($rows) => $rows->pluck('user_id'));

        $candidateIdsByPair = [];
        $allCandidateIds = collect();

        foreach ($uniquePairs as $pair) {
            $project = $pair['project'];
            $departmentId = $pair['departmentId'];
            $organizationId = $project->organization_id;

            $staffEligibleIds = ($staffIdsByProject->get($project->id) ?? collect())
                ->intersect($activeAccessIdsByOrgDepartment->get($organizationId.':'.$departmentId) ?? collect());

            $candidateIds = $globalRoleUserIds
                ->merge($managementIdsByOrg->get($organizationId) ?? collect())
                ->merge($clientIdsByProject->get($project->id) ?? collect())
                ->merge($staffEligibleIds)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $candidateIdsByPair[$project->id][$departmentId] = $candidateIds;
            $allCandidateIds = $allCandidateIds->merge($candidateIds);
        }

        // One final query for every user across every pair, not one per
        // pair — the same batching principle as everything above.
        $usersById = User::whereIn('id', $allCandidateIds->unique()->values())->orderBy('name')->get()->keyBy('id');

        $result = [];
        foreach ($candidateIdsByPair as $projectId => $byDepartment) {
            foreach ($byDepartment as $departmentId => $ids) {
                $result[$projectId][$departmentId] = $ids
                    ->map(fn ($id) => $usersById->get($id))
                    ->filter()
                    ->values();
            }
        }

        return $result;
    }

    /**
     * Every user who would actually pass TaskPolicy::view() for THIS task
     * — the reverse direction of that check (given a task, who can see
     * it, rather than given a user, can they see this task). Not scoped
     * to mentions specifically: any UI needing "who can actually open
     * this task" should reuse this.
     *
     * task #70 (unified eligibility): built on eligibleAssigneesFor()
     * (the same shared rule the Assignee dropdown now uses) — but NOT a
     * pure passthrough. TaskPolicy::view() has two branches assignment
     * eligibility deliberately doesn't need: the task's own current
     * assignee and its subtask assignees can always view/be mentioned
     * about their own task regardless of department access, matching
     * view()'s own unconditional assignee bypass. Dropping this would be
     * a real regression — someone already assigned to a task could stop
     * being mentionable the moment their department access changes, even
     * though they can obviously still open the task they're assigned to
     * (see the "handle already-assigned users who no longer qualify"
     * requirement this whole change is built around). The final
     * hasPermission('view_tasks', ...) filter is likewise specific to
     * this reverse-lookup, mirroring view()'s own first gate — assignment
     * eligibility itself has no such gate.
     *
     * One accepted consequence of sharing eligibleAssigneesFor() as the
     * base: a staff member with department access to this task's
     * department but NOT attached to its project via project_staff is no
     * longer mention-eligible either (the old department-access-alone
     * check here allowed it). This is narrower than before for that one
     * case — the intended result of genuinely unifying the two rules, not
     * an oversight; TaskPolicy::view() itself is unchanged, so that same
     * person can still open the task, just isn't offered as a mention
     * target for it.
     *
     * @return Collection<int, User>
     */
    public function viewableUsers(): Collection
    {
        $candidateIds = static::eligibleAssigneesFor($this->project, $this->department_id)
            ->pluck('id');

        if ($this->assignee_id !== null) {
            $candidateIds->push($this->assignee_id);
        }

        $candidateIds = $candidateIds
            ->merge($this->subtasks()->whereNotNull('assignee_id')->pluck('assignee_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($candidateIds->isEmpty()) {
            return collect();
        }

        // The one gate every branch above still needs, applied via the
        // real method rather than re-derived here — see docblock.
        return User::whereIn('id', $candidateIds)
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('view_tasks', $this->organization_id))
            ->values();
    }

    /**
     * SOL-0030: the people "involved" in this task, which is what a
     * personal status, priority or comment notification rule is limited
     * to: its assignee, the assignees of its subtasks, the authors of its
     * comments, and anyone mentioned in them. Worked out once per event
     * (AuditEventNotifier), not once per recipient. Says nothing about
     * whether they may still see the task; that's checked separately.
     *
     * @return list<int>
     */
    public function involvedUserIds(): array
    {
        $commentIds = $this->comments()->select('id');

        return collect([$this->assignee_id])
            ->merge($this->subtasks()->whereNotNull('assignee_id')->pluck('assignee_id'))
            ->merge($this->comments()->pluck('user_id'))
            ->merge(DB::table('comment_mentions')->whereIn('comment_id', $commentIds)->pluck('user_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
