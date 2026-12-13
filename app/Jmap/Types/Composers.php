<?php

namespace App\Jmap\Types;

use App\Ai\ChatAgent;
use App\Ai\ChatTranslation;
use App\Ai\Drafts;
use App\Ai\Settings as AiSettings;
use App\Conversation;
use App\Http\Controllers\AttachmentsController;
use App\Http\Controllers\ConversationsController;
use App\Http\Controllers\KnowledgeBaseController;
use App\Mailbox;
use App\Misc\ChatConversations;
use App\SavedReply;

/**
 * What the composer needs to write in a conversation (its ID is the conversation's): who a reply
 * goes to and comes from, the status and assignee it leaves by default and the choices, the
 * formatting allowed, the reply's translation, AI drafts, saved replies and articles to insert.
 * Read when the composer opens: not synced, so there is no Composer/changes.
 */
class Composers extends Type
{
    const PROPERTIES = [
        'id', 'mailboxId', 'chat', 'chatUnavailable', 'to', 'toDefault', 'toLabel', 'cc', 'from', 'fromDefault',
        'status', 'assigneeId', 'statuses', 'assignees', 'markdown', 'formats', 'translation', 'aiDrafts', 'aiLanguage',
        'handoverDraft', 'savedReplies', 'canSaveReplies', 'template', 'articles', 'attachmentPhrases', 'customerName',
        'history',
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
            // A draft conversation is written on its own page (conversations/create).
            if ($conversation->state != Conversation::STATE_DRAFT) {
                $objects[$conversation->id] = $this->object($conversation);
            }
        }

        return $this->found($objects, $ids, $properties, $conversations->state());
    }

    protected function object(Conversation $conversation)
    {
        $mailbox = $conversation->mailbox;
        $user = $this->user;
        $page = ConversationsController::pageData($conversation, null, $user);
        $customer = $conversation->customer;

        $to = [];
        foreach ($page['to_customers'] as $to_customer) {
            $to[$to_customer['email']] = ['email' => (string) $to_customer['email'], 'name' => $to_customer['customer']->getFullName(true).' <'.$to_customer['email'].'>'];
        }
        $to_default = array_key_exists($conversation->customer_email, $to) ? (string) $conversation->customer_email : (string) (array_key_first($to) ?? '');
        // Shown read-only, as a token: a token splits at a comma, so a name with one shows the address alone.
        $to_label = $to[$to_default]['name'] ?? ($customer ? $customer->getFullName(true).' <'.$conversation->customer_email.'>' : (string) $conversation->customer_email);
        if (str_contains($to_label, ',')) {
            $to_label = $to_default ?: (string) $conversation->customer_email;
        }

        $from = [];
        foreach ($page['from_aliases'] as $email => $name) {
            $from[] = ['email' => $email != $mailbox->email ? (string) $email : '', 'name' => $name ? $email.' ('.$name.')' : (string) $email];
        }
        $from_default = $page['from_alias'] && $page['from_alias'] != $mailbox->email ? (string) $page['from_alias'] : '';

        $statuses = [];
        foreach (Conversation::getStatusesWithNames([Conversation::STATUS_SPAM]) as $status => $name) {
            $statuses[] = ['id' => (int) $status, 'name' => $name];
        }
        $assignees = [];
        foreach ($mailbox->usersAssignable() as $assignee) {
            if ($assignee->id != $user->id) {
                $assignees[] = ['id' => (string) $assignee->id, 'name' => $assignee->getFullName()];
            }
        }

        $saved_replies = SavedReply::forEditor($mailbox, $user);
        $path = [];
        foreach ($saved_replies as $i => $item) {
            $path = array_slice($path, 0, $item['depth']);
            $saved_replies[$i]['path'] = implode(' › ', $path);
            if ($item['category']) {
                $path[] = $item['name'];
            }
        }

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
            'statuses'          => $statuses,
            'assignees'         => $assignees,
            'markdown'          => (bool) $user->markdown_replies,
            // A reply's formatting (null: all); a note has all.
            'formats'           => $conversation->editorFormats(),
            'translation'       => $translation,
            'aiDrafts'          => $ai_drafts,
            'aiLanguage'        => AiSettings::language($mailbox, $user),
            // The AI agent's draft for the team (App\Ai\ChatAgent::handoverDraft()).
            'handoverDraft'     => $ai_drafts ? ChatAgent::handoverDraft($conversation, $user) : null,
            'savedReplies'      => $saved_replies,
            'canSaveReplies'    => SavedReply::canManage($user, $mailbox),
            'template'          => (bool) SavedReply::template($mailbox->id),
            'articles'          => KnowledgeBaseController::forEditor($mailbox->id),
            'attachmentPhrases' => AttachmentsController::reminderPhrases(),
            'customerName'      => $customer ? $customer->getFullName(true) : '',
            'history'           => $history,
        ];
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
