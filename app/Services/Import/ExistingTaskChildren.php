<?php

namespace App\Services\Import;

use Illuminate\Support\Facades\DB;

/**
 * SOL-0026: what a task already has, so re-importing the same file skips
 * the subtasks, documents and comments it already created instead of
 * adding them again. The single place the match rules live, shared by the
 * review (ImportValidator) and the commit (ImportCommitService), so the
 * two can't disagree. All scoped to one parent task:
 *
 * - Subtask: the same title, trimmed, ignoring case.
 * - Task Document: a document attached to the task with the same link,
 *   trimmed and exact. The name isn't part of it: a renamed document is
 *   still the same document.
 * - Task Comment: a comment on the task with the same body, trimmed, by
 *   anyone (a re-import by another admin mustn't duplicate it either).
 *
 * Each lookup is one query for all the given tasks, not one per row. Plain
 * table queries: none of these tables has a global scope or soft deletes.
 */
class ExistingTaskChildren
{
    public static function titleKey(string $title): string
    {
        return mb_strtolower(trim($title));
    }

    public static function linkKey(string $link): string
    {
        return trim($link);
    }

    public static function bodyKey(string $body): string
    {
        return trim($body);
    }

    /**
     * @param  array<int, int>  $taskIds
     * @return array<int, array<string, int>> task id => title key => subtask id
     */
    public static function subtasks(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $byTask = [];
        foreach (DB::table('subtasks')->whereIn('task_id', array_unique($taskIds))->orderBy('id')->get(['id', 'task_id', 'title']) as $subtask) {
            $byTask[$subtask->task_id][self::titleKey($subtask->title)] ??= $subtask->id;
        }

        return $byTask;
    }

    /**
     * @param  array<int, int>  $taskIds
     * @return array<int, array<string, int>> task id => link key => document id
     */
    public static function documents(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }

        $rows = DB::table('task_documents')
            ->join('documents', 'documents.id', '=', 'task_documents.document_id')
            ->whereIn('task_documents.task_id', array_unique($taskIds))
            ->whereNotNull('documents.link')
            ->orderBy('documents.id')
            ->get(['documents.id', 'task_documents.task_id', 'documents.link']);

        $byTask = [];
        foreach ($rows as $row) {
            $byTask[$row->task_id][self::linkKey($row->link)] ??= $row->id;
        }

        return $byTask;
    }

    /**
     * Only comments whose body is one of $bodies are loaded: a task can
     * have thousands of comments, and only the ones the file repeats
     * matter. SQL's TRIM() strips spaces only, not newlines; that's enough:
     * the file's side is already fully trimmed (ImportSpreadsheetParser),
     * comments an earlier import created were stored that way too, and
     * comments posted in the app are HTML, which no plain-text cell
     * matches anyway.
     *
     * @param  array<int, int>  $taskIds
     * @param  array<int, string>  $bodies
     * @return array<int, array<string, int>> task id => body key => comment id
     */
    public static function comments(array $taskIds, array $bodies): array
    {
        $bodyKeys = array_values(array_unique(array_map(self::bodyKey(...), $bodies)));

        if ($taskIds === [] || $bodyKeys === []) {
            return [];
        }

        $rows = DB::table('comments')
            ->whereIn('task_id', array_unique($taskIds))
            ->whereIn(DB::raw('TRIM(body)'), $bodyKeys)
            ->orderBy('id')
            ->get(['id', 'task_id', 'body']);

        $byTask = [];
        foreach ($rows as $row) {
            $byTask[$row->task_id][self::bodyKey($row->body)] ??= $row->id;
        }

        return $byTask;
    }
}
