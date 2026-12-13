<?php

namespace App\Observers;

use App\Conversation;
use App\Thread;

class ThreadObserver
{
    /**
     * Thread created.
     *
     * @param Thread $thread
     */
    public function created(Thread $thread)
    {
        \App\Inbox\Changes::conversations($thread->conversation_id);
        // Update data in conversation
        $conversation = $thread->conversation;

        if (!$conversation) {
            return;
        }

        $now = now()->format('Y-m-d H:i:s');

        if (!in_array($thread->type, [Thread::TYPE_LINEITEM, Thread::TYPE_NOTE]) && $thread->state == Thread::STATE_PUBLISHED) {
            $conversation->threads_count++;
        }
        if (!in_array($thread->type, [Thread::TYPE_CUSTOMER])) {
            $conversation->user_updated_at = $now;
        }
        // Any message, note, assignment or status change (the list's Last Activity).
        if ($thread->state == Thread::STATE_PUBLISHED) {
            $conversation->last_activity_at = $now;
        }
        
        if ((in_array($thread->type, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE]) 
                || ($conversation->isPhone() && in_array($thread->type, [Thread::TYPE_NOTE]))
                // https://github.com/freescout-help-desk/freescout/issues/5105
                // This is not a normal situtaion: email conversation containing just one Note thread.
                || ($conversation->threads_count == 0 && $thread->type == Thread::TYPE_NOTE)
            )
            && $thread->state == Thread::STATE_PUBLISHED
        ) {
            // $conversation->cc = $thread->cc;
            // $conversation->bcc = $thread->bcc;

            $conversation->setLastReplyAt($now, $thread->source_via);
            // Its Date header for an email, else now.
            $conversation->last_sent_at = $thread->sent_at ?: $now;
            // "last_reply_from" may be already set at this stage (by FetchEmails for example).
            $conversation->last_reply_from = $thread->source_via;
        }

        // Update preview.
        if (in_array($thread->type, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE])
            && $thread->state == Thread::STATE_PUBLISHED
            && !$thread->isForward()
            // Otherwise preview is not set when conversation is created
            // outside of the web interface.
            //&& ($conversation->threads_count > 1 || $thread->type == Thread::TYPE_NOTE)
        ) {
            $conversation->setPreview($thread->body);
        }

        $conversation->save();

        // $is_new_conversation = false;
        // if ($conversation->threads_count == 0 
        //     && in_array($thread->type, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE])
        //     && $thread->state == Thread::STATE_PUBLISHED
        // ) {
        //     $is_new_conversation = true;
        // }

        // User threads are created as drafts first.
        // if ($thread->state == Thread::STATE_PUBLISHED) {
        //     \Eventy::action('thread.created', $thread);
        // }

        $notify = function () use ($thread, $conversation) {
            // Real time for user notifications is sent using events.
            if ($thread->type == Thread::TYPE_CUSTOMER
                || ($thread->type == Thread::TYPE_MESSAGE && $thread->state == Thread::STATE_DRAFT)
            ) {
                Conversation::refreshConversations($conversation, $thread);
            }

            \Eventy::action('thread.created', $thread);
        };
        if (\App\Matrix\Matrix::isMatrix($conversation)) {
            \DB::afterCommit($notify);
        } else {
            $notify();
        }

    }

    public function deleted(Thread $thread)
    {
        \App\Inbox\Changes::conversations($thread->conversation_id);
    }

    public function deleting(Thread $thread)
    {
        \Eventy::action('thread.deleting', $thread);
        \App\Incoming\RawSources::deleteByThreadIds([$thread->id]);
    }

    public function updated(Thread $thread)
    {
        // A draft sent: activity now.
        if ($thread->wasChanged('state') && $thread->state == Thread::STATE_PUBLISHED && $thread->conversation_id) {
            \DB::table('conversations')->where('id', $thread->conversation_id)->update(['last_activity_at' => now()]);
        }
        // Sending failed after the message showed as sent: open pages show it (realtime).
        if ($thread->wasChanged('send_status') && $thread->isSendStatusError()) {
            \App\Events\RealtimeConvNewThread::dispatchSelf($thread, ['send_failed' => true]);
        }
        // Its conversation's list row (the local inbox: preview, a draft sent).
        \App\Inbox\Changes::conversations($thread->conversation_id);
        \Eventy::action('thread.updated', $thread);
    }
}
