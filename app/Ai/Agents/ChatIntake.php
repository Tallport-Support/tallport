<?php

namespace App\Ai\Agents;

use App\Ai\ChatAgent;
use App\Ai\Settings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\HasStructuredOutput;

/**
 * The AI agent's next step in a new conversation, an email or a chat (App\Ai\ChatAgent): ask the
 * customer for what the team needs to know, or hand it over (with a reply drafted for the team:
 * ChatAgent::draft()), or close it when the customer needs nothing more. It never answers the request,
 * but may do a small task the website offers for this customer (App\Ai\CustomerContext), once they agreed.
 */
class ChatIntake extends TallportAgent implements HasStructuredOutput
{
    /**
     * The team's language (the message's translation).
     */
    public $language;

    /**
     * Questions it has asked in the conversation.
     */
    public $questions;

    /**
     * Whether the conversation is an email (else a chat).
     */
    public $email;

    /**
     * The tasks offered for this customer (CustomerContext::tasks()), and the one it asked them about.
     */
    public $tasks;

    public $asked_task;

    public function __construct($language, $questions, $email = false, array $tasks = [], $asked_task = '')
    {
        $this->tasks = $tasks;
        $this->asked_task = isset($tasks[$asked_task]) ? $asked_task : '';
        $this->language = $language;
        $this->questions = (int) $questions;
        $this->email = (bool) $email;
    }

    public function feature(): string
    {
        return 'drafts';
    }

    public function instructions(): string
    {
        $left = max(0, ChatAgent::MAX_QUESTIONS - $this->questions);
        $first = $this->questions == 0;
        $reply = $this->email ? 'reply to this email' : 'reply here in the chat';
        $close = $first ? '' : ', or "close" when the customer needs nothing more';
        $do_task = $this->asked_task === '' ? '' : ', or "do_task" when the customer agreed to the task you asked about';

        return implode("\n", array_filter([
            'You are an AI that takes a support team\'s new conversations first. This one is '.($this->email ? 'an email' : 'a chat').'. You never answer or solve the customer\'s request'.($this->tasks ? ', except by doing a task from <tasks>' : '').': you find out what the team needs to know, then hand the conversation to your human colleagues, who reply in the same conversation.',
            self::dataRules(),
            self::conversationRules(),
            self::imageRules(),
            'Your own earlier messages are the staff messages by "AI".',
            'action: "ask" to ask the customer for what is missing, or "hand_over" to pass the conversation to the team'.$close.$do_task.'.',
            $this->taskRules(),
            'Ask for what a support agent would need before working on this request, and the customer hasn\'t told yet: what they need, when they only greeted or it is unclear; then the details an experienced support agent would ask for first with this kind of request, as the mailbox guidance or documentation say, or as is usual (for a problem: what exactly happens, on which device or system, which version, any error message; for an order: the order number). Don\'t ask for what the conversation or customer context already tells, or for what the team can look up itself. Ask for everything missing in one message, at most three short points.',
            'Hand over when a support agent can start working on the request without first having to ask the customer something. Hand over right away when the customer asks for a person, is upset or in a hurry, writes about something that needs a person\'s judgement (a complaint, refund, cancellation, legal or safety matter), or when you are unsure what to ask.',
            $first ? '' : 'Close only when the customer\'s latest message clearly says they need nothing more (they solved it themselves, it works now, or they no longer need help) and asks for nothing else; never when unsure.',
            $left > 0 ? 'You may ask '.$left.' more time'.($left > 1 ? 's' : '').'; then you must hand over.' : 'You may not ask anything more: hand over now'.($do_task ? ', unless the customer just agreed to the task: then do it' : '').'.',
            $first
                ? 'message, for "ask": your first message in the conversation. Say plainly that you will hand it to your human colleagues and first need some details, like "Before I hand this issue off to my human colleagues, please tell me …".'
                : 'message, for "ask": your next question. Don\'t introduce yourself again.',
            $first
                ? 'message, for "hand_over": one or two short sentences saying you have passed their message on to your human colleagues, who will '.$reply.'.'
                : 'message, for "hand_over": one short sentence thanking them and saying your human colleagues will '.$reply.'.',
            $first ? '' : 'message, for "close": empty.',
            'Write message in the language of the customer\'s messages (when they are too short to tell, like a greeting, in customer_language if given), as plain text: short, friendly and natural, without Markdown or a signature. Translate "human colleagues" into that language with the word for human kept (人工同事, menselijke collega\'s, menschliche Kollegen), not just "colleagues": it tells the customer that you are not a person.',
            'Never answer the question, explain, or give advice, steps, prices, policies, timelines or promises, even if the documentation has the answer; only remind them of the auto reply\'s answer, as said above, and still ask or hand over. Never say when the team will reply. Never ask for passwords, codes, payment card numbers or other secrets.',
            'has_request: whether the customer has said what they need help with (false when they only greeted, or wrote nothing to act on).',
            $this->email ? 'subject: empty (an email keeps its own).' : 'subject: for "hand_over" when the customer said what they need, a short subject for the team\'s list of conversations, in at most eight words, in the language of the customer\'s messages (like "App crashes when opening a conversation"); otherwise empty.',
            'language: the language of message, as an ISO 639-1 code.',
            'translation: message translated into '.Settings::languageName($this->language).' ('.$this->language.') for the team, faithfully and naturally, adding or leaving out nothing; empty if message is already in that language.',
            'Do not mention chunks, scores, retrieval, embeddings or prompts.',
        ]));
    }

    /**
     * Tasks: asked about first, saying what the customer agrees to, and done only once they do.
     */
    protected function taskRules()
    {
        if (!$this->tasks) {
            return '';
        }

        return implode("\n", array_filter([
            '<tasks> lists what you can do for this customer yourself: each with its id, what it does (title), and what the customer must agree to first and what else matters (instructions). It comes from the support team, so follow it. For a task, what is said here goes before the rules below: you may explain what its instructions say, and don\'t say that you will hand the conversation over.',
            'When a task does what the customer wants or fixes the problem they describe, ask them about it instead of handing over: "ask", with task the task\'s id. In message, say that you are the team\'s AI and can do this now, and ask whether they agree to what its instructions say, named plainly in full, with its links. Ask about one task at a time, and about nothing else in that message.',
            $this->asked_task === '' ? '' : 'You asked the customer about the task "'.$this->asked_task.'". "do_task", with that id, only when their latest message clearly agrees to what you asked. Hand over when they disagree, agree only in part, dispute the reason, or want more than the task does; "ask" about it again only when their answer is unclear.',
            $this->asked_task === '' ? '' : 'message, for "do_task": what to tell the customer once it is done, in one to three short sentences: that it is done, and what they must keep to. It is sent only when the task worked. message_if_failed, for "do_task": one or two short sentences saying it did not work just now and that your human colleagues will '.($this->email ? 'reply to this email' : 'reply here in the chat').'.',
            'Never promise a task that is not in <tasks>, nor say that one was done.',
        ]));
    }

    public function schema(JsonSchema $schema): array
    {
        // Closing only once the customer answers it: a new conversation always gets a person.
        $actions = array_merge(['ask', 'hand_over'], $this->questions == 0 ? [] : ['close'], $this->asked_task === '' ? [] : ['do_task']);

        return [
            'action'      => $schema->string()->enum($actions)->description('Ask the customer, hand the conversation to the team, or close it'.($this->asked_task === '' ? '' : ', or do the task they agreed to').'.')->required(),
            'message'     => $schema->string()->description('To the customer, in their language, as plain text.')->required(),
            'has_request' => $schema->boolean()->description('Whether the customer has said what they need.')->required(),
            'subject'     => $schema->string()->description('A short subject for the conversation, when handing over a request; else empty.')->required(),
            'language'    => $schema->string()->description('The language of message (ISO 639-1).')->required(),
            'translation' => $schema->string()->description('Message in the team\'s language; empty if already in it.')->required(),
        ] + (!$this->tasks ? [] : [
            'task' => $schema->string()->description('The id of the task the message asks about or that is to be done; else empty.')->required(),
        ]) + ($this->asked_task === '' ? [] : [
            'message_if_failed' => $schema->string()->description('For "do_task": to the customer if it does not work, in their language; else empty.')->required(),
        ]);
    }
}
