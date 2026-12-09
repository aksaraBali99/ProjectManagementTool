<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Per-sheet created/updated/unchanged/synced/skipped counts, the tasks the
 * commit touched (SOL-0026, so the summary can show their codes), plus
 * one-time temp passwords for the post-commit summary screen — the temp
 * passwords are never persisted anywhere after this object is discarded at
 * the end of the request.
 */
class ImportCommitSummary
{
    /** @var array<string, array<string, int>> sheet name => kind => count */
    public array $countsBySheet = [];

    /** @var array<string, string> username => plaintext temp password */
    public array $temporaryPasswords = [];

    /**
     * SOL-0026: task id => what this commit did to it.
     *
     * @var array<int, 'created'|'updated'|'unchanged'>
     */
    public array $tasks = [];

    public function __construct(public readonly ImportBatch $batch) {}

    public function increment(string $sheetName, string $kind): void
    {
        $this->countsBySheet[$sheetName][$kind] ??= 0;
        $this->countsBySheet[$sheetName][$kind]++;
    }

    /**
     * Once per task: created wins over updated, updated over unchanged.
     *
     * @param  'created'|'updated'|'unchanged'  $kind
     */
    public function recordTask(int $taskId, string $kind): void
    {
        $rank = ['unchanged' => 0, 'updated' => 1, 'created' => 2];

        if ($rank[$kind] >= $rank[$this->tasks[$taskId] ?? 'unchanged']) {
            $this->tasks[$taskId] = $kind;
        }
    }

    /**
     * A task the commit changed after its own row was saved (its due date
     * moved out to fit its subtasks). Also moves it from unchanged to
     * updated in the Tasks counts.
     */
    public function markTaskUpdated(int $taskId): void
    {
        if (($this->tasks[$taskId] ?? null) !== 'unchanged') {
            return;
        }

        $this->tasks[$taskId] = 'updated';
        $this->countsBySheet['Tasks']['unchanged']--;
        $this->increment('Tasks', 'updated');
    }

    /**
     * The tasks this commit touched, for the summary page's table: created
     * first, then updated, then unchanged; within each, by company then
     * task number. One query, with what the code and the Project column
     * need loaded. Each model carries its result as import_result.
     *
     * @return Collection<int, Task>
     */
    public function taskModels(): Collection
    {
        if ($this->tasks === []) {
            return collect();
        }

        $order = ['created' => 0, 'updated' => 1, 'unchanged' => 2];

        return Task::withoutGlobalScopes()
            ->whereIn('id', array_keys($this->tasks))
            ->with(['organization:id,code', 'project:id,name'])
            ->get()
            ->each(fn (Task $task) => $task->setAttribute('import_result', $this->tasks[$task->id]))
            ->sortBy([
                fn (Task $a, Task $b) => $order[$a->import_result] <=> $order[$b->import_result],
                fn (Task $a, Task $b) => $a->organization_id <=> $b->organization_id,
                fn (Task $a, Task $b) => $a->task_number <=> $b->task_number,
            ])
            ->values();
    }
}
