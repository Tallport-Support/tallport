<?php

namespace App\Http\Controllers;

use App\Ai\ChatAgent;
use App\Ai\DraftJob;
use App\Ai\Drafts;
use App\Ai\Errors;
use App\Ai\Settings;
use App\Ai\StreamThrottle;
use App\Conversation;

/**
 * AI Assistant reply drafts: asked for in a conversation, and written into the browser as the
 * AI writes them (server-sent events).
 */
class AiDraftsController extends Controller
{
    /**
     * The draft so far is sent at most this often (seconds).
     */
    const STREAM_INTERVAL = 0.1;

    public function store($id)
    {
        $conversation = Conversation::findOrFail($id);
        $user = auth()->user();
        if (!Drafts::allowed($user, $conversation)) {
            abort(403);
        }
        // Not while the AI agent is still asking the customer: it drafts for the team when it hands over.
        if (ChatAgent::handles($conversation)) {
            return response()->json([
                'status' => 'error',
                'msg'    => __('Draft with AI is available once the AI hands this conversation to your team.'),
            ], 409);
        }
        if (Drafts::limitReached($user)) {
            return response()->json([
                'status' => 'error',
                'msg'    => __('You have made the most drafts allowed for today.'),
            ], 429);
        }
        if (!Settings::withinBudget($conversation->mailbox)) {
            return response()->json([
                'status' => 'error',
                'msg'    => __('This mailbox has used its AI tokens for today.'),
            ], 429);
        }
        if (!($draft_job = DraftJob::reserve($user, $conversation))) {
            return response()->json([
                'status' => 'error',
                'msg'    => __('You have made the most drafts allowed for today.'),
            ], 429);
        }

        $language = Settings::language($conversation->mailbox, $user);

        // Events: {"step": each step as it starts (Drafts::draft()), {"draft": the draft so far,
        // "translation": its translation so far, once it's begun}, then the draft and its details
        // ("status": "success"), or the error.
        return response()->stream(function () use ($draft_job, $conversation, $language) {
            // Finished (and kept) also when the user leaves.
            ignore_user_abort(true);
            @set_time_limit(Drafts::TIMEOUT + 30);
            $send = function (array $data) {
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            $throttle = new StreamThrottle(self::STREAM_INTERVAL);
            // The first after 15 s.
            $heartbeat = new StreamThrottle(15);
            $heartbeat->ready();
            try {
                $draft_job->result = Drafts::draft($conversation, $language, function ($draft, $translation = '') use ($send, $throttle) {
                    if (trim($draft) !== '' && $throttle->ready()) {
                        $send(['draft' => $draft] + (trim($translation) !== '' ? ['translation' => $translation] : []));
                    }
                }, microtime(true) + Drafts::TIMEOUT, function ($step) use ($send, $heartbeat) {
                    // While the model reasons nothing is written: a comment now and then keeps the
                    // connection open (proxies close quiet ones); the browser ignores it.
                    if ($step != 'activity') {
                        $send(['step' => $step]);
                    } elseif ($heartbeat->ready()) {
                        echo ": keep-alive\n\n";
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                        flush();
                    }
                });
                $draft_job->status = DraftJob::STATUS_COMPLETED;
            } catch (\Throwable $e) {
                $draft_job->status = DraftJob::STATUS_FAILED;
                $draft_job->error_type = get_class($e);
                $draft_job->error_message = __('Could not draft a reply.');
                $draft_job->error_detail = __('ID').': '.Errors::report($e, 'Draft for conversation #'.$draft_job->conversation_id.':');
            }
            $draft_job->completed_at = now();
            // Save only while the conversation and this draft's link still exist.
            // Deletion may have happened even before this row was inserted.
            $saved = DraftJob::whereKey($draft_job->id)->where('status', DraftJob::STATUS_RUNNING)->where('conversation_id', $conversation->id)
                ->whereIn('conversation_id', Conversation::whereKey($conversation->id)->select('id'))
                ->update($draft_job->getDirty());
            if (!$saved) {
                if (DraftJob::whereKey($draft_job->id)->where('status', DraftJob::STATUS_FAILED)->exists()) {
                    $draft_job->refresh();
                } else {
                    DraftJob::forgetConversations([$conversation->id]);
                }
            }

            $send($draft_job->status == DraftJob::STATUS_COMPLETED
                ? ['status' => 'success', 'draft_status' => $draft_job->status] + (array) $draft_job->result
                : ['status' => 'error', 'draft_status' => $draft_job->status, 'msg' => $draft_job->error_message, 'detail' => $draft_job->error_detail]);
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
