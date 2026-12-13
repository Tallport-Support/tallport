<?php

namespace Tests\Concerns;

use App\Conversation;
use Illuminate\Support\Str;

/**
 * Writes in a conversation as its composer does (public/js/app/composer.js): sends through the API
 * and previews a reply's translation.
 */
trait ComposesReplies
{
    use CallsJmap;

    /**
     * Sent (Message/send; a reply leaving the status as it is, unless given): the answer for it
     * ({id, nextUrl, toast}, or the refusal).
     */
    protected function sendFromComposer(Conversation $conversation, array $message, $user = null)
    {
        $answer = $this->result('Message/send', ['send' => ['m' => $message + [
            'conversationId' => (string) $conversation->id,
            'kind'           => 'reply',
            'submissionKey'  => (string) Str::uuid(),
            'status'         => (int) $conversation->status,
        ]]], $user);

        return $answer['sent']['m'] ?? $answer['notSent']['m'];
    }

    /**
     * What the composer is given (Composer/get).
     */
    protected function composerFor(Conversation $conversation, $user = null)
    {
        return $this->result('Composer/get', ['ids' => [(string) $conversation->id]], $user)['list'][0] ?? null;
    }

    /**
     * A reply's translation previewed (App\Http\Controllers\AiTranslationsController, posted: html
     * or markdown, savedReplyId): its events, the last one the outcome ({status: ready, html},
     * same, off or error {msg}).
     */
    protected function previewTranslation(Conversation $conversation, array $posted, $user = null)
    {
        $response = $this->actingAs($user ?: $this->agent)->post(route('ai.translations.reply', ['id' => $conversation->id]), $posted);
        if (!str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            return [$response->json()];
        }
        $events = array_filter(explode("\n\n", $response->streamedContent()), fn ($event) => $event !== '');

        return array_values(array_map(function ($event) {
            $this->assertStringStartsWith('data: ', $event);

            return json_decode(substr($event, 6), true);
        }, $events));
    }

    /**
     * The preview's outcome (its last event).
     */
    protected function translationOutcome(Conversation $conversation, array $posted, $user = null)
    {
        $events = $this->previewTranslation($conversation, $posted, $user);

        return end($events);
    }
}
