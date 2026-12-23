<?php

namespace App\Jmap\Types;

use App\Ai\ChatAgent;
use App\Ai\ChatTranslation;
use App\Ai\Drafts;
use App\Ai\Settings as AiSettings;
use App\Conversation;
use App\KbArticle;
use App\Http\Controllers\AttachmentsController;
use App\Http\Controllers\ConversationsController;
use App\Jmap\MethodError;
use App\Mailbox;
use App\Misc\ChatConversations;
use App\SavedReply;
use App\Thread;

/**
 * What the composer needs to write in a conversation (its ID is the conversation's): who a reply
 * goes to and comes from, the status and assignee it leaves by default and the choices, the
 * formatting allowed, the reply's translation, AI drafts, saved replies and articles to insert.
 * Read when the composer opens: not synced, so there is no Composer/changes.
 *
 * A new conversation's composer is "new-" and its mailbox's ID; a draft conversation's (a new one
 * saved) is its ID, with the draft as written (draft).
 */
class Composers extends Type
{
    const PROPERTIES = [
        'id', 'mailboxId', 'chat', 'chatUnavailable', 'to', 'toDefault', 'toLabel', 'cc', 'from', 'fromDefault',
        'status', 'assigneeId', 'statuses', 'assignees', 'markdown', 'formats', 'translation', 'aiDrafts', 'aiAgentAsking', 'aiLanguage',
        'handoverDraft', 'savedReplies', 'canSaveReplies', 'template', 'articles', 'attachmentPhrases', 'customerName',
        'history', 'draft',
    ];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $conversations = new Conversations($this->user);
        $numbers = array_filter($ids, fn ($id) => ctype_digit($id));
        $found = $numbers ? $conversations->visible(Conversation::whereIn('id', $numbers))->with(['mailbox', 'customer'])->get() : collect();

        $objects = [];
        foreach ($found as $conversation) {
            $objects[$conversation->id] = $conversation->state == Conversation::STATE_DRAFT
                ? $this->newObject($conversation->mailbox, $conversation)
                : $this->object($conversation);
        }
        foreach ($ids as $id) {
            $mailbox = preg_match('/^new-(\d+)$/', $id, $match) ? Mailbox::find((int) $match[1]) : null;
            if ($mailbox && $this->user->can('view', $mailbox)) {
                $objects[$id] = $this->newObject($mailbox);
            }
        }

        return $this->found($objects, $ids, $properties, $conversations->state());
    }

    /**
     * What a new conversation's address asks it to start with (js/app/new.js): to (addresses, with
     * commas), subject and body, made safe; or, from a message (messageId), its conversation's subject
     * and its text, whom a forwarded one is from, and its files. Nothing is copied yet: a file says which
     * one it copies (copyOf, Message/copyAttachments). conversationId is the message's: null for one
     * the user doesn't see, which gives nothing to start with.
     */
    public function prefill(array $arguments)
    {
        foreach (['to', 'subject', 'body', 'messageId'] as $name) {
            if (!is_string($arguments[$name] ?? '')) {
                throw new MethodError('invalidArguments', $name.' is text.');
            }
        }
        $id = $arguments['messageId'] ?? '';
        $thread = ctype_digit($id) ? Thread::find((int) $id) : null;
        if ($thread && !$this->user->can('view', $thread->conversation)) {
            $thread = null;
        }
        $to = array_filter(array_map(fn ($email) => \App\Email::sanitizeEmail($email), explode(',', $arguments['to'] ?? '')));
        $subject = trim($arguments['subject'] ?? '');
        $body = (string) ($arguments['body'] ?? '');
        $attachments = [];
        if ($thread) {
            $subject = (string) preg_replace('/^Fwd:/i', 'Re: ', (string) $thread->conversation->subject);
            $body = (string) $thread->body;
            // A forwarded message: to whom it's from.
            if (!$to && preg_match_all("/From:[^<\n]+<([^<\n]+)>/m", html_entity_decode(strip_tags($body)), $match)) {
                $to = array_slice(array_filter($match[1], fn ($email) => \MailHelper::validateEmail($email)), 0, 1);
            }
            foreach ($thread->attachments as $attachment) {
                $attachments[] = ['id' => 'copy-'.$attachment->id, 'copyOf' => (string) $attachment->id]
                    + Messages::composerAttachment($attachment, (bool) $attachment->embedded);
            }
        }

        return [
            'to'             => array_values(array_unique($to)),
            'subject'        => $subject,
            'body'           => \Helper::stripDangerousTags($body),
            'attachments'    => $attachments,
            'conversationId' => $thread ? (string) $thread->conversation_id : null,
        ];
    }

    protected static function recipientLabel($customer, $email)
    {
        $name = trim($customer?->getFullName() ?? '');

        return $name === '' || strcasecmp($name, $email) === 0 ? $email : $name.' <'.$email.'>';
    }

    protected function object(Conversation $conversation)
    {
        $mailbox = $conversation->mailbox;
        $user = $this->user;
        $page = ConversationsController::pageData($conversation, null, $user);
        $customer = $conversation->customer;

        $to = [];
        foreach ($page['to_customers'] as $to_customer) {
            $email = (string) $to_customer['email'];
            $to[$email] = ['email' => $email, 'name' => self::recipientLabel($to_customer['customer'], $email)];
        }
        $to_default = array_key_exists($conversation->customer_email, $to) ? (string) $conversation->customer_email : (string) (array_key_first($to) ?? '');
        // Shown read-only, as a token: a token splits at a comma, so a name with one shows the address alone.
        $to_label = $to[$to_default]['name'] ?? self::recipientLabel($customer, (string) $conversation->customer_email);
        if (str_contains($to_label, ',')) {
            $to_label = $to_default ?: (string) $conversation->customer_email;
        }

        $from = [];
        foreach ($page['from_aliases'] as $email => $name) {
            $from[] = ['email' => $email != $mailbox->email ? (string) $email : '', 'name' => $name ? $email.' ('.$name.')' : (string) $email];
        }
        $from_default = $page['from_alias'] && $page['from_alias'] != $mailbox->email ? (string) $page['from_alias'] : '';

        $history = [];
        foreach (Conversation::$email_history_codes as $code) {
            $history[] = ['code' => $code, 'name' => Conversation::getEmailHistoryName($code)];
        }
        $unavailable = $conversation->isChatUnavailable();
        $translation = null;
        if (ChatTranslation::isOn($conversation)) {
            $language = ChatTranslation::customerLanguage($conversation);
            $translation = [
                'language' => $language,
                'name'     => $language ? AiSettings::displayName($language) : null,
                // Whether a reply goes out translated now.
                'needed'   => ChatTranslation::needed($conversation, $user),
            ];
        }
        $ai_drafts = !$unavailable && Drafts::allowed($user, $conversation);

        return [
            'id'                => (string) $conversation->id,
            'mailboxId'         => (string) $mailbox->id,
            // A channel's (Telegram, Nostr, web chat): no copies or quoted history, Enter sends.
            'chat'              => $conversation->hasChannel(),
            'chatUnavailable'   => $unavailable ? ChatConversations::unavailableMessage() : null,
            'to'                => array_values($to),
            'toDefault'         => $to_default,
            'toLabel'           => $to_label,
            'cc'                => array_values(array_unique(array_map('strval', $page['cc'] ?: []))),
            'from'              => $from,
            'fromDefault'       => $from_default,
            // A reply's: the user's preference (a chat's leaves it as it is).
            'status'            => $conversation->hasChannel() ? (int) $conversation->status : $user->replyStatus(),
            'assigneeId'        => $this->assignee($conversation),
            'statuses'          => self::statuses(),
            'assignees'         => $this->assignees($mailbox),
            'markdown'          => (bool) $user->markdown_replies,
            // A reply's formatting (null: all); a note has all.
            'formats'           => $conversation->editorFormats(),
            'translation'       => $translation,
            'aiDrafts'          => $ai_drafts,
            // Draft with AI waits until the AI agent hands it to the team.
            'aiAgentAsking'     => ChatAgent::handles($conversation),
            'aiLanguage'        => AiSettings::language($mailbox, $user),
            // The AI agent's draft for the team (App\Ai\ChatAgent::handoverDraft()).
            'handoverDraft'     => $ai_drafts ? ChatAgent::handoverDraft($conversation, $user) : null,
            'savedReplies'      => $this->savedReplies($mailbox),
            'canSaveReplies'    => SavedReply::canManage($user, $mailbox),
            'template'          => (bool) SavedReply::template($mailbox->id),
            'articles'          => KbArticle::forEditor($mailbox->id),
            'attachmentPhrases' => AttachmentsController::reminderPhrases(),
            'customerName'      => $customer ? $customer->getFullName(true) : '',
            'history'           => $history,
            'draft'             => null,
        ];
    }

    /**
     * A new conversation's composer in a mailbox, or a draft conversation's with its draft: its
     * addresses, the status and assignee it starts with, all formatting, saved replies and articles.
     */
    protected function newObject(Mailbox $mailbox, ?Conversation $draft = null)
    {
        $user = $this->user;
        $from = [];
        $aliases = $mailbox->getAliases(true, true);
        foreach (count($aliases) > 1 ? $aliases : [] as $email => $name) {
            $from[] = ['email' => $email != $mailbox->email ? (string) $email : '', 'name' => $name ? $email.' ('.$name.')' : (string) $email];
        }
        $replying = in_array($mailbox->ticket_assignee, [Mailbox::TICKET_ASSIGNEE_REPLYING, Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED]);

        return [
            'id'                => $draft ? (string) $draft->id : 'new-'.$mailbox->id,
            'mailboxId'         => (string) $mailbox->id,
            'chat'              => false,
            'chatUnavailable'   => null,
            'to'                => [],
            'toDefault'         => '',
            'toLabel'           => '',
            'cc'                => [],
            'from'              => $from,
            'fromDefault'       => '',
            'status'            => $user->replyStatus(),
            'assigneeId'        => $replying ? (string) $user->id : ($draft && $draft->user_id ? (string) $draft->user_id : null),
            'statuses'          => self::statuses(),
            'assignees'         => $this->assignees($mailbox),
            'markdown'          => (bool) $user->markdown_replies,
            'formats'           => null,
            'translation'       => null,
            'aiDrafts'          => false,
            'aiAgentAsking'     => false,
            'aiLanguage'        => AiSettings::language($mailbox, $user),
            'handoverDraft'     => null,
            'savedReplies'      => $this->savedReplies($mailbox),
            'canSaveReplies'    => SavedReply::canManage($user, $mailbox),
            'template'          => false,
            'articles'          => KbArticle::forEditor($mailbox->id),
            'attachmentPhrases' => AttachmentsController::reminderPhrases(),
            'customerName'      => '',
            'history'           => [],
            'draft'             => $draft ? $this->draft($draft, $mailbox) : null,
        ];
    }

    /**
     * A draft conversation as written: its draft (id), number, type (email or phone), subject,
     * addresses, a phone conversation's customer (name, phone, email), text and files, and who
     * started it when someone else did (author).
     */
    protected function draft(Conversation $conversation, Mailbox $mailbox)
    {
        $thread = $conversation->threads()->with('attachments')->orderBy('id')->first();
        $customer = $conversation->customer;
        $phone = $conversation->type == Conversation::TYPE_PHONE;
        // Before the To field was kept with the message, it was the conversation's customer_email.
        $to = $thread && $thread->to ? $thread->getToArray() : Conversation::sanitizeEmails($conversation->customer_email);
        $last_phone = $customer ? array_last($customer->getPhones()) : null;
        $author = $conversation->created_by_user_id != $this->user->id ? $conversation->created_by_user : null;

        return [
            'id'          => $thread ? (string) $thread->id : null,
            'number'      => (int) $conversation->number,
            'type'        => $phone ? 'phone' : 'email',
            'subject'     => (string) $conversation->subject,
            'to'          => $phone ? [] : array_values($to),
            'cc'          => array_values($conversation->getCcArray()),
            'bcc'         => array_values($conversation->getBccArray()),
            'from'        => $thread && $thread->from && $thread->from != $mailbox->email ? (string) $thread->from : '',
            'customerId'  => $customer ? (string) $customer->id : null,
            'name'        => $phone && $customer ? (string) $customer->getFullName() : '',
            'phone'       => $phone && !empty($last_phone['value']) ? (string) $last_phone['value'] : '',
            'email'       => $phone ? (string) ($conversation->customer_email ?: ($customer ? $customer->getMainEmail() : '')) : '',
            // As written (bodyHtml is as it shows): Markdown, or HTML.
            'body'        => $thread ? ($thread->body_markdown ?? \Helper::stripDangerousTags((string) $thread->body)) : '',
            'markdown'    => $thread && $thread->body_markdown !== null,
            'attachments' => $thread ? $thread->attachments->map(fn ($attachment) => Messages::composerAttachment($attachment, (bool) $attachment->embedded))->values()->all() : [],
            'author'      => $author ? $author->getFullName() : null,
        ];
    }

    protected static function statuses()
    {
        $statuses = [];
        foreach (Conversation::getStatusesWithNames([Conversation::STATUS_SPAM]) as $status => $name) {
            $statuses[] = ['id' => (int) $status, 'name' => $name];
        }

        return $statuses;
    }

    /**
     * Who else it may be assigned to (the composer adds the user).
     */
    protected function assignees(Mailbox $mailbox)
    {
        $assignees = [];
        foreach ($mailbox->usersAssignable() as $assignee) {
            if ($assignee->id != $this->user->id) {
                $assignees[] = ['id' => (string) $assignee->id, 'name' => $assignee->getFullName()];
            }
        }

        return $assignees;
    }

    /**
     * The mailbox's saved replies as the editor lists them, each with its categories (path).
     */
    protected function savedReplies(Mailbox $mailbox)
    {
        $saved_replies = SavedReply::forEditor($mailbox, $this->user);
        $path = [];
        foreach ($saved_replies as $i => $item) {
            $path = array_slice($path, 0, $item['depth']);
            $saved_replies[$i]['path'] = implode(' › ', $path);
            if ($item['category']) {
                $path[] = $item['name'];
            }
        }

        return $saved_replies;
    }

    /**
     * Who a reply leaves it assigned to, as the mailbox's setting says (null: anyone); a chat the AI
     * agent has counts as nobody's (a person replying takes it from the AI).
     */
    protected function assignee(Conversation $conversation)
    {
        $mailbox = $conversation->mailbox;
        $assignee = ChatAgent::holds($conversation) ? null : $conversation->user_id;
        if ($mailbox->ticket_assignee == Mailbox::TICKET_ASSIGNEE_ANYONE
            || ($mailbox->ticket_assignee == Mailbox::TICKET_ASSIGNEE_KEEP_CURRENT && !$assignee)
        ) {
            return null;
        }
        if ($mailbox->ticket_assignee == Mailbox::TICKET_ASSIGNEE_REPLYING
            || ($mailbox->ticket_assignee == Mailbox::TICKET_ASSIGNEE_REPLYING_UNASSIGNED && !$assignee)
        ) {
            return (string) $this->user->id;
        }

        return $assignee ? (string) $assignee : null;
    }
}
