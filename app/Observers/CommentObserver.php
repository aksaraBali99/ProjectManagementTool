<?php

namespace App\Observers;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Observers\Concerns\TagsImportBatch;
use App\Services\AuditEventNotifier;

/**
 * Extends the same audit pattern to comments, so "comment added" has a
 * real audit_log entry to derive a notification event from (Part B's
 * notification event list is meant to stay consistent with what this
 * audit trail actually captures) — comments weren't in Task/Subtask's
 * original observer scope, but the two systems need the same underlying
 * "did something worth telling people about happen" detection.
 */
class CommentObserver
{
    use TagsImportBatch;

    public function __construct(private readonly AuditEventNotifier $notifier) {}

    public function created(Comment $comment): void
    {
        // SOL-0030: whoever the new comment mentions gets the mention in
        // their bell instead of an in-app "Comment added"; a "Comment added"
        // email still goes (CommentController::store()).
        $this->log($comment, 'comment.created', ['body' => $comment->body], $comment->pendingMentionIds);
    }

    public function updated(Comment $comment): void
    {
        $changes = $comment->getChanges();
        unset($changes['updated_at']);

        if (empty($changes)) {
            return;
        }

        $this->log($comment, 'comment.updated', $changes);
    }

    public function deleted(Comment $comment): void
    {
        $this->log($comment, 'comment.deleted', ['body' => $comment->body]);
    }

    /**
     * @param  list<int>  $inAppExcludeUserIds  people this event's in-app notification leaves out
     */
    private function log(Comment $comment, string $action, array $changes = [], array $inAppExcludeUserIds = []): void
    {
        if (! auth()->check()) {
            return;
        }

        $auditLog = AuditLog::create([
            'organization_id' => $comment->task->organization_id,
            'user_id' => auth()->id(),
            'action' => $action,
            'entity_type' => 'comment',
            'entity_id' => $comment->id,
            'import_batch_id' => $this->currentImportBatchId(),
            'changes' => $this->taggedChanges($changes),
        ]);

        if (! $this->shouldSuppressNotification()) {
            $this->notifier->notify($auditLog, inAppExcludeUserIds: $inAppExcludeUserIds);
        }
    }
}
