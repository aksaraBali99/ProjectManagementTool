<?php

namespace App\Notifications;

use App\Models\AuditLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The email half of a notification-worthy event. ShouldQueue so sending
 * doesn't block the request that triggered it (a task update, a comment
 * post, ...) on an SMTP round-trip — dispatched onto the 'database' queue
 * connection already configured in this app, no Redis needed.
 */
class AuditEventMailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * SOL-0030: who made the change, read when the event happens and
     * queued with the email as a string, so it matches the in-app
     * notification even if they're renamed before the email is sent.
     */
    public readonly string $actorName;

    public function __construct(
        public readonly AuditLog $auditLog,
        public readonly string $eventLabel,
    ) {
        $this->actorName = $auditLog->actorName();
        // SOL-0030: a new comment is saved inside a transaction with its
        // mentions (CommentController::store()); queue the email only once
        // that commits, so a rolled-back comment never sends one.
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        // Looked up once for the subject and the body. task #118 phase 4:
        // it names the task by code and title ("BGS-0012 Fix invoice PDF
        // layout"). This email is queued, so the label is the task's as of
        // sending, not as of the event: a task moved in between shows its
        // new code. SOL-0030: a comment is named by its task alone, so the
        // preview line below is the only place its text appears.
        $entityLabel = $this->auditLog->notificationLabel();
        // SOL-0030: a comment is "Comment by", the rest "Changed by".
        $actorLine = ($this->auditLog->entity_type === 'comment' ? 'Comment by ' : 'Changed by ').$this->actorName;

        $message = (new MailMessage)
            ->subject($this->eventLabel.' by '.$this->actorName.': '.$entityLabel)
            ->line($this->eventLabel)
            ->line($entityLabel)
            ->line($actorLine)
            // SOL-0030: a comment's short preview, not its whole text.
            ->line($this->auditLog->notificationSummary());

        if ($link = $this->auditLog->linkUrl()) {
            $message->action('View task', $link);
        }

        return $message;
    }
}
