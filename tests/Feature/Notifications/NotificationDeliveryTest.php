<?php

use App\Models\AccessPermission;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Department;
use App\Models\NotificationSetting;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AuditEventDatabaseNotification;
use App\Notifications\AuditEventMailNotification;
use App\Notifications\MentionedInCommentNotification;
use App\Support\RichText;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->seed([RoleSeeder::class, PermissionSeeder::class]);

    $this->orgA = Organization::create(['name' => 'Org A', 'slug' => 'org-a', 'accent_color' => '#1D9E75']);
    $this->deptA = Department::create(['organization_id' => $this->orgA->id, 'name' => 'Marketing', 'color' => '#000000']);
    $this->projectA = Project::create(['organization_id' => $this->orgA->id, 'name' => 'Project A', 'description' => 'd']);

    $this->management = User::factory()->create();
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->management->id,
        'role_id' => Role::where('slug', 'management')->first()->id,
    ]);

    $this->recipient = User::factory()->create();
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->recipient->id,
        'role_id' => Role::where('slug', 'staff')->first()->id,
    ]);
    // task #70 (unified eligibility): staff assignee eligibility now needs
    // BOTH project_staff (attached per-test below, where relevant) AND
    // active department access — granted here since every test in this
    // file uses $this->recipient as an assignment target.
    AccessPermission::create([
        'user_id' => $this->recipient->id,
        'organization_id' => $this->orgA->id,
        'department_id' => $this->deptA->id,
        'allowed' => true,
    ]);

    $this->task = Task::create([
        'organization_id' => $this->orgA->id,
        'project_id' => $this->projectA->id,
        'department_id' => $this->deptA->id,
        'title' => 'Delivery test task',
        'description' => 'Same description',
        'priority' => 'medium',
        'status' => 'pending',
    ]);
});

function changeTaskStatus($test)
{
    return $test->actingAs($test->management)->put("/tasks/{$test->task->id}", [
        'project_id' => $test->projectA->id,
        'department_id' => $test->deptA->id,
        'title' => 'Delivery test task',
        'description' => 'Same description',
        'priority' => 'medium',
        'status' => 'in_progress',
    ]);
}

function assignExistingTask($test, User $actor, ?int $assigneeId)
{
    return $test->actingAs($actor)->put("/tasks/{$test->task->id}", [
        'project_id' => $test->projectA->id,
        'department_id' => $test->deptA->id,
        'assignee_id' => $assigneeId,
        'title' => 'Delivery test task',
        'description' => 'Same description',
        'priority' => 'medium',
        'status' => 'pending',
    ]);
}

function createTaskWithAssignee($test, User $actor, int $assigneeId)
{
    return $test->actingAs($actor)->post('/tasks', [
        'project_id' => $test->projectA->id,
        'department_id' => $test->deptA->id,
        'assignee_id' => $assigneeId,
        'title' => 'Brand new task',
        'description' => 'A fresh task',
        'priority' => 'medium',
        'status' => 'pending',
    ]);
}

function givePersonalTaskAssignedRule($user, bool $isActive = true)
{
    return NotificationSetting::create([
        'owner_id' => $user->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => null,
        'is_active' => $isActive,
    ]);
}

test('triggering a configured event creates an in-app notification for the configured recipient', function () {
    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    changeTaskStatus($this);

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);

    $notification = $this->recipient->fresh()->notifications()->first();
    expect($notification->data['entity_type'])->toBe('task')
        ->and($notification->data['entity_id'])->toBe($this->task->id)
        ->and($notification->data['message'])->toContain('Delivery test task')
        ->and($notification->read_at)->toBeNull();
});

test('a user with a notification rule set to inactive does not receive that notification', function () {
    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => false,
    ]);

    changeTaskStatus($this);

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('an email-channel rule queues an email notification for the configured recipient', function () {
    Notification::fake();

    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_status_changed',
        'channel' => 'email',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    changeTaskStatus($this);

    Notification::assertSentTo($this->recipient, AuditEventMailNotification::class);
});

test('a personal "off" preference is respected even when an active admin broadcast rule would otherwise include the same user', function () {
    // The personal row (recipients null) is the user's own preference,
    // deliberately turned off.
    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => null,
        'is_active' => false,
    ]);

    // An admin-configured broadcast rule that would otherwise notify this
    // exact user for the same event_type/channel.
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    changeTaskStatus($this);

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('a user with no personal rule for an event correctly receives notifications per the applicable admin rule', function () {
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    changeTaskStatus($this);

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('assigning a subtask notifies the assignee via the same task_assigned event as task assignment', function () {
    $this->projectA->staff()->attach($this->recipient->id);

    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => null,
        'is_active' => true,
    ]);

    $this->actingAs($this->management)->postJson("/tasks/{$this->task->id}/subtasks", [
        'title' => 'Sub with an assignee',
        'assignee_id' => $this->recipient->id,
    ])->assertCreated();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);

    $notification = $this->recipient->fresh()->notifications()->first();
    expect($notification->data['entity_type'])->toBe('subtask')
        ->and($notification->data['message'])->toContain('Sub with an assignee');
});

test('reassigning a subtask notifies only the new assignee, not the previous one', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    $previousAssignee = User::factory()->create();
    $this->projectA->staff()->attach($previousAssignee->id);
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $previousAssignee->id,
        'role_id' => Role::where('slug', 'staff')->first()->id,
    ]);

    foreach ([$this->recipient, $previousAssignee] as $user) {
        NotificationSetting::create([
            'owner_id' => $user->id,
            'event_type' => 'task_assigned',
            'channel' => 'in_app',
            'recipients' => null,
            'is_active' => true,
        ]);
    }

    $subtask = $this->task->subtasks()->create(['title' => 'Sub', 'assignee_id' => $previousAssignee->id]);
    $previousAssignee->notifications()->delete();

    $this->actingAs($this->management)->putJson("/subtasks/{$subtask->id}", [
        'assignee_id' => $this->recipient->id,
    ])->assertOk();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1)
        ->and($previousAssignee->fresh()->notifications()->count())->toBe(0);
});

test('creating a subtask with no assignee sends no task_assigned notification', function () {
    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => null,
        'is_active' => true,
    ]);

    $this->actingAs($this->management)->postJson("/tasks/{$this->task->id}/subtasks", [
        'title' => 'Unassigned sub',
    ])->assertCreated();

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('a user matching two different admin rules for the same event_type receives exactly one notification, not two', function () {
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'role', 'role' => 'staff'],
        'is_active' => true,
    ]);

    changeTaskStatus($this);

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('assigning a task to another user creates a notification for that user', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient);

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);

    $notification = $this->recipient->fresh()->notifications()->first();
    expect($notification->data['entity_type'])->toBe('task')
        ->and($notification->data['entity_id'])->toBe($this->task->id);
});

test('reassigning a task from one user to another notifies the new assignee only, not the old one', function () {
    $previousAssignee = User::factory()->create();
    AccessPermission::create(['user_id' => $previousAssignee->id, 'organization_id' => $this->orgA->id, 'department_id' => $this->deptA->id, 'allowed' => true]);
    $this->projectA->staff()->attach([$this->recipient->id, $previousAssignee->id]);
    givePersonalTaskAssignedRule($this->recipient);
    givePersonalTaskAssignedRule($previousAssignee);

    assignExistingTask($this, $this->management, $previousAssignee->id)->assertRedirect();
    $previousAssignee->notifications()->delete();

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1)
        ->and($previousAssignee->fresh()->notifications()->count())->toBe(0);
});

test('a user assigning a task to themselves does not trigger any notification', function () {
    $this->projectA->staff()->attach($this->management->id);
    givePersonalTaskAssignedRule($this->management);

    assignExistingTask($this, $this->management, $this->management->id)->assertRedirect();

    expect($this->management->fresh()->notifications()->count())->toBe(0);
});

test('a manager reassigning a task away from themselves to another user still notifies that assignee', function () {
    $this->projectA->staff()->attach([$this->management->id, $this->recipient->id]);
    givePersonalTaskAssignedRule($this->recipient);

    // The task starts assigned to the manager themselves (self-assignment,
    // so no notification from this step) before they hand it off — this
    // confirms the exclusion check compares the actor against the NEW
    // assignee only, not against who held the task before.
    assignExistingTask($this, $this->management, $this->management->id)->assertRedirect();

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test("the assignee's personal preference to opt out of task_assigned notifications is respected", function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient, isActive: false);

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('creating a brand new task with an assignee triggers a task_assigned notification', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient);

    createTaskWithAssignee($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);

    $notification = $this->recipient->fresh()->notifications()->first();
    expect($notification->data['entity_type'])->toBe('task')
        ->and($notification->data['message'])->toContain('Brand new task');
});

test('a team "everyone" task_assigned rule notifies only the actual new assignee, not other staff with no personal preference', function () {
    $bystander = User::factory()->create();
    $this->projectA->staff()->attach([$this->recipient->id, $bystander->id]);
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $bystander->id,
        'role_id' => Role::where('slug', 'staff')->first()->id,
    ]);

    // Team-level default, not a personal opt-in from either user — this is
    // the "turn it on for everyone" rule from the Team Notification Rules
    // section, with no recipient list of its own.
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => ['type' => 'all'],
        'is_active' => true,
    ]);

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1)
        ->and($bystander->fresh()->notifications()->count())->toBe(0);
});

test('a team role-based task_assigned rule notifies only the actual new assignee within that role, not the whole role', function () {
    $bystander = User::factory()->create();
    $this->projectA->staff()->attach([$this->recipient->id, $bystander->id]);
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $bystander->id,
        'role_id' => Role::where('slug', 'staff')->first()->id,
    ]);

    // Before the assignee gate was added to resolveAdminChannels(), this
    // exact rule shape would have notified every staff member on every
    // assignment, not just the one being assigned.
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => ['type' => 'role', 'role' => 'staff'],
        'is_active' => true,
    ]);

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1)
        ->and($bystander->fresh()->notifications()->count())->toBe(0);
});

test('self-assignment still sends nothing even with an active team "everyone" task_assigned rule in place', function () {
    $this->projectA->staff()->attach($this->management->id);

    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_assigned',
        'channel' => 'in_app',
        'recipients' => ['type' => 'all'],
        'is_active' => true,
    ]);

    assignExistingTask($this, $this->management, $this->management->id)->assertRedirect();

    expect($this->management->fresh()->notifications()->count())->toBe(0);
});

function givePersonalInAppRule(User $user, string $eventType)
{
    return NotificationSetting::create([
        'owner_id' => $user->id,
        'event_type' => $eventType,
        'channel' => 'in_app',
        'recipients' => null,
        'is_active' => true,
    ]);
}

test('a user who changes a task status is not notified about their own change, but another user with the same rule is', function () {
    givePersonalInAppRule($this->management, 'task_status_changed');
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    involveInTask($this, $this->recipient);

    changeTaskStatus($this)->assertRedirect();

    expect($this->management->fresh()->notifications()->count())->toBe(0)
        ->and($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('the author of a comment is not notified about their own comment, but another user with the same rule is', function () {
    givePersonalInAppRule($this->management, 'comment_added');
    givePersonalInAppRule($this->recipient, 'comment_added');
    involveInTask($this, $this->recipient);

    $this->actingAs($this->management)
        ->postJson("/tasks/{$this->task->id}/comments", ['body' => 'Status update from me'])
        ->assertCreated();

    expect($this->management->fresh()->notifications()->count())->toBe(0)
        ->and($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('a team role rule that includes the actor\'s role does not notify the actor, only the others in that role', function () {
    $otherManager = User::factory()->create();
    OrgMember::create([
        'organization_id' => $this->orgA->id,
        'user_id' => $otherManager->id,
        'role_id' => Role::where('slug', 'management')->first()->id,
    ]);

    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'role', 'role' => 'management'],
        'is_active' => true,
    ]);

    changeTaskStatus($this)->assertRedirect();

    expect($this->management->fresh()->notifications()->count())->toBe(0)
        ->and($otherManager->fresh()->notifications()->count())->toBe(1);
});

test('the in-app notification stores who made the change and names them in the message', function () {
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    involveInTask($this, $this->recipient);

    changeTaskStatus($this)->assertRedirect();

    $data = $this->recipient->fresh()->notifications()->first()->data;
    expect($data['actor_id'])->toBe($this->management->id)
        ->and($data['actor_name'])->toBe($this->management->name)
        ->and($data['message'])->toStartWith('Task status changed by '.$this->management->name.': ');
});

test('an assignment notification reads "Task assigned to you by" whoever assigned it', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient);

    assignExistingTask($this, $this->management, $this->recipient->id)->assertRedirect();

    $data = $this->recipient->fresh()->notifications()->first()->data;
    expect($data['actor_name'])->toBe($this->management->name)
        ->and($data['message'])->toStartWith('Task assigned to you by '.$this->management->name.': ');
});

test('the email names who made the change in its subject and body', function () {
    involveInTask($this, $this->recipient);
    Notification::fake();

    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'task_status_changed',
        'channel' => 'email',
        'recipients' => null,
        'is_active' => true,
    ]);

    changeTaskStatus($this)->assertRedirect();

    Notification::assertSentTo($this->recipient, function (AuditEventMailNotification $notification) {
        $mail = $notification->toMail($this->recipient);

        return str_starts_with($mail->subject, 'Task status changed by '.$this->management->name.': ')
            && in_array('Changed by '.$this->management->name, $mail->introLines, true);
    });
});

test('a comment email says "Comment by" its author', function () {
    involveInTask($this, $this->recipient);
    Notification::fake();

    NotificationSetting::create([
        'owner_id' => $this->recipient->id,
        'event_type' => 'comment_added',
        'channel' => 'email',
        'recipients' => null,
        'is_active' => true,
    ]);

    $this->actingAs($this->management)
        ->postJson("/tasks/{$this->task->id}/comments", ['body' => 'Looks good'])
        ->assertCreated();

    Notification::assertSentTo($this->recipient, function (AuditEventMailNotification $notification) {
        $mail = $notification->toMail($this->recipient);

        return str_starts_with($mail->subject, 'Comment added by '.$this->management->name.': ')
            && in_array('Comment by '.$this->management->name, $mail->introLines, true);
    });
});

function staffMemberIn(Organization $organization, ?Department $department = null): User
{
    $user = User::factory()->create();
    OrgMember::create([
        'organization_id' => $organization->id,
        'user_id' => $user->id,
        'role_id' => Role::where('slug', 'staff')->first()->id,
    ]);

    if ($department) {
        AccessPermission::create([
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'department_id' => $department->id,
            'allowed' => true,
        ]);
    }

    return $user;
}

test('a staff member of another company with a personal comment_added rule gets nothing for a comment on this company\'s task', function () {
    $orgB = Organization::create(['name' => 'Org B', 'slug' => 'org-b', 'accent_color' => '#534AB7']);
    $deptB = Department::create(['organization_id' => $orgB->id, 'name' => 'Marketing', 'color' => '#000000']);
    $otherCompanyStaff = staffMemberIn($orgB, $deptB);
    givePersonalInAppRule($otherCompanyStaff, 'comment_added');
    involveInTask($this, $otherCompanyStaff);
    givePersonalInAppRule($this->recipient, 'comment_added');
    involveInTask($this, $this->recipient);

    $this->actingAs($this->management)
        ->postJson("/tasks/{$this->task->id}/comments", ['body' => 'Internal note'])
        ->assertCreated();

    expect($otherCompanyStaff->fresh()->notifications()->count())->toBe(0)
        ->and($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('a staff member without access to the task\'s department gets nothing, one with access does', function () {
    $otherDept = Department::create(['organization_id' => $this->orgA->id, 'name' => 'Sales', 'color' => '#000000']);
    $noAccess = staffMemberIn($this->orgA, $otherDept);
    givePersonalInAppRule($noAccess, 'task_status_changed');
    involveInTask($this, $noAccess);
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    involveInTask($this, $this->recipient);

    changeTaskStatus($this)->assertRedirect();

    expect($noAccess->fresh()->notifications()->count())->toBe(0)
        ->and($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('a subtask assignee without department access still hears about the task, as they can open it', function () {
    $subtaskAssignee = staffMemberIn($this->orgA);
    $this->task->subtasks()->create(['title' => 'Their part', 'assignee_id' => $subtaskAssignee->id]);
    givePersonalInAppRule($subtaskAssignee, 'task_status_changed');

    changeTaskStatus($this)->assertRedirect();

    expect($subtaskAssignee->fresh()->notifications()->count())->toBe(1);
});

test('a team role rule for clients only reaches clients of the task\'s project', function () {
    $otherProject = Project::create(['organization_id' => $this->orgA->id, 'name' => 'Project B', 'description' => 'd']);
    $clientRole = Role::where('slug', 'client')->first()->id;

    $ourClient = User::factory()->create();
    OrgMember::create(['organization_id' => $this->orgA->id, 'user_id' => $ourClient->id, 'role_id' => $clientRole]);
    $this->projectA->clients()->attach($ourClient->id);

    $otherClient = User::factory()->create();
    OrgMember::create(['organization_id' => $this->orgA->id, 'user_id' => $otherClient->id, 'role_id' => $clientRole]);
    $otherProject->clients()->attach($otherClient->id);

    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'task_status_changed',
        'channel' => 'in_app',
        'recipients' => ['type' => 'role', 'role' => 'client'],
        'is_active' => true,
    ]);

    changeTaskStatus($this)->assertRedirect();

    expect($ourClient->fresh()->notifications()->count())->toBe(1)
        ->and($otherClient->fresh()->notifications()->count())->toBe(0);
});

test('nobody in a deactivated company is notified about its tasks, as they can no longer open them', function () {
    $owner = createOwner();
    givePersonalInAppRule($this->management, 'task_status_changed');
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    involveInTask($this, $this->recipient);
    involveInTask($this, $this->management);
    $this->orgA->update(['is_active' => false]);

    // An owner can still see and change a deactivated company's tasks.
    $this->actingAs($owner)->put("/tasks/{$this->task->id}", [
        'project_id' => $this->projectA->id,
        'department_id' => $this->deptA->id,
        'title' => 'Delivery test task',
        'description' => 'Same description',
        'priority' => 'medium',
        'status' => 'in_progress',
    ])->assertRedirect();

    expect($this->task->fresh()->status->value)->toBe('in_progress')
        ->and($this->management->fresh()->notifications()->count())->toBe(0)
        ->and($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('a role without view_comments gets no comment notifications, but still hears about status changes', function () {
    $staffRole = Role::where('slug', 'staff')->first();
    $staffRole->permissions()->detach(Permission::where('slug', 'view_comments')->value('id'));
    givePersonalInAppRule($this->recipient, 'comment_added');
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    involveInTask($this, $this->recipient);

    $this->actingAs($this->management)
        ->postJson("/tasks/{$this->task->id}/comments", ['body' => 'Not for staff'])
        ->assertCreated();
    changeTaskStatus($this)->assertRedirect();

    $messages = $this->recipient->fresh()->notifications()->get()->pluck('data.message');
    expect($messages)->toHaveCount(1)
        ->and($messages->first())->toStartWith('Task status changed by ');
});

/**
 * SOL-0030: makes $user "involved" in the test task (a personal status,
 * priority or comment rule covers those tasks) with an earlier comment of
 * theirs. Not via the assignee: the edit form always submits its Assignee
 * field, but this file's changeTaskStatus() request leaves assignee_id out,
 * which the update reads as "Unassigned". Written with no one signed in, so
 * it adds no audit row or notification of its own.
 */
function involveInTask($test, User $user): void
{
    Comment::create(['task_id' => $test->task->id, 'user_id' => $user->id, 'body' => '<p>Earlier note.</p>']);
}

function postCommentAs($test, User $author, string $body = 'A new comment')
{
    return $test->actingAs($author)
        ->postJson("/tasks/{$test->task->id}/comments", ['body' => $body])
        ->assertCreated();
}

test('a personal comment_added rule notifies the task\'s assignee', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    $this->task->update(['assignee_id' => $this->recipient->id]);
    givePersonalInAppRule($this->recipient, 'comment_added');

    postCommentAs($this, $this->management);

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('a personal comment_added rule gives nothing on a task the user can see but isn\'t involved in', function () {
    givePersonalInAppRule($this->recipient, 'comment_added');

    postCommentAs($this, $this->management);

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('a user who commented on the task earlier is notified about the next comment', function () {
    givePersonalInAppRule($this->recipient, 'comment_added');

    postCommentAs($this, $this->recipient, 'My first comment');
    postCommentAs($this, $this->management, 'A reply from management');

    $messages = $this->recipient->fresh()->notifications()->get()->pluck('data.message');
    expect($messages)->toHaveCount(1)
        ->and($messages->first())->toContain('A reply from management');
});

test('a user mentioned in an earlier comment hears about the task\'s status changes', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalInAppRule($this->recipient, 'task_status_changed');

    $this->actingAs($this->management)->postJson("/tasks/{$this->task->id}/comments", [
        'body' => '@'.$this->recipient->name.' have a look',
        'mentioned_user_ids' => [$this->recipient->id],
    ])->assertCreated();
    $this->recipient->notifications()->delete();

    changeTaskStatus($this)->assertRedirect();

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

test('a team rule still reaches a user who isn\'t involved in the task', function () {
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'comment_added',
        'channel' => 'in_app',
        'recipients' => ['type' => 'users', 'ids' => [$this->recipient->id]],
        'is_active' => true,
    ]);

    postCommentAs($this, $this->management);

    expect($this->recipient->fresh()->notifications()->count())->toBe(1);
});

// --- SOL-0030: personal rule falls back to team rules, and its scope -------

function teamRuleFor(User $owner, User $recipient, string $eventType): NotificationSetting
{
    return NotificationSetting::create([
        'owner_id' => $owner->id,
        'event_type' => $eventType,
        'channel' => 'email',
        'recipients' => ['type' => 'users', 'ids' => [$recipient->id]],
        'is_active' => true,
    ]);
}

test('a personal rule on a task the user isn\'t involved in falls back to the team rules naming them', function () {
    Notification::fake();
    givePersonalInAppRule($this->recipient, 'comment_added');
    teamRuleFor($this->management, $this->recipient, 'comment_added');

    postCommentAs($this, $this->management);

    // The team rule's channel (email), not the personal one (in-app).
    Notification::assertSentTo($this->recipient, AuditEventMailNotification::class);
    Notification::assertNotSentTo($this->recipient, AuditEventDatabaseNotification::class);
});

test('a personal rule with every channel switched off still blocks team rules', function () {
    Notification::fake();
    givePersonalInAppRule($this->recipient, 'comment_added')->update(['is_active' => false]);
    teamRuleFor($this->management, $this->recipient, 'comment_added');

    postCommentAs($this, $this->management);

    Notification::assertNothingSentTo($this->recipient);
});

test('a manager whose rule reaches "All tasks I can see" hears about a task they aren\'t involved in', function () {
    $otherManager = User::factory()->create();
    OrgMember::create(['organization_id' => $this->orgA->id, 'user_id' => $otherManager->id, 'role_id' => Role::where('slug', 'management')->first()->id]);
    givePersonalInAppRule($otherManager, 'comment_added')->update(['scope' => 'all']);

    postCommentAs($this, $this->management);

    expect($otherManager->fresh()->notifications()->count())->toBe(1);
});

test('a staff user\'s rule set to "all" is still treated as "My tasks"', function () {
    givePersonalInAppRule($this->recipient, 'comment_added')->update(['scope' => 'all']);

    postCommentAs($this, $this->management);

    expect($this->recipient->fresh()->notifications()->count())->toBe(0);
});

test('"All tasks I can see" only counts in companies where the user is management', function () {
    // Management in Org B, staff with department access in Org A (the
    // task's company): can see the task, but isn't management there.
    $orgB = Organization::create(['name' => 'Org B', 'slug' => 'org-b', 'accent_color' => '#534AB7']);
    $user = staffMemberIn($this->orgA, $this->deptA);
    OrgMember::create(['organization_id' => $orgB->id, 'user_id' => $user->id, 'role_id' => Role::where('slug', 'management')->first()->id]);
    givePersonalInAppRule($user, 'comment_added')->update(['scope' => 'all']);

    postCommentAs($this, $this->management);

    expect($user->fresh()->notifications()->count())->toBe(0);
});

// --- SOL-0030: one save that changes several fields ------------------------

/** One task edit-form save, as $actor, with these fields changed. */
function saveTaskAs($test, User $actor, array $changes)
{
    return $test->actingAs($actor)->put("/tasks/{$test->task->id}", array_merge([
        'project_id' => $test->projectA->id,
        'department_id' => $test->deptA->id,
        'assignee_id' => $test->task->fresh()->assignee_id,
        'title' => 'Delivery test task',
        'description' => 'Same description',
        'priority' => 'medium',
        'status' => 'pending',
    ], $changes))->assertRedirect();
}

/** @return list<string> */
function notificationMessages(User $user): array
{
    return $user->fresh()->notifications()->get()->pluck('data.message')->all();
}

test('one save that changes the assignee and the status tells the new assignee and the status watchers', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient);
    $statusWatcher = staffMemberIn($this->orgA, $this->deptA);
    givePersonalInAppRule($statusWatcher, 'task_status_changed');
    involveInTask($this, $statusWatcher);

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id, 'status' => 'in_progress']);

    expect(notificationMessages($this->recipient))->toHaveCount(1)
        ->and(notificationMessages($this->recipient)[0])->toStartWith('Task assigned to you by ')
        ->and(notificationMessages($statusWatcher))->toHaveCount(1)
        ->and(notificationMessages($statusWatcher)[0])->toStartWith('Task status changed by ');
});

test('the new assignee who also watches status changes gets exactly one notification, as "Task assigned to you"', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient);
    givePersonalInAppRule($this->recipient, 'task_status_changed');

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id, 'status' => 'in_progress']);

    $messages = notificationMessages($this->recipient);
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toStartWith('Task assigned to you by ')
        // One message, every change in it.
        ->and($messages[0])->toContain('Status changed from Pending to');
});

test('reassigning from A to B and completing the task tells B it was assigned and A that its status changed', function () {
    $userA = staffMemberIn($this->orgA, $this->deptA);
    $userB = $this->recipient;
    $this->projectA->staff()->attach([$userA->id, $userB->id]);
    $this->task->update(['assignee_id' => $userA->id]);
    givePersonalTaskAssignedRule($userB);
    // "My tasks" (the default), and A isn't otherwise involved.
    givePersonalInAppRule($userA, 'task_status_changed');
    givePersonalInAppRule($this->management, 'task_status_changed');

    saveTaskAs($this, $this->management, ['assignee_id' => $userB->id, 'status' => 'completed']);

    expect(notificationMessages($userB))->toHaveCount(1)
        ->and(notificationMessages($userB)[0])->toStartWith('Task assigned to you by ')
        ->and(notificationMessages($userA))->toHaveCount(1)
        ->and(notificationMessages($userA)[0])->toStartWith('Task status changed by ')
        ->and(notificationMessages($this->management))->toBe([]);
});

test('the previous assignee counts as involved only for that save', function () {
    $userA = staffMemberIn($this->orgA, $this->deptA);
    $this->projectA->staff()->attach([$userA->id, $this->recipient->id]);
    $this->task->update(['assignee_id' => $userA->id]);
    givePersonalInAppRule($userA, 'task_status_changed');

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id]);
    saveTaskAs($this, $this->management, ['status' => 'in_progress']);

    expect(notificationMessages($userA))->toBe([]);
});

test('one save that changes the status and the priority also tells priority watchers', function () {
    givePersonalInAppRule($this->recipient, 'task_priority_changed');
    involveInTask($this, $this->recipient);

    saveTaskAs($this, $this->management, ['status' => 'in_progress', 'priority' => 'high']);

    expect(notificationMessages($this->recipient))->toHaveCount(1)
        ->and(notificationMessages($this->recipient)[0])->toStartWith('Task priority changed by ');
});

test('an edit to the title alone still notifies nobody', function () {
    foreach (['task_status_changed', 'task_priority_changed', 'comment_added'] as $eventType) {
        givePersonalInAppRule($this->recipient, $eventType);
    }
    givePersonalTaskAssignedRule($this->recipient);
    involveInTask($this, $this->recipient);

    saveTaskAs($this, $this->management, ['title' => 'A new title']);

    expect(notificationMessages($this->recipient))->toBe([]);
});

test('a previous assignee who could open the task only as its assignee hears nothing after it moves on', function () {
    // No department access: A could see the task only because it was theirs.
    $userA = staffMemberIn($this->orgA);
    $this->projectA->staff()->attach([$userA->id, $this->recipient->id]);
    $this->task->update(['assignee_id' => $userA->id]);
    givePersonalInAppRule($userA, 'task_status_changed');

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id, 'status' => 'completed']);

    expect(notificationMessages($userA))->toBe([]);
});

test('each channel is labelled with the type that asked for it', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    NotificationSetting::create(['owner_id' => $this->recipient->id, 'event_type' => 'task_assigned', 'channel' => 'email', 'recipients' => null, 'is_active' => true]);
    givePersonalInAppRule($this->recipient, 'task_status_changed');
    Notification::fake();

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id, 'status' => 'in_progress']);

    Notification::assertSentTo($this->recipient, AuditEventMailNotification::class,
        fn ($notification) => $notification->eventLabel === 'Task assigned to you');
    Notification::assertSentTo($this->recipient, AuditEventDatabaseNotification::class,
        fn ($notification) => $notification->eventLabel === 'Task status changed');
});

test('a new assignee who switched off assignment alerts but watches status changes gets "Task status changed"', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalTaskAssignedRule($this->recipient, isActive: false);
    givePersonalInAppRule($this->recipient, 'task_status_changed');

    saveTaskAs($this, $this->management, ['assignee_id' => $this->recipient->id, 'status' => 'in_progress']);

    expect(notificationMessages($this->recipient))->toHaveCount(1)
        ->and(notificationMessages($this->recipient)[0])->toStartWith('Task status changed by ');
});

// --- SOL-0030: a short comment preview -------------------------------------

test('a long comment shows only a short preview in the in-app notification and the email', function () {
    givePersonalInAppRule($this->recipient, 'comment_added');
    NotificationSetting::create(['owner_id' => $this->recipient->id, 'event_type' => 'comment_added', 'channel' => 'email', 'recipients' => null, 'is_active' => true]);
    involveInTask($this, $this->recipient);
    $longComment = 'Start of the long comment. '.str_repeat('More detail here. ', 280);
    expect(mb_strlen($longComment))->toBeGreaterThan(5000);

    Notification::fake();
    postCommentAs($this, $this->management, $longComment);

    Notification::assertSentTo($this->recipient, AuditEventDatabaseNotification::class, function ($notification) {
        $message = $notification->toDatabase($this->recipient)['message'];

        return mb_strlen($message) < 400
            && str_ends_with($message, '...')
            && str_contains($message, '— Start of the long comment. More detail here.');
    });
    Notification::assertSentTo($this->recipient, AuditEventMailNotification::class, function ($notification) {
        $lastLine = last($notification->toMail($this->recipient)->introLines);

        return mb_strlen($lastLine) <= AuditLog::NOTIFICATION_PREVIEW_LENGTH + 3
            && str_starts_with($lastLine, 'Start of the long comment.')
            && str_ends_with($lastLine, '...');
    });
});

test('the audit trail still keeps and shows the whole comment', function () {
    $longComment = 'Start of the long comment. '.str_repeat('More detail here. ', 280);

    postCommentAs($this, $this->management, $longComment);

    $entry = AuditLog::where('action', 'comment.created')->latest('id')->firstOrFail();
    expect(mb_strlen(RichText::plainText($entry->changes['body'])))->toBeGreaterThan(5000)
        ->and($entry->describeChanges())->toContain(trim(str_repeat('More detail here. ', 280)));
});

test('a comment notification names the task alone, then the comment, so its text isn\'t shown twice', function () {
    givePersonalInAppRule($this->recipient, 'comment_added');
    involveInTask($this, $this->recipient);

    postCommentAs($this, $this->management, 'Looks good to me');

    $data = $this->recipient->fresh()->notifications()->latest()->first()->data;
    expect($data['message'])->toBe('Comment added by '.$this->management->name.': '.$this->task->fresh()->display_title.' — Looks good to me')
        // entity_label (and the email subject) keep the comment's snippet.
        ->and($data['entity_label'])->toBe($this->task->fresh()->display_title.' › Looks good to me');
});

// --- SOL-0030: one notification when a user is mentioned -------------------

/** Posts a comment as $author that mentions $mentioned (users eligible for the task). */
function postCommentMentioning($test, User $author, array $mentioned, string $body = 'Please have a look')
{
    return $test->actingAs($author)->postJson("/tasks/{$test->task->id}/comments", [
        'body' => $body.' '.collect($mentioned)->map(fn (User $user) => '@'.$user->name)->implode(' '),
        'mentioned_user_ids' => collect($mentioned)->pluck('id')->all(),
    ])->assertCreated();
}

/** A staff member who can see the test task, so they can be mentioned on it. */
function mentionableStaff($test): User
{
    $user = staffMemberIn($test->orgA, $test->deptA);
    $test->projectA->staff()->attach($user->id);

    return $user;
}

test('an involved user mentioned in a new comment gets only the mention, not also "Comment added"', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalInAppRule($this->recipient, 'comment_added');
    involveInTask($this, $this->recipient);

    postCommentMentioning($this, $this->management, [$this->recipient]);

    $messages = notificationMessages($this->recipient);
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toStartWith($this->management->name.' mentioned you in task ');
});

test('an involved user who isn\'t mentioned still gets "Comment added"', function () {
    $mentioned = mentionableStaff($this);
    $other = mentionableStaff($this);
    givePersonalInAppRule($other, 'comment_added');
    involveInTask($this, $other);

    postCommentMentioning($this, $this->management, [$mentioned]);

    $messages = notificationMessages($other);
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toStartWith('Comment added by '.$this->management->name.': ');
});

test('a user covered by a team comment_added rule who is mentioned gets only the mention', function () {
    $mentioned = mentionableStaff($this);
    $bystander = mentionableStaff($this);
    NotificationSetting::create([
        'owner_id' => $this->management->id,
        'event_type' => 'comment_added',
        'channel' => 'in_app',
        'recipients' => ['type' => 'role', 'role' => 'staff'],
        'is_active' => true,
    ]);

    postCommentMentioning($this, $this->management, [$mentioned]);

    expect(notificationMessages($mentioned))->toHaveCount(1)
        ->and(notificationMessages($mentioned)[0])->toStartWith($this->management->name.' mentioned you in task ')
        // The team rule still reaches everyone it names who isn't mentioned.
        ->and(notificationMessages($bystander))->toHaveCount(1)
        ->and(notificationMessages($bystander)[0])->toStartWith('Comment added by ');
});

test('a first mention makes the user involved: only the mention for that comment, then "Comment added" for the next', function () {
    // Not otherwise involved, and a personal "My tasks" comment_added rule.
    $user = mentionableStaff($this);
    givePersonalInAppRule($user, 'comment_added');
    $other = mentionableStaff($this);

    postCommentMentioning($this, $this->management, [$user], 'Comment one');
    expect(notificationMessages($user))->toHaveCount(1)
        ->and(notificationMessages($user)[0])->toStartWith($this->management->name.' mentioned you in task ');

    postCommentAs($this, $other, 'Comment two');

    $messages = notificationMessages($user);
    expect($messages)->toHaveCount(2)
        ->and(collect($messages)->filter(fn ($message) => str_starts_with($message, 'Comment added by '.$other->name.': ')))->toHaveCount(1);
});

test('editing a comment to add a mention sends only the mention, as before', function () {
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalInAppRule($this->recipient, 'comment_added');
    involveInTask($this, $this->recipient);

    $comment = postCommentAs($this, $this->management, 'No mention yet')->json('comment');
    expect(notificationMessages($this->recipient))->toHaveCount(1);

    $this->actingAs($this->management)->putJson("/comments/{$comment['id']}", [
        'body' => 'Now mentioning @'.$this->recipient->name,
        'mentioned_user_ids' => [$this->recipient->id],
    ])->assertOk();

    $messages = notificationMessages($this->recipient);
    expect($messages)->toHaveCount(2)
        ->and(collect($messages)->filter(fn ($message) => str_contains($message, 'mentioned you in task')))->toHaveCount(1);
});

test('a mentioned user with an email "Comment added" rule still gets the email, but only the mention in their bell', function () {
    Notification::fake();
    $this->projectA->staff()->attach($this->recipient->id);
    givePersonalInAppRule($this->recipient, 'comment_added');
    NotificationSetting::create(['owner_id' => $this->recipient->id, 'event_type' => 'comment_added', 'channel' => 'email', 'recipients' => null, 'is_active' => true]);
    involveInTask($this, $this->recipient);

    postCommentMentioning($this, $this->management, [$this->recipient], 'Please check the totals');

    Notification::assertSentTo($this->recipient, AuditEventMailNotification::class,
        fn ($notification) => $notification->eventLabel === 'Comment added' && $notification->afterCommit === true);
    Notification::assertNotSentTo($this->recipient, AuditEventDatabaseNotification::class);
    Notification::assertSentTo($this->recipient, MentionedInCommentNotification::class,
        fn ($notification) => str_ends_with(
            $notification->toDatabase($this->recipient)['message'],
            '": Please check the totals @'.$this->recipient->name,
        ));
});

test('the mention notification carries the comment\'s short preview', function () {
    $mentioned = mentionableStaff($this);

    postCommentMentioning($this, $this->management, [$mentioned], 'Start of a long mention. '.str_repeat('More words here. ', 40));

    $message = notificationMessages($mentioned)[0];
    expect($message)->toContain('": Start of a long mention. More words here.')
        ->and($message)->toEndWith('...')
        ->and(mb_strlen($message))->toBeLessThan(400);
});

test('a notification email is queued only after the transaction that triggered it commits', function () {
    postCommentAs($this, $this->management, 'A comment');
    $entry = AuditLog::where('action', 'comment.created')->latest('id')->firstOrFail();

    expect((new AuditEventMailNotification($entry, 'Comment added'))->afterCommit)->toBeTrue();
});
