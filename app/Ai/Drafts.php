<?php

namespace App\Ai;

use App\Ai\Agents\ReplyDrafter;
use App\Conversation;
use App\Thread;

/**
 * Reply drafts in the customer's language, using the shared conversation context.
 */
class Drafts
{
    /**
     * Seconds a draft may take, its documentation and customer details included.
     */
    const TIMEOUT = 240;

    /**
     * The newest messages a draft is made from.
     */
    const MAX_THREADS = ConversationContext::MAX_MESSAGES;

    const MAX_THREAD_CHARS = ConversationContext::MAX_MESSAGE_CHARS;

    const MAX_DOCUMENT_CHARS = ConversationContext::MAX_DOCUMENT_CHARS;

    /**
     * Searches of the documentation the AI may ask for when it lacks the answer.
     */
    const MAX_SEARCHES = 3;

    /**
     * Whether a user can draft replies in a conversation (now).
     */
    public static function allowed($user, Conversation $conversation)
    {
        return $user
            && Settings::isConfigured()
            && Settings::enabled('drafts', $conversation->mailbox)
            && Settings::draftsPerDay($user) > 0
            && $user->can('view', $conversation);
    }

    public static function limitReached($user)
    {
        return DraftJob::countToday($user) >= Settings::draftsPerDay($user);
    }

    /**
     * Make a draft. $language: the language the user reads its translation in. $on_draft: the
     * draft so far (Markdown), as it's written, and its translation so far. $on_step: each step as
     * it starts ('documentation', 'customer_context', 'thinking': the model until it writes).
     */
    public static function draft(Conversation $conversation, $language, ?callable $on_draft = null, ?float $deadline = null, ?callable $on_step = null)
    {
        $deadline = $deadline ?? microtime(true) + self::TIMEOUT;
        $context = ConversationContext::build($conversation, $language, false, null, $deadline, null, $on_step);
        if ($on_step) {
            $on_step('thinking');
        }
        $images = ConversationContext::images($context);
        $research = Research::flagged($conversation);
        $ask = function ($can_search) use ($language, $conversation, &$context, $images, $on_draft, $deadline, $on_step, $research) {
            return (new ReplyDrafter($language, $can_search, $research))->recordFor(Usage::FEATURE_DRAFT, $conversation)->withImages($images)->streamJson(
                $context['prompt'], $on_draft ? fn ($answer) => $on_draft((string) ($answer['draft'] ?? ''), (string) ($answer['translation'] ?? '')) : null, $deadline,
                $on_step ? fn () => $on_step('activity') : null
            )[0];
        };
        $answer = $ask(Document::where('mailbox_id', $conversation->mailbox_id)->where('enabled', true)->exists());

        // The documentation found with the customer's words doesn't have the answer: what the AI
        // searches for instead, and the draft made with that (once).
        $searches = array_slice(array_filter(array_map(fn ($search) => mb_substr(trim($search), 0, 200), $answer['searches'] ?? []), 'strlen'), 0, self::MAX_SEARCHES);
        if ($searches && trim($answer['draft']) === '') {
            if ($on_step) {
                $on_step('documentation');
            }
            $found = ConversationContext::searchAgain($conversation, $context, $searches, $deadline);
            if ($found) {
                $context = $found;
                if ($on_step) {
                    $on_step('thinking');
                }
                try {
                    $answer = $ask(false);
                } catch (\Throwable $e) {
                    // The first answer still says what's missing.
                    Errors::report($e, 'Draft after searching again for conversation #'.$conversation->number.':');
                }
            }
        }

        return [
            'draft'                   => trim((string) ($answer['draft'] ?? '')),
            'translation'             => trim((string) ($answer['translation'] ?? '')),
            'translation_language'    => $language,
            'language'                => (string) ($answer['language'] ?? ''),
            'confidence'              => in_array($answer['confidence'] ?? null, ['low', 'medium', 'high']) ? $answer['confidence'] : 'low',
            'documentation_urls'      => array_values(array_filter(array_filter((array) ($answer['documentation_urls'] ?? []), 'is_string'), [Document::class, 'isHttpUrl'])),
            'staff_notes'             => array_values(array_map('strval', array_filter((array) ($answer['staff_notes'] ?? []), 'is_scalar'))),
            'retrieved_documents'     => $context['documentation']['chunks'],
            'documentation_status'    => $context['documentation']['status'],
            'customer_context_status' => $context['customer_context']['status'],
        ];
    }

    /**
     * A reply sent translated, or made from a draft, keeps the agent's version (HTML, its
     * images too), shown with it.
     */
    public static function keepTranslation(Thread $thread, $request)
    {
        $translation = trim((string) $request->input('ai_draft_translation', ''));
        $language = (string) $request->input('ai_draft_translation_language', '');
        if ($thread->type != Thread::TYPE_MESSAGE || $translation === '' || !Settings::isLanguage($language)) {
            return;
        }
        $data = Summaries::data($thread);
        $data['translations'][$language] = mb_substr($translation, 0, 20000);
        $data['html'] = array_values(array_unique(array_merge((array) ($data['html'] ?? []), [$language])));
        // The agent's own version (written, or read in the draft): shown as the message, the
        // version sent beside it (App\Jmap\Types\Messages::translation()).
        $data['written_in'] = $language;
        $data['sent_in'] = $data['sent_in'] ?? ChatTranslation::customerLanguage($thread->conversation);
        $thread->ai_assistant = json_encode($data, JSON_UNESCAPED_UNICODE);
        $thread->ai_assistant_updated_at = now();
    }
}
