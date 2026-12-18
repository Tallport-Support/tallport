<?php

namespace App\Listeners;

use App\Ai\Research;

/**
 * A customer's message: whether the conversation reads like research (App\Ai\Research).
 */
class AiResearchWarning
{
    public function handle($event)
    {
        $thread = $event->thread ?? $event->last_thread ?? null;
        if (!empty($event->conversation) && $thread) {
            Research::request($event->conversation, $thread);
        }
    }
}
