<?php

namespace App\Jobs;

use App\Ai\QuickTranslation;
use App\Conversation;
use App\Thread;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Quick translations of a conversation's customer messages into a language (App\Ai\QuickTranslation),
 * at once: on the default queue, which the AI's calls don't hold up. The AI's translations follow.
 */
class QuickTranslate implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    /**
     * A language's model is downloaded first, when it's the first time.
     */
    public $timeout = 600;

    public $uniqueFor = 600;

    public $conversation_id;

    public $language;

    public function __construct($conversation_id, $language)
    {
        $this->conversation_id = $conversation_id;
        $this->language = $language;
    }

    public function uniqueId()
    {
        return $this->conversation_id.'-'.$this->language;
    }

    public function handle()
    {
        // The worker runs long: mailbox settings saved since its last job.
        \Option::$cache = [];
        $conversation = Conversation::find($this->conversation_id);
        if (!$conversation) {
            return;
        }
        $threads = QuickTranslation::incoming($conversation, $this->language);
        // Open pages show them in place of "Translating…".
        if ($threads) {
            \App\Events\RealtimeConvNewThread::dispatchSelf(end($threads), ['ai_updated' => true]);
        }
    }

    public static function request(Thread $thread, $language)
    {
        if (QuickTranslation::applies($thread, $language)) {
            self::dispatch($thread->conversation_id, $language);
        }
    }
}
