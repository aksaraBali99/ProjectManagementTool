<?php

use App\Models\Comment;
use App\Models\Department;
use App\Models\Document;
use App\Models\ImportBatch;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Services\Import\ImportCommitService;
use App\Services\Import\ImportValidator;

/**
 * SOL-0026: duplicate Project + Title rows in one file are refused,
 * re-importing a file skips the subtasks/documents/comments its tasks
 * already have, existing tasks are matched ignoring case, and the summary
 * lists the tasks with their codes.
 */
beforeEach(function () {
    $this->owner = createImportOwner();
    $this->org = Organization::create(['name' => 'Bali Goods Sourcing', 'slug' => 'bgs', 'code' => 'BGS', 'accent_color' => '#1D9E75']);
    $this->dept = Department::create(['organization_id' => $this->org->id, 'name' => 'Ops', 'color' => '#000000']);
    $this->project = Project::create(['organization_id' => $this->org->id, 'name' => 'Sourcing', 'description' => 'd']);
    $this->otherProject = Project::create(['organization_id' => $this->org->id, 'name' => 'Packaging', 'description' => 'd']);
});

function dupTaskRow(int $ref, string $title, string $project = 'Sourcing'): array
{
    return [
        'task_ref' => (string) $ref,
        'project_name' => $project,
        'company' => 'Bali Goods Sourcing',
        'department' => 'Ops',
        'title' => $title,
        'priority' => 'Medium',
        'status' => 'Pending',
    ];
}

function rowsOf(ImportBatch $batch, string $sheet)
{
    return $batch->importRows()->where('sheet_name', $sheet)->orderBy('row_number')->get();
}

/** The sheets for one task with two subtasks, a document and a comment. */
function fullTaskFile(array $extraSubtasks = []): array
{
    return [
        'Tasks' => [dupTaskRow(1, 'Fix invoice PDF layout')],
        'Subtasks' => array_merge([
            ['task_ref' => '1', 'title' => 'Check the footer'],
            ['task_ref' => '1', 'title' => 'Check the totals'],
        ], $extraSubtasks),
        'Task Documents' => [['task_ref' => '1', 'name' => 'Invoice spec', 'link' => 'https://example.test/invoice-spec']],
        'Task Comments' => [['task_ref' => '1', 'body' => 'Supplier confirmed the new layout.']],
    ];
}

// --- 1. Duplicate Project + Title in one file -----------------------------

test('a second Tasks row with the same Project and Title is an error, and its subtasks are blocked', function () {
    $batch = runImportValidation([
        'Tasks' => [dupTaskRow(1, 'Draft copy'), dupTaskRow(2, 'Draft copy')],
        'Subtasks' => [['task_ref' => '2', 'title' => 'Proofread']],
    ], $this->owner);

    [$first, $second] = rowsOf($batch, 'Tasks')->all();
    $subtask = rowsOf($batch, 'Subtasks')->first();

    expect($first->validation_status->value)->toBe('valid')
        ->and($first->resolved_action->value)->toBe('insert')
        ->and($second->validation_status->value)->toBe('error')
        ->and($second->validation_message)->toBe("Duplicate: Row {$first->row_number} (Task Ref 1) already has this Project and Title in this file. Give each task a unique title, or merge the rows.")
        ->and($subtask->resolved_action->value)->toBe('blocked');

    $this->actingAs($this->owner)->post(route('import.commit', $batch))->assertStatus(422);
    expect(Task::count())->toBe(0);
});

test('a title differing only by case or surrounding spaces is still a duplicate', function () {
    $batch = runImportValidation([
        'Tasks' => [dupTaskRow(1, 'Draft copy'), dupTaskRow(2, '  DRAFT Copy ')],
    ], $this->owner);

    expect(rowsOf($batch, 'Tasks')->pluck('validation_status')->map->value->all())->toBe(['valid', 'error']);
});

test('the same title in two different projects is fine: two tasks are created', function () {
    $batch = runImportValidation([
        'Tasks' => [dupTaskRow(1, 'Draft copy'), dupTaskRow(2, 'Draft copy', 'Packaging')],
    ], $this->owner);

    expect(rowsOf($batch, 'Tasks')->pluck('validation_status')->map->value->all())->toBe(['valid', 'valid']);

    app(ImportCommitService::class)->commit($batch, $this->owner);
    expect(Task::where('title', 'Draft copy')->count())->toBe(2);
});

test('a duplicate subtask title or document link under the same Task Ref is an error on the later row', function () {
    $batch = runImportValidation([
        'Tasks' => [dupTaskRow(1, 'Draft copy'), dupTaskRow(2, 'Other task')],
        'Subtasks' => [
            ['task_ref' => '1', 'title' => 'Proofread'],
            ['task_ref' => '1', 'title' => ' proofread '],
            // Same title under another task: fine.
            ['task_ref' => '2', 'title' => 'Proofread'],
        ],
        'Task Documents' => [
            ['task_ref' => '1', 'name' => 'Brief', 'link' => 'https://example.test/brief'],
            ['task_ref' => '1', 'name' => 'Brief again', 'link' => 'https://example.test/brief'],
        ],
        // The same comment twice is allowed.
        'Task Comments' => [
            ['task_ref' => '1', 'body' => 'Done'],
            ['task_ref' => '1', 'body' => 'Done'],
        ],
    ], $this->owner);

    expect(rowsOf($batch, 'Subtasks')->pluck('validation_status')->map->value->all())->toBe(['valid', 'error', 'valid'])
        ->and(rowsOf($batch, 'Subtasks')[1]->validation_message)->toStartWith('Duplicate: Row ')
        ->and(rowsOf($batch, 'Task Documents')->pluck('validation_status')->map->value->all())->toBe(['valid', 'error'])
        ->and(rowsOf($batch, 'Task Comments')->pluck('validation_status')->map->value->all())->toBe(['valid', 'valid']);
});

// --- 2. Re-importing skips what the task already has ----------------------

test('re-importing the same file creates nothing new: its subtasks, document and comment are skipped', function () {
    $first = runImportValidation(fullTaskFile(), $this->owner);
    app(ImportCommitService::class)->commit($first, $this->owner);

    $second = runImportValidation(fullTaskFile(), $this->owner);

    foreach (['Subtasks', 'Task Documents', 'Task Comments'] as $sheet) {
        expect(rowsOf($second, $sheet)->pluck('resolved_action')->map->value->unique()->all())->toBe(['no_change'])
            ->and(rowsOf($second, $sheet)->first()->validation_message)->toBe(ImportValidator::ALREADY_ON_TASK);
    }

    $summary = app(ImportCommitService::class)->commit($second, $this->owner);

    expect(Task::count())->toBe(1)
        ->and(Subtask::count())->toBe(2)
        ->and(Document::withoutGlobalScopes()->count())->toBe(1)
        ->and(Comment::count())->toBe(1)
        ->and($summary->countsBySheet['Subtasks'])->toBe(['skipped' => 2])
        ->and($summary->countsBySheet['Task Documents'])->toBe(['skipped' => 1])
        ->and($summary->countsBySheet['Task Comments'])->toBe(['skipped' => 1])
        ->and($summary->countsBySheet['Tasks'])->toBe(['unchanged' => 1]);
});

test('a re-import with one extra subtask creates only that one', function () {
    app(ImportCommitService::class)->commit(runImportValidation(fullTaskFile(), $this->owner), $this->owner);

    $summary = app(ImportCommitService::class)->commit(
        runImportValidation(fullTaskFile([['task_ref' => '1', 'title' => 'Check the margins']]), $this->owner),
        $this->owner,
    );

    expect(Subtask::orderBy('id')->pluck('title')->all())->toBe(['Check the footer', 'Check the totals', 'Check the margins'])
        ->and($summary->countsBySheet['Subtasks'])->toBe(['skipped' => 2, 'created' => 1]);
});

test('the commit skips a subtask the task got after the file was reviewed', function () {
    app(ImportCommitService::class)->commit(runImportValidation(fullTaskFile(), $this->owner), $this->owner);
    $batch = runImportValidation(fullTaskFile([['task_ref' => '1', 'title' => 'Check the margins']]), $this->owner);
    expect(rowsOf($batch, 'Subtasks')->last()->resolved_action->value)->toBe('insert');

    // Added in the app between the review and the commit.
    $task = Task::firstOrFail();
    $added = Subtask::create(['task_id' => $task->id, 'title' => 'CHECK THE MARGINS']);

    $summary = app(ImportCommitService::class)->commit($batch, $this->owner);

    expect(Subtask::count())->toBe(3)
        ->and($summary->countsBySheet['Subtasks'])->toBe(['skipped' => 3])
        ->and(rowsOf($batch, 'Subtasks')->last()->entity_id)->toBe($added->id);
});

test('a document with the same link on a different task is not a match', function () {
    $otherTask = Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Other task', 'priority' => 'medium', 'status' => 'pending']);
    $document = Document::create(['organization_id' => $this->org->id, 'uploaded_by' => $this->owner->id, 'name' => 'Spec', 'link' => 'https://example.test/invoice-spec', 'access_level' => 'internal']);
    $otherTask->documents()->attach($document->id);
    Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Fix invoice PDF layout', 'priority' => 'medium', 'status' => 'pending']);

    $batch = runImportValidation(fullTaskFile(), $this->owner);

    expect(rowsOf($batch, 'Task Documents')->first()->resolved_action->value)->toBe('insert');
});

test('a comment body is compared trimmed, by any author', function () {
    $task = Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Fix invoice PDF layout', 'priority' => 'medium', 'status' => 'pending']);
    // Another author's comment, stored with trailing spaces.
    Comment::create(['task_id' => $task->id, 'user_id' => createOwner()->id, 'body' => 'Supplier confirmed the new layout.   ']);

    // The Excel cell has a trailing newline and spaces.
    $file = fullTaskFile();
    $file['Task Comments'][0]['body'] = "Supplier confirmed the new layout.\n  ";
    $batch = runImportValidation($file, $this->owner);

    expect(rowsOf($batch, 'Task Comments')->first()->resolved_action->value)->toBe('no_change');
});

// --- Existing tasks matched ignoring case ----------------------------------

test('a row matches an existing task ignoring case and spaces, and updates (renames) it rather than adding one', function () {
    $existing = Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Draft copy', 'priority' => 'medium', 'status' => 'pending']);

    $batch = runImportValidation(['Tasks' => [dupTaskRow(1, 'DRAFT COPY')]], $this->owner);
    $row = rowsOf($batch, 'Tasks')->first();

    expect($row->resolved_action->value)->toBe('update')
        ->and($row->validation_status->value)->toBe('valid')
        ->and($row->validation_message)->toBe("Updates task {$existing->fresh()->code}.");

    app(ImportCommitService::class)->commit($batch, $this->owner);

    expect(Task::count())->toBe(1)
        ->and($existing->fresh()->title)->toBe('DRAFT COPY');
});

// --- 3. Task codes on the summary page --------------------------------------

test('the summary page lists the created tasks with their new codes, and an updated task with its own', function () {
    $existing = Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Already here', 'priority' => 'medium', 'status' => 'pending']);
    expect($existing->code)->toBe('BGS-0001');

    $batch = runImportValidation(['Tasks' => [
        dupTaskRow(1, 'Brand new one'),
        dupTaskRow(2, 'Brand new two'),
        array_merge(dupTaskRow(3, 'Already here'), ['priority' => 'High']),
    ]], $this->owner);

    $response = $this->actingAs($this->owner)->post(route('import.commit', $batch))->assertOk();

    $response->assertSeeInOrder(['BGS-0002', 'Brand new one', 'Sourcing', 'Created'])
        ->assertSeeInOrder(['BGS-0003', 'Brand new two', 'Created'])
        ->assertSeeInOrder(['BGS-0001', 'Already here', 'Updated'])
        ->assertSee(route('tasks.edit', $existing), false);
});

// --- Numbering ---------------------------------------------------------------

test('a file refused for a duplicate takes no numbers: the fixed file gets consecutive ones', function () {
    $refused = runImportValidation(['Tasks' => [dupTaskRow(1, 'One'), dupTaskRow(2, 'one'), dupTaskRow(3, 'Two')]], $this->owner);
    expect(rowsOf($refused, 'Tasks')->pluck('validation_status')->map->value->all())->toBe(['valid', 'error', 'valid']);
    $this->actingAs($this->owner)->post(route('import.commit', $refused))->assertStatus(422);

    $fixed = runImportValidation(['Tasks' => [dupTaskRow(1, 'One'), dupTaskRow(2, 'Two')]], $this->owner);
    app(ImportCommitService::class)->commit($fixed, $this->owner);

    expect(Task::orderBy('id')->get()->map->code->all())->toBe(['BGS-0001', 'BGS-0002']);
});

// --- Review page -------------------------------------------------------------

test('the review page says how many rows already exist and will be skipped', function () {
    app(ImportCommitService::class)->commit(runImportValidation(fullTaskFile(), $this->owner), $this->owner);
    $batch = runImportValidation(fullTaskFile(), $this->owner);

    $this->actingAs($this->owner)->get(route('import.review', $batch))
        ->assertOk()
        ->assertSee('2 rows already exist and will be skipped.')
        ->assertSee('1 row already exists and will be skipped.')
        ->assertSee('1 row has no changes.');
});

// --- Review follow-ups -------------------------------------------------------

test('titles are matched in PHP: any alphabet\'s capitals match, accents never merge into plain letters', function () {
    $uber = Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Über setup', 'priority' => 'medium', 'status' => 'pending']);
    Task::create(['organization_id' => $this->org->id, 'project_id' => $this->project->id, 'department_id' => $this->dept->id, 'title' => 'Resume template', 'priority' => 'medium', 'status' => 'pending']);

    $batch = runImportValidation(['Tasks' => [dupTaskRow(1, 'über setup'), dupTaskRow(2, 'Résumé template')]], $this->owner);
    expect(rowsOf($batch, 'Tasks')->pluck('resolved_action')->map->value->all())->toBe(['update', 'insert']);

    app(ImportCommitService::class)->commit($batch, $this->owner);

    // The commit agrees with the review: Über renamed, Résumé a new task
    // (MySQL's collation alone would have matched it to "Resume template").
    expect(Task::count())->toBe(3)
        ->and($uber->fresh()->title)->toBe('über setup')
        ->and(Task::where('title', 'Résumé template')->exists())->toBeTrue()
        ->and(Task::where('title', 'Resume template')->exists())->toBeTrue();
});

test('a subtask the review showed as already on the task, deleted before the commit, is not created again', function () {
    app(ImportCommitService::class)->commit(runImportValidation(fullTaskFile(), $this->owner), $this->owner);
    $batch = runImportValidation(fullTaskFile(), $this->owner);
    expect(rowsOf($batch, 'Subtasks')->pluck('resolved_action')->map->value->all())->toBe(['no_change', 'no_change']);

    // Removed in the app between the review and the commit.
    Subtask::where('title', 'Check the totals')->delete();

    $summary = app(ImportCommitService::class)->commit($batch, $this->owner);

    expect(Subtask::pluck('title')->all())->toBe(['Check the footer'])
        ->and($summary->countsBySheet['Subtasks'])->toBe(['skipped' => 2]);
});
