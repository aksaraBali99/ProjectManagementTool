<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Task;
use App\Models\User;
use App\Notifications\MentionedInCommentNotification;
use App\Policies\CommentPolicy;
use App\Support\RichText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CommentController extends Controller
{
    public function index(Task $task): JsonResponse
    {
        Gate::authorize('view', $task);

        // A single flat fetch of every comment on this task — both
        // top-level and replies live in the same table/query. Grouping
        // (top-level + its replies nested underneath) happens client-side
        // in _comments.blade.php's syncComments(), same as the initial
        // page load groups the same shape server-side in the Blade
        // partial — current volume is small enough that this doesn't need
        // a more complex query strategy.
        $comments = $task->comments()->with(['user', 'mentionedUsers', 'reactions.user'])->orderBy('created_at')->get();

        // The org/permission part of CommentPolicy::update()'s rule is the
        // SAME for every comment on this task (they all belong to the same
        // organization) — computed once here, rather than via
        // Gate::allows('update', $comment) freshly for every comment/reply,
        // which re-ran isSuperAdmin()/isOwner()/hasPermission() (each its
        // own query) once per row. That was a real N+1, surfaced by task
        // #70 phase 4's own query-count regression test on this endpoint.
        // See CommentPolicy::canEditOwnComments()'s own docblock for why
        // this isn't cached on User itself instead.
        $user = auth()->user();
        // task #123: CommentPolicy::create() is canEditOwnComments() plus the
        // deactivated-task refusal, so on a deactivated task no comment is
        // offered for editing or deleting either.
        $canEditOwnComments = Gate::forUser($user)->allows('create', [Comment::class, $task]);
        $isSuperAdminOrOwner = $user->isSuperAdmin() || $user->isOwner();

        return response()->json([
            'comments' => $comments->map(fn (Comment $comment) => [
                'id' => $comment->id,
                'parent_comment_id' => $comment->parent_comment_id,
                'body' => $comment->body,
                'body_html' => RichText::toHtml($comment->body),
                'body_hash' => md5($comment->body),
                'user_id' => $comment->user_id,
                'user_name' => $comment->user->name,
                'user_initials' => $comment->user->initials(),
                'user_avatar_bg' => $comment->user->avatarBackground(),
                'user_avatar_text' => $comment->user->avatarText(),
                'created_at' => $comment->created_at->format('M j, Y g:ia'),
                'can_edit' => $canEditOwnComments && ($isSuperAdminOrOwner || $comment->user_id === $user->id),
                'mentioned_users' => $this->mentionedUsersPayload($comment),
                'reactions' => $comment->reactionSummary(auth()->id()),
                'reactions_hash' => $comment->reactionsHash(auth()->id()),
            ])->values(),
        ]);
    }

    public function store(Request $request, Task $task): JsonResponse
    {
        // Two separate rules: can this user see this specific task at all,
        // and may they comment in its organization (add_edit_own_comment).
        // TC-55: the second used to be a no-op — see CommentPolicy@create.
        Gate::authorize('view', $task);
        Gate::authorize('create', [Comment::class, $task]);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.Comment::MAX_BODY_LENGTH],
            'mentioned_user_ids' => ['sometimes', 'array'],
            'mentioned_user_ids.*' => ['integer'],
            // The comment the "Reply" action was actually clicked on -
            // top-level or itself a reply, either is valid input here.
            // resolveParentCommentId() re-parents it to the top-level
            // ancestor for storage (see that method's own docblock for
            // why).
            'parent_comment_id' => ['nullable', 'integer', 'exists:comments,id'],
        ], [
            // task #122: the same message as cleanBody(), however the
            // request is refused.
            'body.max' => Comment::TOO_LONG_MESSAGE,
        ]);

        $parentCommentId = $this->resolveParentCommentId($task, $data['parent_comment_id'] ?? null);
        $body = $this->cleanBody($data['body']);

        // The auto-mention itself (inserting "@Name " and deciding
        // whether it's still there at submit time) is entirely the
        // client's doing now — see openReplyCompose() in
        // tasks/_comments.blade.php, which pre-fills the reply editor
        // with a real, removable mention of whoever's comment was
        // clicked. That's what gives the user actual freedom to delete
        // it before posting: this endpoint never re-adds or second-
        // guesses what mentioned_user_ids says, for a reply or a
        // top-level comment alike - both go through the exact same
        // syncMentions() call below.
        //
        // SOL-0030: the mentions are worked out before saving, so the
        // comment's own "Comment added" notification (sent as it's saved,
        // by CommentObserver) leaves them out of the bell: a mentioned
        // person gets one in-app notification, the mention, not both. The
        // save and the mentions are one transaction, so they can't end up
        // with neither; the queued email waits for the commit
        // (AuditEventMailNotification::afterCommit()).
        $mentionIds = $this->eligibleMentionIds($task, $data['mentioned_user_ids'] ?? [], auth()->id(), auth()->user());

        $comment = DB::transaction(function () use ($task, $parentCommentId, $body, $mentionIds) {
            $comment = $task->comments()->make([
                'user_id' => auth()->id(),
                'parent_comment_id' => $parentCommentId,
                'body' => $body,
            ]);
            $comment->pendingMentionIds = $mentionIds;
            $comment->save();

            $this->syncMentions($comment, $task, $mentionIds, auth()->user());

            return $comment;
        });

        return response()->json([
            'comment' => [
                'id' => $comment->id,
                'parent_comment_id' => $comment->parent_comment_id,
                'body' => $comment->body,
                'body_html' => RichText::toHtml($comment->body),
                'body_hash' => md5($comment->body),
                'user_id' => $comment->user_id,
                'user_name' => auth()->user()->name,
                'user_initials' => auth()->user()->initials(),
                'user_avatar_bg' => auth()->user()->avatarBackground(),
                'user_avatar_text' => auth()->user()->avatarText(),
                'created_at' => $comment->created_at->format('M j, Y g:ia'),
                'mentioned_users' => $this->mentionedUsersPayload($comment),
                // Always empty for a comment created THIS request — nobody
                // could have reacted yet — but computed the same way as
                // everywhere else rather than hardcoded, so this can never
                // drift from reactionSummary()'s actual shape.
                'reactions' => $comment->reactionSummary(auth()->id()),
                'reactions_hash' => $comment->reactionsHash(auth()->id()),
            ],
        ], 201);
    }

    public function update(Request $request, Comment $comment): JsonResponse
    {
        Gate::authorize('update', $comment);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.Comment::MAX_BODY_LENGTH],
            'mentioned_user_ids' => ['sometimes', 'array'],
            'mentioned_user_ids.*' => ['integer'],
        ], [
            // task #122: the same message as cleanBody(), however the
            // request is refused.
            'body.max' => Comment::TOO_LONG_MESSAGE,
        ]);

        $comment->update(['body' => $this->cleanBody($data['body'])]);

        $this->syncMentions(
            $comment,
            $comment->task,
            $this->eligibleMentionIds($comment->task, $data['mentioned_user_ids'] ?? [], $comment->user_id, auth()->user()),
            auth()->user(),
        );

        return response()->json(['comment' => [
            'id' => $comment->id,
            'body' => $comment->body,
            'body_html' => RichText::toHtml($comment->body),
            'body_hash' => md5($comment->body),
            'mentioned_users' => $this->mentionedUsersPayload($comment),
            'reactions' => $comment->reactionSummary(auth()->id()),
            'reactions_hash' => $comment->reactionsHash(auth()->id()),
        ]]);
    }

    public function destroy(Comment $comment): JsonResponse
    {
        Gate::authorize('delete', $comment);

        $comment->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Threading is always genuinely flat/one-level in storage, no matter
     * which comment the "Reply" action was clicked on — matching Jira's
     * real behavior. The clicked comment can be a top-level comment OR
     * itself a reply; either way this re-parents the new comment to the
     * ORIGINAL top-level ancestor for storage (a reply's own
     * parent_comment_id is always already that ancestor, by this same
     * invariant, so one hop up is always enough — never recurses).
     */
    private function resolveParentCommentId(Task $task, ?int $clickedCommentId): ?int
    {
        if ($clickedCommentId === null) {
            return null;
        }

        $clicked = Comment::find($clickedCommentId);

        if (! $clicked || $clicked->task_id !== $task->id) {
            throw ValidationException::withMessages(['parent_comment_id' => 'You can only reply to a comment on this task.']);
        }

        return $clicked->parent_comment_id ?? $clicked->id;
    }

    /**
     * Comment bodies arrive as editor HTML (or plain text from older
     * clients), cleaned here by RichText::normalize(). task #122: there's
     * no limit on the visible text any more, only the safety cap on the
     * cleaned HTML (Comment::MAX_BODY_LENGTH, the same number the raw
     * request rule uses), so a crafted request can't store an unbounded
     * blob. Blank content (including the editor's empty "<p></p>") counts
     * as missing.
     */
    private function cleanBody(string $raw): string
    {
        $body = RichText::normalize($raw);

        if ($body === null) {
            throw ValidationException::withMessages(['body' => 'The body field is required.']);
        }

        // task #122: no visible-text limit any more, only the safety cap on
        // the stored HTML (Comment::MAX_BODY_LENGTH).
        if (mb_strlen($body) > Comment::MAX_BODY_LENGTH) {
            throw ValidationException::withMessages(['body' => Comment::TOO_LONG_MESSAGE]);
        }

        return $body;
    }

    /**
     * Syncs the pivot to $eligibleIds (already filtered by
     * eligibleMentionIds(), by both callers) and notifies only newly
     * attached rows. sync()'s 'attached' list is what makes "mention the
     * same person twice" and "re-save an unchanged mention on edit" both
     * notify at most once — a dedupe already handled by the pivot itself,
     * not something this method needs to track separately.
     *
     * $actor is whoever is saving the comment: its author when posting,
     * but possibly an owner or super admin editing someone else's comment
     * (CommentPolicy::update()). SOL-0030: the notification names them,
     * and carries the comment's short preview.
     *
     * @param  list<int>  $eligibleIds
     */
    private function syncMentions(Comment $comment, Task $task, array $eligibleIds, User $actor): void
    {
        $result = $comment->mentionedUsers()->sync($eligibleIds);

        if (empty($result['attached'])) {
            return;
        }

        $preview = AuditLog::commentPreview($comment->body);

        User::whereIn('id', $result['attached'])->get()->each(
            fn (User $user) => $user->notify(new MentionedInCommentNotification($task, $actor, $preview))
        );
    }

    /**
     * Validates the submitted mention IDs against who's actually eligible
     * for this task — Task::viewableUsers(), the exact set of people who
     * could pass TaskPolicy::view() for this task, NOT the broader
     * project_staff/project_clients "assignable to this project" set
     * ValidatesTaskAssignment answers. Those two used to be treated as
     * the same thing here, which was a real permission leak: a staff
     * member attached to the project but lacking department access to
     * this specific task could be mentioned into (and notified about) a
     * task they can't actually open. Neither the comment's author nor
     * $actor, whoever is saving it (SOL-0030), is ever mentioned.
     *
     * SOL-0030: split out of syncMentions() so store() can know who will
     * be mentioned before the comment is saved.
     *
     * @param  array<int, mixed>  $mentionedIds
     * @return list<int>
     */
    private function eligibleMentionIds(Task $task, array $mentionedIds, int $authorId, User $actor): array
    {
        $viewableUserIds = $task->viewableUsers()->pluck('id')->all();

        return collect($mentionedIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->filter(fn ($id) => $id !== $authorId && $id !== $actor->id && in_array($id, $viewableUserIds, true))
            ->values()
            ->all();
    }

    /**
     * task #70 phase 3: the {id, name} shape mention-highlight.js needs to
     * know WHICH "@Name" occurrences in a rendered comment body are real
     * mentions worth highlighting — read straight off the same
     * Comment::mentionedUsers() pivot syncMentions() above already
     * maintains, not re-derived from the text. index() eager-loads this
     * relation across the whole collection (no N+1 there); store()/
     * update() each touch a single comment, so a lazy-load here is one
     * extra query for one row, not a pattern that scales with comment
     * count.
     */
    private function mentionedUsersPayload(Comment $comment): array
    {
        return $comment->mentionedUsers->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
        ])->values()->all();
    }
}
