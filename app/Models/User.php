<?php

namespace App\Models;

use App\Enums\BoardAccessDeniedReason;
use App\Support\Access\AccessProfile;
use App\Support\Access\AccessProfileCache;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

#[Fillable(['username', 'name', 'employee_id', 'email', 'phone', 'password', 'must_change_password', 'is_active', 'auth_provider', 'provider_id', 'tasks_per_page', 'kanban_open_lanes'])]
#[Hidden(['password'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'tasks_per_page' => 'integer',
            // SOL-0025 phase 2: {"<organization_id>": [<project_id>, ...]}.
            'kanban_open_lanes' => 'array',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles');
    }

    public function orgMemberships(): HasMany
    {
        return $this->hasMany(OrgMember::class);
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'org_members')
            ->withPivot('role_id')
            ->withTimestamps();
    }

    public function assignedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'assignee_id');
    }

    public function accessPermissions(): HasMany
    {
        return $this->hasMany(AccessPermission::class);
    }

    public function projectsAsStaff(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_staff');
    }

    public function projectsAsClient(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_clients');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function uploadedDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'uploaded_by');
    }

    public function notificationSettings(): HasMany
    {
        return $this->hasMany(NotificationSetting::class, 'owner_id');
    }

    /**
     * First letter of the first and last words of the name ("Olivia Larsen"
     * -> "OL"), per the UIX spec's avatar examples. A single-word name
     * falls back to just its first letter rather than repeating it, since
     * the spec gives no guidance for that case.
     */
    public function initials(): string
    {
        $words = preg_split('/\s+/', trim($this->name)) ?: [];
        $words = array_values(array_filter($words, fn ($word) => $word !== ''));

        if (count($words) === 0) {
            return '';
        }

        if (count($words) === 1) {
            return mb_strtoupper(mb_substr($words[0], 0, 1));
        }

        return mb_strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[count($words) - 1], 0, 1));
    }

    /**
     * Deterministic hash-based avatar colour (id % 8) into the UIX spec's
     * 8-pair palette, rather than a colour hardcoded per person, so any
     * user gets a stable, spec-matching avatar colour automatically.
     *
     * @return array{0: string, 1: string} [background, text]
     */
    private function avatarPalette(): array
    {
        $palette = [
            ['#9FE1CB', '#085041'],
            ['#CECBF6', '#3C3489'],
            ['#F5C4B3', '#712B13'],
            ['#B5D4F4', '#0C447C'],
            ['#FAC775', '#633806'],
            ['#E1F5EE', '#0F6E56'],
            ['#FDE8F0', '#8B1A4A'],
            ['#FDEAEA', '#A32D2D'],
        ];

        return $palette[$this->id % 8];
    }

    public function avatarBackground(): string
    {
        return $this->avatarPalette()[0];
    }

    public function avatarText(): string
    {
        return $this->avatarPalette()[1];
    }

    /**
     * This request's cached answer-set for every role, permission,
     * membership and department-access question below (task #72 phase 1).
     * Keyed by user id in AccessProfileCache, so two User objects for the
     * same person — auth()->user() and $task->assignee, say — share one
     * profile rather than each loading their own.
     */
    private function accessProfile(): AccessProfile
    {
        return app(AccessProfileCache::class)->for($this);
    }

    /**
     * Whether the SIGNED-IN user is allowed to be told about things in
     * $organizationId at all (task #72 phase 1).
     *
     * This reproduces, at answer time, what AccessPermission's and
     * Project's BelongsToOrganization global scopes used to do to the
     * queries hasDepartmentAccess(), allowedDepartmentIds(),
     * allowedActiveDepartmentIds() and isClientOnProject() ran before this
     * phase: for a viewer without a global role those scopes restricted
     * every row to the viewer's own visibleOrganizationIds(), which
     * notably excludes a DEACTIVATED company. So a staff member's grant in
     * a company that has since been switched off doesn't count, and
     * neither does a grant in a company the person asking can't see.
     *
     * It lives here rather than in AccessProfile on purpose: the profile
     * is cached per subject and shared across every User object for that
     * person, so anything that varies with who is logged in has to be
     * applied outside it. The three helpers below are already scoped to a
     * single company by their argument, which reduces the whole filter to
     * this one membership test.
     *
     * Returns true when no filter applied before either — nobody signed in
     * (the scopes return early) or a viewer holding a global role.
     */
    private function viewerCanSeeOrganization(int $organizationId): bool
    {
        if (! Auth::check()) {
            return true;
        }

        $viewer = Auth::user();

        if ($viewer->hasGlobalRole()) {
            return true;
        }

        return in_array($organizationId, $viewer->visibleOrganizationIds(), true);
    }

    /** Answered from this request's access profile (task #72 phase 1). */
    public function isSuperAdmin(): bool
    {
        if (! AccessProfileCache::enabled()) {
            return $this->roles()->where('slug', Role::SUPER_ADMIN)->exists();
        }

        return $this->accessProfile()->isSuperAdmin();
    }

    /** Answered from this request's access profile (task #72 phase 1). */
    public function isOwner(): bool
    {
        if (! AccessProfileCache::enabled()) {
            return $this->roles()->where('slug', Role::OWNER)->exists();
        }

        return $this->accessProfile()->isOwner();
    }

    /**
     * True if this user holds super_admin and/or owner — the two global
     * roles that bypass organization scoping entirely. Company-level role
     * assignment doesn't apply to these users.
     */
    public function hasGlobalRole(): bool
    {
        return $this->isSuperAdmin() || $this->isOwner();
    }

    /**
     * SOL-0030: super admin, owner, or management in this company — who
     * may have a personal notification rule reach "All tasks I can see"
     * there (NotificationScope::All).
     */
    public function isManagementOrAboveIn(int $organizationId): bool
    {
        return $this->hasGlobalRole() || $this->isManagementInOrg($organizationId);
    }

    /**
     * SOL-0030: super admin, owner, or management in at least one company —
     * who is offered the notification scope choice on the settings page.
     */
    public function isManagementOrAboveAnywhere(): bool
    {
        return $this->hasGlobalRole()
            || $this->orgMemberships()->whereHas('role', fn ($query) => $query->where('slug', Role::MANAGEMENT))->exists();
    }

    /**
     * Query-builder equivalent of hasGlobalRole() — users holding
     * super_admin and/or owner (Role::GLOBAL_SLUGS) via user_roles. These
     * users are never scoped to a single company via org_members, so
     * they're always valid assignment candidates in every company without
     * exception. Kept as its own scope (rather than inlined into
     * scopeAssignableIn()) so every consumer that needs "just the
     * global-role users" — e.g. Task/Subtask's assignee pool, which is
     * project-attached rather than company-wide — can reuse this exact
     * check instead of re-deriving the role-slug lookup.
     */
    public function scopeWithGlobalRole(Builder $query): Builder
    {
        return $query->whereHas('roles', fn (Builder $q) => $q->whereIn('slug', Role::GLOBAL_SLUGS));
    }

    /**
     * Users assignable within a given company: anyone holding an
     * org_members row there, UNIONed with anyone holding a global role
     * (scopeWithGlobalRole() above). Global-role users are deliberately
     * never given an org_members row — they're global by design, not
     * scoped to any one company (see hasGlobalRole()) — so without this
     * union they'd be invisible in every company-scoped assignment picker
     * (Project's "Assigned staff", Task's "Assignee", Subtask's
     * "Assignee") despite already being allowed to work in any company.
     * This governs only who is *selectable* in a picker — it doesn't
     * loosen what a selected user is actually permitted to do once
     * assigned, which stays gated by TaskPolicy/ProjectPolicy exactly as
     * before.
     */
    public function scopeAssignableIn(Builder $query, int $organizationId): Builder
    {
        return $query->where(function (Builder $q) use ($organizationId) {
            $q->whereHas('orgMemberships', fn (Builder $oq) => $oq->where('organization_id', $organizationId))
                ->orWhere(fn (Builder $gq) => $gq->withGlobalRole());
        });
    }

    /**
     * Users eligible for the Project "Assigned staff" picker within a
     * given company: assignableIn($organizationId) minus anyone whose
     * only qualifying path is an org_members row holding the Client role
     * there — Client visibility on a project is granted separately via
     * the Client field (project_clients), not by being added as staff. A
     * global-role user is never excluded by this, even in the unusual
     * case where they separately also hold a Client org_members row for
     * this company, since their global-role qualification stands on its
     * own regardless of any other membership. The single source of truth
     * for this picker — both the controller building the dropdown and
     * StoreProjectRequest/UpdateProjectRequest's server-side validation of
     * a submitted staff id call this, so they can't drift out of sync.
     */
    public function scopeAssignableAsStaffIn(Builder $query, int $organizationId): Builder
    {
        $clientRoleId = Role::where('slug', Role::CLIENT)->value('id');

        return $query->assignableIn($organizationId)
            ->where(function (Builder $q) use ($organizationId, $clientRoleId) {
                $q->whereDoesntHave('orgMemberships', fn (Builder $oq) => $oq
                    ->where('organization_id', $organizationId)
                    ->where('role_id', $clientRoleId))
                    ->orWhere(fn (Builder $gq) => $gq->withGlobalRole());
            });
    }

    /** Answered from this request's access profile (task #72 phase 1). */
    public function isManagementInOrg(int $organizationId): bool
    {
        return $this->hasOrgRole($organizationId, Role::MANAGEMENT);
    }

    /** Answered from this request's access profile (task #72 phase 1). */
    public function isStaffInOrg(int $organizationId): bool
    {
        return $this->hasOrgRole($organizationId, Role::STAFF);
    }

    /** Answered from this request's access profile (task #72 phase 1). */
    public function isClientInOrg(int $organizationId): bool
    {
        return $this->hasOrgRole($organizationId, Role::CLIENT);
    }

    /**
     * Shared body of the three per-company role checks above — one
     * org_members row per (user, company), so "holds role X here" is a
     * single lookup either way.
     */
    private function hasOrgRole(int $organizationId, string $slug): bool
    {
        if (! AccessProfileCache::enabled()) {
            return $this->orgMemberships()
                ->where('organization_id', $organizationId)
                ->whereHas('role', fn ($query) => $query->where('slug', $slug))
                ->exists();
        }

        return $this->accessProfile()->hasOrgRole($organizationId, $slug);
    }

    public function hasDepartmentAccess(int $organizationId, int $departmentId): bool
    {
        if (! AccessProfileCache::enabled()) {
            return $this->accessPermissions()
                ->where('organization_id', $organizationId)
                ->where('department_id', $departmentId)
                ->where('allowed', true)
                ->whereHas('department', fn ($query) => $query->where('is_active', true))
                ->exists();
        }

        if (! $this->viewerCanSeeOrganization($organizationId)) {
            return false;
        }

        return $this->accessProfile()->hasDepartmentAccess($organizationId, $departmentId);
    }

    /**
     * Department IDs this user has been explicitly granted access to within
     * $organizationId, via access_permissions — used where "any department
     * grant at all" is the question (e.g. TaskPolicy::create()'s "does this
     * staff member have a department to create a task in") regardless of
     * whether that department happens to be currently active. For "which
     * departments can this user actually SEE tasks in right now" (a view,
     * not a create, question), use allowedActiveDepartmentIds() below
     * instead — a department an owner has since deactivated no longer
     * counts for that purpose, even though the access_permissions grant
     * itself is untouched.
     *
     * @return Collection<int, int>
     */
    public function allowedDepartmentIds(int $organizationId): Collection
    {
        if (! AccessProfileCache::enabled()) {
            return $this->accessPermissions()
                ->where('organization_id', $organizationId)
                ->where('allowed', true)
                ->pluck('department_id');
        }

        if (! $this->viewerCanSeeOrganization($organizationId)) {
            return Collection::make();
        }

        return $this->accessProfile()->allowedDepartmentIds($organizationId);
    }

    /**
     * task #73 (department-null crash fix): the active-department-filtered
     * equivalent of allowedDepartmentIds() above, mirroring
     * hasDepartmentAccess()'s own is_active check exactly — the
     * department-gating half of Task::scopeVisibleTo(), and the rule
     * DashboardController::myTaskSection()'s own stricter MyTask filter
     * applies too (as a subquery since task #72 phase 8), so both agree with
     * hasDepartmentAccess()/TaskPolicy::view() on whether a deactivated
     * department still counts (it doesn't).
     *
     * @return Collection<int, int>
     */
    public function allowedActiveDepartmentIds(int $organizationId): Collection
    {
        if (! AccessProfileCache::enabled()) {
            return $this->accessPermissions()
                ->where('organization_id', $organizationId)
                ->where('allowed', true)
                ->whereHas('department', fn ($query) => $query->where('is_active', true))
                ->pluck('department_id');
        }

        if (! $this->viewerCanSeeOrganization($organizationId)) {
            return Collection::make();
        }

        return $this->accessProfile()->allowedActiveDepartmentIds($organizationId);
    }

    /**
     * Answered from this request's access profile (task #72 phase 1), then
     * filtered by what the signed-in user can see — Project carries
     * BelongsToOrganization, so the pre-cache query was viewer-scoped too
     * (see viewerCanSeeOrganization()).
     */
    public function isClientOnProject(int $projectId): bool
    {
        if (! AccessProfileCache::enabled()) {
            return $this->projectsAsClient()->where('projects.id', $projectId)->exists();
        }

        $organizationId = $this->accessProfile()->clientProjectOrganizationId($projectId);

        return $organizationId !== null && $this->viewerCanSeeOrganization($organizationId);
    }

    /**
     * Whether ANY role this user holds grants the given permission — their
     * global roles (user_roles, always checked) plus their per-organization
     * role (org_members) if $organizationId is given. This is a capability
     * check only ("can this role-type do this action at all") — it's layered
     * on top of, not a replacement for, the existing per-company/department
     * scoping helpers like isManagementInOrg()/hasDepartmentAccess(), which
     * answer "specifically in THIS company/department".
     */
    public function hasPermission(string $slug, ?int $organizationId = null): bool
    {
        if (AccessProfileCache::enabled()) {
            return $this->accessProfile()->hasPermission($slug, $organizationId);
        }

        $roleIds = $this->roles()->pluck('roles.id');

        if ($organizationId !== null) {
            $orgRoleId = $this->orgMemberships()->where('organization_id', $organizationId)->value('role_id');
            if ($orgRoleId) {
                $roleIds->push($orgRoleId);
            }
        }

        if ($roleIds->isEmpty()) {
            return false;
        }

        return Permission::where('slug', $slug)
            ->whereHas('roles', fn ($query) => $query->whereIn('roles.id', $roleIds->unique()))
            ->exists();
    }

    /**
     * The organization IDs this user can manage projects/tasks in —
     * super admins and owners can manage any active company; management
     * users are limited to active companies where they hold the
     * management role via org_members; staff are included only where
     * they've been granted create_edit_projects (org-wide) or
     * create_edit_tasks (and hold at least one department grant there) —
     * this is a coarse pre-filter for the create/edit pages, the actual
     * per-action authority is still each policy's create()/update().
     *
     * @return array<int, int>
     */
    public function manageableOrganizationIds(): array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return Organization::where('is_active', true)->pluck('id')->all();
        }

        $memberships = $this->orgMemberships()
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->with('role')
            ->get();

        return $memberships
            ->filter(function (OrgMember $membership) {
                if ($membership->role->slug === Role::MANAGEMENT) {
                    return true;
                }

                if ($membership->role->slug !== Role::STAFF) {
                    return false;
                }

                $organizationId = $membership->organization_id;

                if ($this->hasPermission('create_edit_projects', $organizationId)) {
                    return true;
                }

                return $this->hasPermission('create_edit_tasks', $organizationId)
                    && $this->allowedDepartmentIds($organizationId)->isNotEmpty();
            })
            ->pluck('organization_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The organization IDs this user's queries are allowed to see.
     * Super admins and owners see every organization, active or not;
     * everyone else is limited to active organizations they hold an
     * org_members row in — a deactivated organization disappears from
     * their visibility entirely, same as losing membership.
     *
     * @return array<int, int>
     */
    public function visibleOrganizationIds(): array
    {
        if (! AccessProfileCache::enabled()) {
            if ($this->isSuperAdmin() || $this->isOwner()) {
                return Organization::query()->pluck('id')->all();
            }

            return $this->orgMemberships()
                ->whereHas('organization', fn ($query) => $query->where('is_active', true))
                ->pluck('organization_id')
                ->all();
        }

        // Neither Organization nor OrgMember carries a global scope, so
        // this one was never viewer-dependent — no filter to re-apply,
        // unlike the department and client-project helpers above.
        return $this->accessProfile()->visibleOrganizationIds();
    }

    /**
     * The organization IDs that get a company tab on the Dashboard/Kanban
     * boards, gated by $permissionSlug ('view_dashboard' or 'view_kanban'
     * — the two are independently toggleable per role via the Role
     * Permissions admin screen, so a role could hold one but not the
     * other). This is the capability check layer only ("can this role see
     * the board at all") — it's layered on top of, not a replacement for,
     * the existing per-company/department/project scoping, same pattern as
     * TaskPolicy: a client still only gets a tab for a company where
     * they're both holding the Client role AND attached to a project (so a
     * tab never shows up empty — matches exactly what
     * Task::scopeVisibleTo()'s client branch requires to return any
     * tasks), and staff/management's tabs remain unaffected — this
     * permission narrows or widens WHICH ROLES get a board at all, not
     * which departments/projects a staff/client sees once they're in.
     *
     * @return array<int, int>
     */
    public function boardOrganizationIds(string $permissionSlug): array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return Organization::where('is_active', true)->pluck('id')->all();
        }

        return Collection::make($this->visibleOrganizationIds())
            ->filter(function ($organizationId) use ($permissionSlug) {
                if (! $this->hasPermission($permissionSlug, $organizationId)) {
                    return false;
                }

                return $this->isManagementInOrg($organizationId)
                    || $this->isStaffInOrg($organizationId)
                    || ($this->isClientInOrg($organizationId) && $this->projectsAsClient()->where('organization_id', $organizationId)->exists());
            })
            ->values()
            ->all();
    }

    /**
     * The organization IDs that get a company tab on the Documents page.
     * task #73 phase 1: purely hasPermission('view_documents', ...) now,
     * for every role including management — no separate role check, and
     * no client carve-out. A client never holds this permission by design
     * (it's permanently locked off for the Client role, see
     * PermissionSeeder and the Role Permissions screen's forced-state
     * map), so this method now always excludes every client's orgs; their
     * actual document visibility (access_level + task_documents
     * project-linkage, independent of view_documents) is still fully
     * handled by DocumentPolicy::view() wherever a document is reached
     * some other way (a task's Documents tab) — this method only controls
     * whether the standalone Documents page itself shows a tab, and
     * canAccessDocumentsPage() below is the actual page-level gate.
     *
     * @return array<int, int>
     */
    public function documentOrganizationIds(): array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return Organization::where('is_active', true)->pluck('id')->all();
        }

        return Collection::make($this->visibleOrganizationIds())
            ->filter(fn ($organizationId) => $this->hasPermission('view_documents', $organizationId))
            ->values()
            ->all();
    }

    /**
     * Gate for the Documents page itself (task #73 phase 1) — checked in
     * DocumentController::index(). True unconditionally for super_admin/
     * owner (they hold every permission), and for anyone who belongs to
     * NO organization at all (the existing "you don't have access to any
     * companies yet" empty state is the right outcome for that case, not
     * a 403 — there's nothing to have been denied access to). Otherwise
     * true only if the user holds view_documents in at least one of the
     * organizations they belong to. This is what actually blocks a
     * Client, who belongs to one or more organizations but never holds
     * view_documents in any of them.
     */
    public function canAccessDocumentsPage(): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return true;
        }

        $visibleOrganizationIds = $this->visibleOrganizationIds();

        if (empty($visibleOrganizationIds)) {
            return true;
        }

        return Collection::make($visibleOrganizationIds)
            ->contains(fn ($organizationId) => $this->hasPermission('view_documents', $organizationId));
    }

    /**
     * The organization IDs this user can create documents in — mirrors
     * DocumentPolicy::create() exactly. Kept separate from
     * manageableOrganizationIds() on purpose: that helper only knows about
     * create_edit_projects/create_edit_tasks, so reusing it here would
     * incorrectly leak a documents-only-permission user into Project/Task
     * management contexts (and vice versa, exclude a documents-only user
     * who holds neither of those two permissions).
     *
     * @return array<int, int>
     */
    public function documentManageableOrganizationIds(): array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) {
            return Organization::where('is_active', true)->pluck('id')->all();
        }

        return Collection::make($this->visibleOrganizationIds())
            ->filter(fn ($organizationId) => $this->hasPermission('manage_documents', $organizationId)
                && ($this->isManagementInOrg($organizationId) || $this->isStaffInOrg($organizationId)))
            ->values()
            ->all();
    }

    /**
     * Why boardOrganizationIds($permissionSlug) came up empty, so the
     * Dashboard/Kanban empty state can say something accurate instead of
     * one generic message for every cause. Checked in priority order: a
     * role that would otherwise qualify but is missing the permission is a
     * more specific (and more actionable) diagnosis than "no project yet",
     * which in turn is more specific than the true fallback (no
     * organization membership at all, or a deactivated company).
     */
    public function boardAccessDeniedReason(string $permissionSlug): BoardAccessDeniedReason
    {
        $qualifiesByRoleSomewhere = false;
        $hasPermissionWhereQualified = false;
        $isClientSomewhere = false;

        foreach ($this->visibleOrganizationIds() as $organizationId) {
            $roleQualifies = $this->isManagementInOrg($organizationId)
                || $this->isStaffInOrg($organizationId)
                || $this->isClientInOrg($organizationId);

            if (! $roleQualifies) {
                continue;
            }

            $qualifiesByRoleSomewhere = true;

            if ($this->hasPermission($permissionSlug, $organizationId)) {
                $hasPermissionWhereQualified = true;
            }

            if ($this->isClientInOrg($organizationId)) {
                $isClientSomewhere = true;
            }
        }

        if ($qualifiesByRoleSomewhere && ! $hasPermissionWhereQualified) {
            return BoardAccessDeniedReason::PermissionDenied;
        }

        if ($isClientSomewhere && ! $this->projectsAsClient()->exists()) {
            return BoardAccessDeniedReason::NoProject;
        }

        return BoardAccessDeniedReason::NoAccess;
    }
}
