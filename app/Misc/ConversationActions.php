<?php

namespace App\Misc;

use App\Conversation;
use App\Follower;
use App\Thread;

/**
 * What a user does to a conversation that the API (App\Jmap\Types) shares with the app: follow it,
 * edit a message, delete a note and send a failed reply again; and where a reply takes the user.
 *
 * Each returns msg (an error), or status success with redirect_url or
 * msg_success where the action has them.
 */
class ConversationActions
{
    public static function follow($conversation, $user, $follow = true)
    {
        if (!$conversation) {
            return ['msg' => __('Conversation not found')];
        }
        if (!$user->can('view', $conversation)) {
            return ['msg' => __('Not enough permissions')];
        }

        if ($follow) {
            $user->followConversation($conversation->id);
        } else {
            $follower = Follower::where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->first();
            if ($follower) {
                $follower->delete();
            }
        }

        return ['status' => 'success', 'msg_success' => $follow ? __('Following') : __('Unfollowed')];
    }

    /**
     * Changes a message's body, keeping the original.
     */
    public static function editThread($thread, $body, $user)
    {
        if (!$thread) {
            return ['msg' => __('Thread not found')];
        }
        if (!$user->can('edit', $thread)) {
            return ['msg' => __('Not enough permissions')];
        }

        if (!$thread->body_original) {
            $thread->body_original = $thread->body;
        }
        // Edited as it was written: in Markdown (the body rendered from it), or in rich text.
        if ($thread->body_markdown !== null) {
            $thread->body_markdown = (string) $body;
            $body = \App\Misc\Markdown::toHtml($body, $thread->type == Thread::TYPE_NOTE ? null : $thread->conversation->editorFormats());
        }
        $thread->body = $body;
        $thread->edited_by_user_id = $user->id;
        $thread->edited_at = date('Y-m-d H:i:s');
        $clean_body = $thread->getCleanBody();

        if (!strip_tags($clean_body)) {
            return ['msg' => __('Message cannot be empty')];
        }

        // Update the preview for the conversation if needed.
        $last_thread = $thread->conversation->getLastThread([Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE]);
        if ($last_thread && $last_thread->id == $thread->id) {
            $thread->conversation->setPreview($thread->body);
            $thread->conversation->save();
        }
        $thread->save();

        return ['status' => 'success', 'body' => $clean_body];
    }

    public static function deleteNote($thread, $user)
    {
        if (!$thread || !$thread->isNote()) {
            return ['msg' => __('Thread not found')];
        }
        if (!$user->can('delete', $thread)) {
            return ['msg' => __('Not enough permissions')];
        }

        $thread->deleteThread();

        return ['status' => 'success'];
    }

    /**
     * Sends a reply that failed to send again.
     */
    public static function retrySend($thread, $user)
    {
        if (!$thread) {
            return ['msg' => __('Thread not found')];
        }
        if (!$user->can('view', $thread->conversation)) {
            return ['msg' => __('Not enough permissions')];
        }

        if ($thread->conversation->isChatUnavailable()) {
            return ['msg' => ChatConversations::unavailableMessage()];
        }

        $job_id = $thread->getFailedJobId();
        if (!$job_id && !$thread->canRetrySend()) {
            return [];
        }

        // Not sent yet: the job skips replies already accepted.
        $thread->send_status = null;
        $thread->updateSendStatusData(['msg' => '']);
        $thread->save();

        if ($job_id) {
            \App\FailedJob::retry($job_id);
        } else {
            // Never queued, or its failed job has been cleaned up.
            (new \App\Listeners\SendReplyToCustomer())->handle(new \App\Events\UserReplied($thread->conversation, $thread));
        }

        return ['status' => 'success'];
    }

    /**
     * Where the user goes after replying to or changing a conversation. It's decided before
     * the change, while the conversation is still in its folder: the closure returned gives
     * the URL once the change is made. When the conversation left the folder the user is in,
     * they stay in the conversation or in the folder, at its next active conversation (their
     * preference, users.stay_in_conversation); else they stay on it. A new conversation: it,
     * or its folder.
     */
    public static function redirect($conversation, $user, $is_create = false)
    {
        $stay_in_conversation = (bool) $user->stay_in_conversation;

        if ($is_create) {
            return fn () => $stay_in_conversation ? $conversation->url() : \App\Misc\Sidebar::folderUrl($conversation->folder, $conversation->mailbox_id);
        }

        $folder = \App\Misc\Sidebar::conversationFolder($conversation, $user) ?: $conversation->folder;
        $next_url = null;
        if (!$stay_in_conversation) {
            $next = $conversation->getNearby('next', $folder->id, Conversation::STATUS_ACTIVE, true);
            $next_url = $next ? $next->url() : \App\Misc\Sidebar::folderUrl($folder, $conversation->mailbox_id);
        }

        return function () use ($conversation, $user, $folder, $next_url) {
            $moved = \App\Misc\Sidebar::conversationFolder($conversation->fresh() ?: $conversation, $user)?->id != $folder->id;
            if ($next_url && $moved) {
                return $next_url;
            }

            return $conversation->url();
        };
    }
}
