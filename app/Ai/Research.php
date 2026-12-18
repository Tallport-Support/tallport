<?php

namespace App\Ai;

use App\Ai\Agents\ResearchCheck;
use App\Ai\Agents\TallportAgent;
use App\Conversation;
use App\Jobs\AiCheckResearch;
use App\Thread;

/**
 * Research Warnings (a mailbox's AI page, on by default): whether a conversation reads like research
 * (competitors, reviewers or the press gathering information) rather than a customer with a need of
 * their own, and what it asks that the documentation doesn't publish (Agents\ResearchCheck). Judged
 * again, for the whole conversation, after each customer message; shown to the team only.
 * A person's answer settles it: Genuine hides it for the conversation, Research keeps it and flags
 * the customer's later conversations. While it reads like research, drafts point to the
 * documentation instead of restating it (Agents\ReplyDrafter), and the AI agent hands it over
 * without asking (ChatAgent). In conversations.ai_assistant: {"research": {"level", "signals",
 * "questions", "subjects", "documented", "sensitive", "thread_id", "at", "answer", "answered_by",
 * "answered_at"}}.
 */
class Research
{
    const LEVELS = ['none', 'possible', 'likely'];

    const SIGNALS = [
        'cant_find', 'written_confirmation', 'questionnaire', 'business_internals',
        'many_subjects', 'documented', 'expert_but_lost', 'widening', 'no_own_need',
    ];

    /**
     * The signals that tell research apart from a thorough prospect: "likely" takes two of them,
     * "possible" one, or the others from someone without a need of their own (ResearchCheck).
     */
    const STRONG_SIGNALS = ['cant_find', 'written_confirmation', 'questionnaire', 'business_internals'];

    /**
     * Fewer questions are never research (the unpublished details they ask for still warn).
     */
    const MIN_QUESTIONS = 3;

    const RESEARCH = 'research';

    const GENUINE = 'genuine';

    /**
     * Customer meta: the conversation a person marked as research ({"conversation_id", "number",
     * "user_id", "at"}), which flags the customer's other conversations.
     */
    const META = 'ai_research';

    const MAX_SENSITIVE = 5;

    /**
     * A shorter message without a question mark (a thank-you, an order number) changes nothing.
     */
    const MIN_LENGTH = 100;

    /**
     * The customer wrote: checked once they've finished writing (chats come in pieces). In a
     * conversation the AI agent is asking in, it checks itself (ChatAgent).
     */
    public static function request(Conversation $conversation, Thread $thread)
    {
        if (self::wanted($conversation, $thread) && !ChatAgent::handles($conversation)) {
            AiCheckResearch::dispatch($conversation->id, $thread->id)->delay(now()->addSeconds(ChatAgent::WAIT));
        }
    }

    /**
     * Judge the conversation as of the customer's message $thread_id, while it's still their latest
     * and wasn't judged yet. $context: ConversationContext::build()'s, when the caller has it.
     */
    public static function check(Conversation $conversation, $thread_id, ?array $context = null)
    {
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->where('state', Thread::STATE_PUBLISHED)->orderBy('id', 'desc')->first();
        if (!$thread || $thread->id != $thread_id || !self::wanted($conversation, $thread) || !Settings::withinBudget($conversation->mailbox)
            || (int) (self::data($conversation)['thread_id'] ?? 0) >= $thread->id
        ) {
            return;
        }
        $language = Settings::language($conversation->mailbox);
        try {
            $context = $context ?? ConversationContext::build($conversation, $language);
            $earlier = $conversation->customer_id ? Conversation::where('customer_id', $conversation->customer_id)->where('id', '!=', $conversation->id)
                ->where('state', Conversation::STATE_PUBLISHED)->count() : 0;
            $prompt = $context['prompt']."\n\n".TallportAgent::data('customer_history', ['earlier_conversations' => $earlier]);
            $answer = (new ResearchCheck($language))->recordFor(Usage::FEATURE_RESEARCH, $conversation)->prompt($prompt)->toArray();
        } catch (\Throwable $e) {
            Errors::report($e, 'Research check in conversation #'.$conversation->number.':');

            return;
        }
        $count = fn ($name) => max(0, min(999, (int) ($answer[$name] ?? 0)));
        $signals = array_values(array_intersect(self::SIGNALS, (array) ($answer['signals'] ?? [])));
        $research = [
            'level'      => self::level($answer['level'] ?? null, $signals, $count('questions')),
            'signals'    => $signals,
            'questions'  => $count('questions'),
            'subjects'   => $count('subjects'),
            'documented' => $count('documented'),
            'sensitive'  => array_slice(array_values(array_filter(array_map(fn ($item) => is_string($item) ? mb_substr(trim($item), 0, 100) : '', (array) ($answer['sensitive'] ?? [])), 'strlen')), 0, self::MAX_SENSITIVE),
            'thread_id'  => $thread->id,
            'at'         => now()->toDateTimeString(),
        ];
        Summaries::updateData($conversation, function ($data) use ($research) {
            $saved = (array) ($data['research'] ?? []);
            // A person answered meanwhile, or a newer message was judged.
            if (!empty($saved['answer']) || (int) ($saved['thread_id'] ?? 0) > $research['thread_id']) {
                return null;
            }
            $data['research'] = $research;

            return $data;
        });
    }

    /**
     * The AI's level, held to the rules it is given (STRONG_SIGNALS, MIN_QUESTIONS).
     */
    protected static function level($level, array $signals, $questions)
    {
        $strong = count(array_intersect($signals, self::STRONG_SIGNALS));
        if (!in_array($level, self::LEVELS, true) || $questions < self::MIN_QUESTIONS || (!$strong && !in_array('no_own_need', $signals))) {
            return 'none';
        }

        return $level == 'likely' && $strong < 2 ? 'possible' : $level;
    }

    /**
     * What the team is shown, or null: whether it reads like research ('isResearch': the AI's
     * 'level', a person's 'answer', or 'earlier', the number of the customer's conversation a
     * person marked as research), and the details it asks for that aren't published ('sensitive').
     */
    public static function warning(Conversation $conversation)
    {
        if (!Settings::enabled('research', $conversation->mailbox_cached)) {
            return null;
        }
        $saved = self::data($conversation);
        $answer = $saved['answer'] ?? null;
        if ($answer === self::GENUINE) {
            return null;
        }
        $mark = $conversation->customer ? (array) $conversation->customer->getMeta(self::META, []) : [];
        $earlier = !empty($mark['number']) && (int) ($mark['conversation_id'] ?? 0) !== (int) $conversation->id ? (int) $mark['number'] : null;
        $level = in_array($saved['level'] ?? null, ['possible', 'likely'], true) ? $saved['level'] : null;
        $sensitive = array_values(array_filter((array) ($saved['sensitive'] ?? []), 'is_string'));
        $is_research = $answer === self::RESEARCH || $level || $earlier;
        if (!$is_research && !$sensitive) {
            return null;
        }

        return [
            'isResearch' => (bool) $is_research,
            'level'      => $level,
            'signals'    => $level ? array_values(array_intersect(self::SIGNALS, (array) ($saved['signals'] ?? []))) : [],
            'questions'  => (int) ($saved['questions'] ?? 0),
            'subjects'   => (int) ($saved['subjects'] ?? 0),
            'documented' => (int) ($saved['documented'] ?? 0),
            'sensitive'  => $sensitive,
            'answer'     => $answer,
            'answeredBy' => $answer && !empty($saved['answered_by']) ? (string) $saved['answered_by'] : null,
            'earlier'    => $earlier,
        ];
    }

    /**
     * Whether it reads like research now (warning()): drafts and the AI agent hold back.
     */
    public static function flagged(Conversation $conversation)
    {
        return (bool) (self::warning($conversation)['isResearch'] ?? false);
    }

    /**
     * A person's answer: Research (the customer's later conversations flagged too), Genuine (hidden
     * for the conversation, and the customer's mark gone), or null to take it back. Either answer
     * ends the checks in the conversation; both are kept, to tune the check by.
     */
    public static function answer(Conversation $conversation, $answer, $user)
    {
        $customer = $conversation->customer;
        $mark = $customer ? (array) $customer->getMeta(self::META, []) : [];
        $previous = [];
        Summaries::updateData($conversation, function ($data) use ($answer, $user, $mark, &$previous) {
            $research = (array) ($data['research'] ?? []);
            $previous = $research;
            unset($research['answer'], $research['answered_by'], $research['answered_at'], $research['customer_mark']);
            if ($answer !== null) {
                $research = ['answer' => $answer, 'answered_by' => $user->id, 'answered_at' => now()->toDateTimeString()] + $research;
                // What Genuine takes off the customer, for taking it back.
                if ($answer === self::GENUINE && $mark) {
                    $research['customer_mark'] = $mark;
                }
            }
            $data['research'] = $research;

            return $data;
        });
        if (!$customer) {
            return;
        }
        if ($answer === self::RESEARCH) {
            $customer->setMeta(self::META, ['conversation_id' => $conversation->id, 'number' => $conversation->number, 'user_id' => $user->id, 'at' => now()->toDateTimeString()]);
        } elseif ($answer === self::GENUINE || (int) ($mark['conversation_id'] ?? 0) === (int) $conversation->id) {
            $customer->setMeta(self::META, null);
        }
        if ($answer === null && !empty($previous['customer_mark'])) {
            $customer->setMeta(self::META, $previous['customer_mark']);
        }
        if ($customer->isDirty('meta')) {
            $customer->save();
            // The customer's other conversations show it, or not.
            \App\Inbox\Changes::conversations(Conversation::where('customer_id', $customer->id)->where('id', '!=', $conversation->id)->pluck('id')->all());
        }
    }

    /**
     * An open conversation's (not imported or spam) message from the customer themselves (not an
     * auto-responder's or a bounce) that asks something, the AI set up and this on for the mailbox,
     * and nobody having answered yet.
     */
    protected static function wanted(Conversation $conversation, Thread $thread)
    {
        $text = trim((string) $thread->getBodyAsText());

        return ($conversation->isActive() || $conversation->isPending())
            && !$conversation->imported && !$conversation->isSpam() && $conversation->state == Conversation::STATE_PUBLISHED
            && $thread->type == Thread::TYPE_CUSTOMER && !$thread->isAutoResponder() && !$thread->isBounce()
            && (mb_strlen($text) >= self::MIN_LENGTH || preg_match('/[?？؟¿]/u', $text))
            && Settings::isConfigured() && Settings::enabled('research', $conversation->mailbox)
            && empty(self::data($conversation)['answer']);
    }

    protected static function data(Conversation $conversation)
    {
        return (array) (Summaries::data($conversation)['research'] ?? []);
    }
}
