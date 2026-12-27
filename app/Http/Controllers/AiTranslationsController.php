<?php

namespace App\Http\Controllers;

use App\Ai\ChatTranslation;
use App\Ai\StreamThrottle;
use App\Conversation;
use Illuminate\Http\Request;

/**
 * A reply's translation for the customer (App\Ai\ChatTranslation), previewed in the composer before
 * it's sent (public/js/app/composer.js): written into the browser as the AI writes it (server-sent
 * events).
 */
class AiTranslationsController extends Controller
{
    /**
     * The translation so far is sent at most this often (seconds).
     */
    const STREAM_INTERVAL = 0.1;

    /**
     * Events: {"quick": html} first where there's a quick translation (App\Ai\QuickTranslation: shown
     * while the AI translates, and sent when it can't), {"translation": so far}, then {"status": "ready", "html"}, "same" (in the customer's
     * language already, or a saved reply sent as written: sent as it is), "off" (not translated:
     * the customer's language changed) or "error" ({"msg"}). Posted: html, or markdown (a Markdown
     * reply), and savedReplyId.
     */
    public function reply(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $user = auth()->user();
        if (!$user->can('view', $conversation)) {
            abort(403);
        }
        $html = $request->filled('markdown')
            ? \App\Misc\Markdown::toHtml((string) $request->input('markdown'), $conversation->editorFormats())
            : (string) $request->input('html', '');
        if (!ChatTranslation::needed($conversation, $user)) {
            return response()->json(['status' => 'off']);
        }
        if (trim(str_replace('&nbsp;', ' ', strip_tags($html, '<img>'))) === '') {
            return response()->json(['status' => 'error', 'msg' => __('Please enter a message')], 422);
        }
        if (self::savedReplyAsWritten($conversation, $html, $request->input('savedReplyId'), $user)) {
            return response()->json(['status' => 'same']);
        }

        return response()->stream(function () use ($conversation, $html, $user) {
            @set_time_limit(180);
            $send = function (array $data) {
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            $quick = \App\Ai\QuickTranslation::reply($conversation, $html, $user);
            if ($quick !== null) {
                $send(['quick' => safe_raw_html($quick)]);
            }
            $throttle = new StreamThrottle(self::STREAM_INTERVAL);
            try {
                $result = ChatTranslation::translateReply($conversation, $html, $user, function ($translation) use ($send, $throttle) {
                    if (trim($translation) !== '' && $throttle->ready()) {
                        // A tag still being written is left out.
                        $send(['translation' => safe_raw_html(preg_replace('/<[^>]*$/', '', $translation))]);
                    }
                });
            } catch (\Throwable $e) {
                $error = $e->getMessage() === __('This mailbox has used its AI tokens for today.')
                    ? $e->getMessage()
                    : \App\Ai\Errors::message($e, 'Translation of a reply in conversation '.$conversation->id.':', \App\Ai\Errors::unavailable($e) ? __('The AI isn’t answering right now') : null);
                $send(['status' => 'error', 'msg' => $error]);

                return;
            }
            $send(!empty($result['same']) ? ['status' => 'same'] : ['status' => 'ready', 'html' => safe_raw_html($result['html'])]);
        }, 200, [
            'Content-Type'      => 'text/event-stream',
            'Cache-Control'     => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * A saved reply that's sent as written (its Don't Translate: one already in several languages)
     * was inserted, and its text is still in the reply. Changed, it's translated as any reply.
     */
    protected static function savedReplyAsWritten(Conversation $conversation, $html, $saved_reply_id, $user)
    {
        $saved_reply = is_scalar($saved_reply_id) && ctype_digit((string) $saved_reply_id) ? \App\SavedReply::find((int) $saved_reply_id) : null;
        if (!$saved_reply || !$saved_reply->as_written) {
            return false;
        }
        // Its words, whatever the editor made of the formatting.
        $words = fn ($html) => mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', \Helper::htmlToText((string) $html)));
        $text = $words($saved_reply->render($conversation->mailbox, $user, $conversation));

        return $text !== '' && str_contains($words($html), $text);
    }
}
