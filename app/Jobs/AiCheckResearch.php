<?php

namespace App\Jobs;

use App\Ai\ChatAgent;
use App\Ai\Research;
use App\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Whether the conversation reads like research, as of the customer's message (App\Ai\Research::check()).
 */
class AiCheckResearch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $conversation_id;

    public $thread_id;

    public $tries = 1;

    public $timeout = 300;

    public function __construct($conversation_id, $thread_id)
    {
        $this->onConnection(\Helper::queueConnection('ai'));
        $this->onQueue('ai');
        $this->conversation_id = $conversation_id;
        $this->thread_id = $thread_id;
    }

    public function handle()
    {
        $conversation = Conversation::find($this->conversation_id);
        // The AI agent took it meanwhile: it checks itself.
        if ($conversation && !ChatAgent::handles($conversation)) {
            Research::check($conversation, $this->thread_id);
        }
    }
}
