<?php

namespace App\Jmap\Types;

use App\Ai\Settings as AiSettings;
use App\Ai\Summaries;
use App\Ai\Translations;
use App\Conversation;
use App\Http\Controllers\AttachmentsController;
use App\Incoming\DeliveryReport;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\AttachmentImages;
use App\Misc\DeliveryReports;
use App\Misc\EmailColors;
use App\Misc\ConversationReplies;
use App\Misc\ExternalImages;
use App\Misc\MessageBody;
use App\Misc\MessageImages;
use App\Misc\SenderTime;
use App\Thread;

/**
 * A conversation's history (FreeScout's threads) as the user reads it: messages from the customer
 * and the team, notes, drafts and events (assignments, status changes, merges). Type, state,
 * action type and status are the app's codes (Thread::TYPE_*, STATE_*, ACTION_TYPE_*, STATUS_*).
 *
 * Bodies are HTML made safe and tidied as the page showed them (App\Misc\MessageBody), and what
 * the server says in sentences (an event, a delivery report) is in the user's language. Nothing
 * here asks the AI for a translation: opening the conversation does (Conversation/open).
 *
 * Its state is the conversations' (a change to a message changes its conversation's paneVersion):
 * the browser fetches a conversation's messages again when that changes, so there is no
 * Message/changes. The composer saves a reply's or a forward's draft and discards it (/set), and
 * sends a reply, a note or a forward (Message/send); a note is edited or deleted (/set), a reply
 * that failed is sent again (Message/retry) and a message translated on request
 * (Message/translate). Its send log and the email as it came in are read (Message/sendLog,
 * Message/original), its images from other servers shown (Message/showImages) and an attachment
 * deleted (Message/deleteAttachment). The composer's files are uploaded, then kept (Message/upload).
 * A message just sent is taken back while the mailbox's Undo Send allows (Message/undo).
 *
 * What the composer writes (a draft, or a message to send): kind (reply, note or forward),
 * bodyHtml, or bodyMarkdown for text written in Markdown (made HTML here, with the formats the
 * conversation allows); to (a reply's address, a forward's list), cc and bcc (lists), from (an
 * alias of the mailbox, "" for its own address), attachments ([{id, embed}], IDs as uploads give
 * them), savedReplyId, convHistory (how much of the conversation the email quotes) and
 * aiTranslation ({html or markdown, language}: what the agent wrote, when the text is its translation).
 *
 * A new conversation is written as its draft (kind new, NEW_WRITTEN): a conversation in the Drafts
 * folder until it's sent; its draft is created, changed and discarded here too, and sent with
 * Message/send.
 */
class Messages extends Type
{
    const PROPERTIES = [
        'id', 'conversationId', 'type', 'state', 'actionType', 'status', 'assigneeId', 'isFirst', 'isAutoReply', 'isForward',
        'author', 'createdByUserId', 'eventHtml', 'bodyHtml', 'bodyMarkdown', 'signatureHtml', 'headers', 'nostrSender', 'attachments',
        'downloadAllUrl', 'sendError', 'deliveryNotice', 'deliveryReport', 'bounceFor', 'forwardedFrom', 'forwardedTo',
        'externalImages', 'workflow', 'edited', 'translation', 'untranslated', 'isTranslating', 'senderTime',
        'mayTranslate', 'mayEdit', 'mayDelete', 'createdAt', 'sentAt', 'openedAt', 'draft', 'bodyEditable',
    ];

    /**
     * What the composer may write (see above).
     */
    const WRITTEN = ['kind', 'bodyHtml', 'bodyMarkdown', 'to', 'cc', 'bcc', 'from', 'attachments', 'savedReplyId', 'convHistory', 'aiTranslation'];

    /**
     * What a new conversation's composer writes (kind new): mailboxId (one the user sees), type
     * (email, or phone: a phone conversation noted down), subject, to (a list), cc, bcc and from,
     * and a phone conversation's customer: customerId (one chosen), name, phone and email.
     */
    const NEW_WRITTEN = [
        'kind', 'mailboxId', 'type', 'subject', 'to', 'cc', 'bcc', 'from', 'customerId', 'name', 'phone', 'email', 'bodyHtml',
        'bodyMarkdown', 'attachments', 'savedReplyId',
    ];

    /**
     * Conversations loaded this request, by ID (null: not one the user sees).
     */
    protected $conversations = [];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $state = (new Conversations($this->user))->state();
        $numbers = array_filter($ids, fn ($id) => ctype_digit($id));
        $threads = $numbers ? Thread::whereIn('id', $numbers)->get() : collect();

        $objects = [];
        foreach ($threads->groupBy('conversation_id') as $conversation_id => $conversation_threads) {
            $conversation = $this->conversation($conversation_id);
            if (!$conversation) {
                continue;
            }
            $shown = $this->shown($conversation)->keyBy('id');
            foreach ($conversation_threads as $thread) {
                // As the history shows it (a module may leave some out).
                if (isset($shown[$thread->id])) {
                    $objects[$thread->id] = $this->object($shown[$thread->id], $conversation, $shown);
                    if ($properties && in_array('bodyEditable', $properties) && $objects[$thread->id]['mayEdit']) {
                        $objects[$thread->id]['bodyEditable'] = $thread->body_markdown ?? \Helper::stripDangerousTags((string) $thread->body);
                    }
                }
            }
        }

        return $this->found($objects, $ids, $properties, $state);
    }

    /**
     * A conversation's messages (filter: conversationId), oldest first, or newest first
     * (sort: createdAt, isAscending false).
     */
    public function query(array $arguments)
    {
        $filter = $arguments['filter'] ?? null;
        $sort = $arguments['sort'] ?? null;
        $position = $arguments['position'] ?? 0;
        $limit = $arguments['limit'] ?? null;
        if (!is_array($filter) || !is_string($filter['conversationId'] ?? null) || count($filter) != 1) {
            throw new MethodError('unsupportedFilter', 'Messages are queried by conversationId.');
        }
        if (!is_int($position) || $position < 0 || ($limit !== null && (!is_int($limit) || $limit < 0))) {
            throw new MethodError('invalidArguments', 'position and limit are positive numbers.');
        }
        $ascending = true;
        if ($sort !== null) {
            if (!is_array($sort) || count($sort) != 1 || ($sort[0]['property'] ?? null) !== 'createdAt') {
                throw new MethodError('unsupportedSort', 'Messages are sorted by createdAt.');
            }
            $ascending = ($sort[0]['isAscending'] ?? true) !== false;
        }
        $state = (new Conversations($this->user))->state();
        $conversation = ctype_digit($filter['conversationId']) ? $this->conversation((int) $filter['conversationId']) : null;
        $ids = $conversation ? $this->shown($conversation)->pluck('id')->map(fn ($id) => (string) $id)->all() : [];
        if (!$ascending) {
            $ids = array_reverse($ids);
        }
        $total = count($ids);

        return array_filter([
            'accountId'           => Session::ACCOUNT_ID,
            'queryState'          => $state,
            'canCalculateChanges' => false,
            'position'            => $position,
            'ids'                 => array_slice($ids, $position, $limit ?? Session::MAX_OBJECTS_IN_GET),
            'total'               => !empty($arguments['calculateTotal']) ? $total : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * A reply's or a forward's draft saved (create: with its conversationId; a forward's copies the
     * conversation's files when forwardAttachments is true, and is created with them), changed
     * (update: what the composer writes, as a whole) or discarded (destroy: its files go too,
     * unless keepAttachments is true, for what the reply becomes). A note edited (bodyHtml, or
     * bodyMarkdown for one written in Markdown) or deleted, as the history's menu does.
     */
    public function set(array $arguments)
    {
        foreach (['create', 'update'] as $name) {
            if (isset($arguments[$name]) && (!is_array($arguments[$name]) || ($arguments[$name] && array_is_list($arguments[$name])))) {
                throw new MethodError('invalidArguments', $name.' is an object.');
            }
        }
        $create = $arguments['create'] ?? [];
        $update = $arguments['update'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }
        if (count($create) + count($update) + count($destroy) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $conversations = new Conversations($this->user);
        $old_state = $conversations->state();
        if (isset($arguments['ifInState']) && $arguments['ifInState'] !== $old_state) {
            throw new MethodError('stateMismatch');
        }

        $created = [];
        $not_created = [];
        foreach ($create as $client_id => $message) {
            try {
                $created[$client_id] = is_array($message) && ($message['kind'] ?? null) === 'new' ? $this->saveNew($message) : $this->createDraft($message);
            } catch (SetError $e) {
                $not_created[$client_id] = $e->toArray();
            }
        }
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                // Locked, as sending it locks it: a draft saved while it's being sent waits, and finds
                // it sent, instead of writing over what went out.
                \DB::transaction(function () use ($id, $patch) {
                    $thread = $this->thread($id, true);
                    if ($thread->conversation->state == Conversation::STATE_DRAFT) {
                        $this->saveNew($patch, $thread);

                        return;
                    }
                    if ($thread->state == Thread::STATE_DRAFT && $thread->type == Thread::TYPE_MESSAGE) {
                        $this->saveDraft($thread->conversation, $patch, $thread);

                        return;
                    }
                    if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), ['bodyHtml', 'bodyMarkdown'])) {
                        throw new SetError('invalidProperties', 'Only a note\'s body is changed here.', array_values(array_diff(array_keys((array) $patch), ['bodyHtml', 'bodyMarkdown'])));
                    }
                    $property = $thread->body_markdown !== null ? 'bodyMarkdown' : 'bodyHtml';
                    if (!is_string($patch[$property] ?? null) || count($patch) != 1) {
                        throw new SetError('invalidProperties', 'This message is edited as '.$property.'.', array_keys($patch));
                    }
                    $this->result(\App\Misc\ConversationActions::editThread($thread, $patch[$property], $this->user));
                });
                $updated[$id] = null;
            } catch (SetError $e) {
                $not_updated[$id] = $e->toArray();
            }
        }
        $destroyed = [];
        $not_destroyed = [];
        foreach ($destroy as $id) {
            try {
                $thread = $this->thread($id);
                if ($thread->state == Thread::STATE_DRAFT && ($thread->type == Thread::TYPE_MESSAGE || $thread->conversation->state == Conversation::STATE_DRAFT)) {
                    $this->discardDraft($thread, !empty($arguments['keepAttachments']));
                    $destroyed[] = $id;
                    continue;
                }
                if (!$thread->isNote()) {
                    throw new SetError('forbidden', 'Only notes and drafts are deleted.');
                }
                $this->result(\App\Misc\ConversationActions::deleteNote($thread, $this->user));
                $destroyed[] = $id;
            } catch (SetError $e) {
                $not_destroyed[$id] = $e->toArray();
            }
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => $old_state,
            'newState'     => $conversations->state(),
            'created'      => $created ?: null,
            'updated'      => $updated ?: null,
            'destroyed'    => $destroyed ?: null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
        ];
    }

    /**
     * Messages sent from the composer (send: {key: what it wrote, with conversationId, draftId
     * (the draft it was), submissionKey (once per message: sent again, it isn't sent twice),
     * status and assigneeId (null: anyone) it leaves the conversation with, folderId and xEmbed
     * (where the user goes next), asWritten}): {sent: {key: {id, nextUrl, toast}}, notSent}. A
     * reply that goes out translated isn't sent without its translation (translationNeeded:
     * previewed first, App\Http\Controllers\AiTranslationsController), unless asWritten. The
     * toast is the message to show ({text, undoId, undoUntil}), as a page after it would. A new
     * conversation (kind new, conversationId its draft's if saved) also says which it is
     * (conversationId).
     */
    public function send(array $arguments)
    {
        $send = $arguments['send'] ?? null;
        if (!is_array($send) || !$send || array_is_list($send)) {
            throw new MethodError('invalidArguments', 'send is an object.');
        }
        if (count($send) > 1) {
            throw new MethodError('requestTooLarge', 'One message at a time.');
        }
        $sent = [];
        $not_sent = [];
        foreach ($send as $key => $message) {
            try {
                $sent[$key] = $this->sendOne($message);
            } catch (SetError $e) {
                $not_sent[$key] = $e->toArray();
            }
        }

        return ['accountId' => Session::ACCOUNT_ID, 'sent' => $sent ?: null, 'notSent' => $not_sent ?: null];
    }

    protected function sendOne($message)
    {
        if (is_array($message) && ($message['kind'] ?? null) === 'new') {
            return $this->sendNew($message);
        }
        $allowed = array_merge(self::WRITTEN, ['conversationId', 'draftId', 'submissionKey', 'status', 'assigneeId', 'folderId', 'xEmbed', 'asWritten']);
        if (!is_array($message) || array_is_list($message) || array_diff(array_keys($message), $allowed)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $message), $allowed)));
        }
        $conversation = is_string($message['conversationId'] ?? null) && ctype_digit($message['conversationId']) ? $this->conversation($message['conversationId']) : null;
        if (!$conversation) {
            throw new SetError('notFound');
        }
        $kind = $message['kind'] ?? null;
        if (!in_array($kind, ['reply', 'note', 'forward'], true)) {
            throw new SetError('invalidProperties', 'kind is reply, note or forward.', ['kind']);
        }
        [$key, $draft_id, $status, $assignee] = $this->sendOptions($message);
        $fields = $this->fields($conversation, $message, $kind);
        if (!self::hasText($fields['body'])) {
            throw new SetError('invalidProperties', __('Please enter a message'), [isset($message['bodyMarkdown']) ? 'bodyMarkdown' : 'bodyHtml']);
        }
        // Decided now: the customer's language may have become known since the composer opened.
        if ($kind == 'reply' && empty($message['asWritten']) && empty($fields['ai_draft_translation'])
            && \App\Ai\ChatTranslation::needed($conversation, $this->user)
        ) {
            throw new SetError('translationNeeded', 'The reply goes out translated: preview its translation first.');
        }
        $fields += [
            'thread_id'      => $draft_id,
            'submission_key' => $key,
            'status'         => $status,
            'user_id'        => $assignee ?? -1,
            'folder_id'      => is_string($message['folderId'] ?? null) ? $message['folderId'] : '',
            'x_embed'        => !empty($message['xEmbed']) ? 1 : '',
        ];
        $response = app(ConversationReplies::class)->sendReply($fields, $this->user);
        if (($response['status'] ?? '') != 'success') {
            throw new SetError('forbidden', $response['msg'] ?: __('Error occurred. Please try again later.'));
        }
        $thread_id = Thread::where('submission_key', $key)->value('id');

        return [
            'id'      => $thread_id ? (string) $thread_id : null,
            'nextUrl' => $response['redirect_url'] ?? $conversation->url(),
            'toast'   => self::toast(),
        ];
    }

    /**
     * How a message is sent: its submission key, the draft it was, and the status and assignee it
     * leaves the conversation with.
     */
    protected function sendOptions(array $message)
    {
        $key = $message['submissionKey'] ?? null;
        if (!is_string($key) || !\Illuminate\Support\Str::isUuid($key)) {
            throw new SetError('invalidProperties', 'submissionKey is a UUID.', ['submissionKey']);
        }
        $draft_id = $message['draftId'] ?? null;
        if ($draft_id !== null && (!is_string($draft_id) || !ctype_digit($draft_id))) {
            throw new SetError('invalidProperties', 'draftId is an ID.', ['draftId']);
        }
        $status = $message['status'] ?? null;
        if (!is_int($status) || !array_key_exists($status, Conversation::$statuses) || $status == Conversation::STATUS_SPAM) {
            throw new SetError('invalidProperties', 'Unknown status.', ['status']);
        }
        $assignee = $message['assigneeId'] ?? null;
        if ($assignee !== null && (!is_string($assignee) || !ctype_digit($assignee))) {
            throw new SetError('invalidProperties', 'assigneeId is an ID.', ['assigneeId']);
        }

        return [$key, $draft_id, $status, $assignee];
    }

    /**
     * A new conversation sent (ConversationReplies::sendReply(), is_create): an email to its
     * recipients (to each separately with multipleConversations), or a phone conversation noted
     * down; from its draft (conversationId, draftId) when saved.
     */
    protected function sendNew(array $message)
    {
        $options = ['conversationId', 'draftId', 'submissionKey', 'status', 'assigneeId', 'multipleConversations'];
        if (array_diff(array_keys($message), array_merge(self::NEW_WRITTEN, $options))) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys($message), self::NEW_WRITTEN, $options)));
        }
        $draft = null;
        if (isset($message['conversationId'])) {
            $draft = is_string($message['conversationId']) && ctype_digit($message['conversationId']) ? $this->conversation($message['conversationId']) : null;
            if (!$draft) {
                throw new SetError('notFound');
            }
            if ($draft->state != Conversation::STATE_DRAFT) {
                throw new SetError('forbidden', __('Message has been already sent. Please discard this draft.'));
            }
        }
        if (!is_bool($message['multipleConversations'] ?? false)) {
            throw new SetError('invalidProperties', 'multipleConversations is true or false.', ['multipleConversations']);
        }
        [$key, $draft_id, $status, $assignee] = $this->sendOptions($message);
        $fields = $this->newFields(array_diff_key($message, array_flip($options)), $draft);
        $is_phone = $fields['type'] == Conversation::TYPE_PHONE;
        if (!self::hasText($fields['body'])) {
            throw new SetError('invalidProperties', __('Please enter a message'), [isset($message['bodyMarkdown']) ? 'bodyMarkdown' : 'bodyHtml']);
        }
        if (!$is_phone && !Conversation::sanitizeEmails($fields['to'])) {
            throw new SetError('invalidProperties', __('Incorrect recipients'), ['to']);
        }
        $validator = \Validator::make($fields, ['subject' => 'required|string|max:998'] + ($is_phone ? ['name' => 'required|string'] : []));
        if ($validator->fails()) {
            throw new SetError('invalidProperties', $validator->errors()->first(), array_keys($validator->errors()->messages()));
        }
        $fields += [
            'thread_id'              => $draft_id,
            'submission_key'         => $key,
            'status'                 => $status,
            'user_id'                => $assignee ?? -1,
            'multiple_conversations' => !empty($message['multipleConversations']) ? 1 : '',
        ];
        $response = app(ConversationReplies::class)->sendReply($fields, $this->user);
        if (($response['status'] ?? '') != 'success') {
            throw new SetError('forbidden', $response['msg'] ?: __('Error occurred. Please try again later.'));
        }
        \App\Misc\Sidebar::rememberNewConversationMailbox($fields['mailbox_id']);
        $thread = Thread::where('submission_key', $key)->first();

        return [
            'id'             => $thread ? (string) $thread->id : null,
            'conversationId' => $thread ? (string) $thread->conversation_id : null,
            'nextUrl'        => $response['redirect_url'] ?? ($thread ? route('conversations.view', ['id' => $thread->conversation_id]) : \App\Misc\Sidebar::folderUrl(null, $fields['mailbox_id'])),
            'toast'          => self::toast(),
        ];
    }

    /**
     * The message sending left for the next page (ConversationReplies), taken for the browser to
     * show now: {text, undoId (Message/undo), undoUntil}.
     */
    protected static function toast()
    {
        $text = session()->pull('flash_success_floating') ?? session()->pull('flash_warning_floating');
        $undo = session()->pull('flash_undo_floating');
        if ($text === null) {
            return null;
        }
        $text = html_entity_decode(strip_tags((string) $text));
        $undoable = is_array($undo) && ($undo['text'] ?? null) === $text && !empty($undo['thread_id']);

        return [
            'text'      => $text,
            'undoId'    => $undoable ? (string) $undo['thread_id'] : null,
            'undoUntil' => $undoable ? self::date(\Carbon\Carbon::createFromTimestamp($undo['expires_at'] ?? 0)) : null,
        ];
    }

    /**
     * A new draft: {id}, and a forward's files ({attachments}).
     */
    protected function createDraft($message)
    {
        if (!is_array($message) || array_is_list($message)) {
            throw new SetError('invalidProperties', 'A draft is an object.');
        }
        $conversation = is_string($message['conversationId'] ?? null) && ctype_digit($message['conversationId']) ? $this->conversation($message['conversationId']) : null;
        if (!$conversation) {
            throw new SetError('notFound');
        }
        $forward_files = !empty($message['forwardAttachments']);
        unset($message['conversationId'], $message['forwardAttachments']);
        $copies = [];
        if ($forward_files && ($message['kind'] ?? null) == 'forward') {
            $copies = $this->forwardAttachments($conversation);
            $message['attachments'] = array_merge($message['attachments'] ?? [], array_map(fn ($copy) => ['id' => $copy['id'], 'embed' => false], $copies));
        }
        $thread_id = $this->saveDraft($conversation, $message);

        return ['id' => (string) $thread_id] + ($forward_files ? ['attachments' => $copies] : []);
    }

    /**
     * A draft saved (ConversationReplies::saveDraft()): its ID.
     */
    protected function saveDraft(Conversation $conversation, $message, ?Thread $thread = null)
    {
        if (!is_array($message) || array_is_list($message) || array_diff(array_keys($message), self::WRITTEN)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $message), self::WRITTEN)));
        }
        $kind = $thread ? ($thread->isForward() ? 'forward' : 'reply') : ($message['kind'] ?? null);
        if (!in_array($kind, ['reply', 'forward'], true) || (isset($message['kind']) && $message['kind'] !== $kind)) {
            throw new SetError('invalidProperties', 'A draft is a reply or a forward.', ['kind']);
        }
        $fields = $this->fields($conversation, $message, $kind) + ['thread_id' => $thread ? $thread->id : null];
        $response = app(ConversationReplies::class)->saveDraft($fields, $this->user);
        if (($response['status'] ?? '') != 'success' || empty($response['thread_id'])) {
            throw new SetError('forbidden', $response['msg'] ?? __('Error occurred. Please try again later.'));
        }

        return $response['thread_id'];
    }

    /**
     * A new conversation's draft saved (ConversationReplies::saveDraft(), is_create): its ID, and the
     * conversation it is ({id, conversationId, number}). Written in another mailbox, the draft goes
     * there (no move in its history: it's only in the Drafts folder); New Conversation starts there
     * next time.
     */
    protected function saveNew($message, ?Thread $thread = null)
    {
        $draft = $thread ? $thread->conversation : null;
        $fields = $this->newFields($message, $draft);
        $mailbox = Mailbox::find($fields['mailbox_id']);
        if ($draft && $draft->mailbox_id != $mailbox->id) {
            $previous = $draft->mailbox;
            $draft->mailbox_id = $mailbox->id;
            $draft->setRelation('mailbox', $mailbox);
            $draft->updateFolder($mailbox);
            $draft->save();
            $previous?->updateFoldersCounters();
            $mailbox->updateFoldersCounters();
        }
        $fields['thread_id'] = $thread ? $thread->id : null;
        $response = app(ConversationReplies::class)->saveDraft($fields, $this->user);
        if (($response['status'] ?? '') != 'success' || empty($response['thread_id'])) {
            throw new SetError('forbidden', $response['msg'] ?? __('Error occurred. Please try again later.'));
        }
        \App\Misc\Sidebar::rememberNewConversationMailbox($mailbox->id);

        return ['id' => (string) $response['thread_id'], 'conversationId' => (string) $response['conversation_id'], 'number' => (int) $response['number']];
    }

    /**
     * What a new conversation's composer wrote as ConversationReplies takes it (is_create). In a
     * mailbox without email (a channel it may not have) it's a phone conversation.
     */
    protected function newFields($message, ?Conversation $draft)
    {
        if (!is_array($message) || array_is_list($message) || array_diff(array_keys($message), self::NEW_WRITTEN)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $message), self::NEW_WRITTEN)));
        }
        if (($message['kind'] ?? 'new') !== 'new') {
            throw new SetError('invalidProperties', 'A new conversation\'s draft stays one.', ['kind']);
        }
        $mailbox_id = $message['mailboxId'] ?? ($draft ? (string) $draft->mailbox_id : null);
        $mailbox = is_string($mailbox_id) && ctype_digit($mailbox_id) ? Mailbox::find((int) $mailbox_id) : null;
        if (!$mailbox || !$this->user->can('view', $mailbox)) {
            throw new SetError('invalidProperties', 'mailboxId is a mailbox the user sees.', ['mailboxId']);
        }
        $type = $message['type'] ?? 'email';
        if (!in_array($type, ['email', 'phone'], true)) {
            throw new SetError('invalidProperties', 'type is email or phone.', ['type']);
        }
        $customer_id = $message['customerId'] ?? null;
        if ($customer_id !== null && (!is_string($customer_id) || !ctype_digit($customer_id))) {
            throw new SetError('invalidProperties', 'customerId is an ID.', ['customerId']);
        }
        foreach (['subject', 'name', 'phone', 'email'] as $name) {
            if (!is_string($message[$name] ?? '')) {
                throw new SetError('invalidProperties', $name.' is text.', [$name]);
            }
        }
        $is_phone = $type == 'phone' || !$mailbox->hasEmail();
        $fields = array_merge($this->fields($draft ?? new Conversation(), $message, 'new'), [
            'conversation_id' => $draft ? $draft->id : null,
            'mailbox_id'      => $mailbox->id,
            'type'            => $is_phone ? Conversation::TYPE_PHONE : Conversation::TYPE_EMAIL,
            'is_note'         => $is_phone ? 1 : '',
            'is_phone'        => $is_phone ? 1 : '',
            'is_create'       => 1,
            'customer_id'     => $customer_id,
            'subject'         => trim($message['subject'] ?? ''),
        ]);
        if ($is_phone) {
            unset($fields['to'], $fields['cc'], $fields['bcc'], $fields['from_alias']);
            $fields['name'] = trim($message['name'] ?? '');
            $fields['phone'] = trim($message['phone'] ?? '');
            $fields['to_email'] = trim($message['email'] ?? '');
        }

        return $fields;
    }

    /**
     * A draft discarded (a new conversation's: the conversation); with $keep_files its files stay,
     * for what the reply becomes (a note).
     */
    protected function discardDraft(Thread $thread, $keep_files)
    {
        if ($keep_files) {
            if ($thread->created_by_user_id != $this->user->id) {
                throw new SetError('forbidden', __('Not enough permissions'));
            }
            \App\Attachment::where('thread_id', $thread->id)->update(['thread_id' => null]);
        }
        $new = $thread->conversation->state == Conversation::STATE_DRAFT;
        $response = app(ConversationReplies::class)->discardDraft(['thread_id' => $thread->id, 'from_thread_id' => ''], $this->user);
        if (($response['status'] ?? '') != 'success') {
            throw new SetError('forbidden', $response['msg'] ?: __('Error occurred. Please try again later.'));
        }
        // A new conversation's (it's gone): the browser says so, not the next page.
        if ($new) {
            session()->forget('flash_success_floating');
        }
    }

    /**
     * What the composer wrote as ConversationReplies takes it.
     */
    protected function fields(Conversation $conversation, array $message, $kind)
    {
        $list = function ($name) use ($message) {
            $value = $message[$name] ?? [];
            if (!is_array($value) || !array_is_list($value) || array_filter($value, fn ($item) => !is_string($item))) {
                throw new SetError('invalidProperties', $name.' is a list of addresses.', [$name]);
            }

            return array_values(array_filter(array_map('trim', $value), 'strlen'));
        };
        $text = function ($name) use ($message) {
            $value = $message[$name] ?? '';
            if (!is_string($value)) {
                throw new SetError('invalidProperties', $name.' is text.', [$name]);
            }

            return $value;
        };
        $attachments = $message['attachments'] ?? [];
        if (!is_array($attachments) || !array_is_list($attachments) || array_filter($attachments, fn ($attachment) => !is_string($attachment['id'] ?? null))) {
            throw new SetError('invalidProperties', 'attachments is a list of {id, embed}.', ['attachments']);
        }
        $markdown = $message['bodyMarkdown'] ?? null;
        if ($markdown !== null && !is_string($markdown)) {
            throw new SetError('invalidProperties', 'bodyMarkdown is text.', ['bodyMarkdown']);
        }
        $ids = array_column($attachments, 'id');
        $fields = [
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'saved_reply_id'  => is_string($message['savedReplyId'] ?? null) && ctype_digit($message['savedReplyId']) ? $message['savedReplyId'] : '',
            'is_note'         => $kind == 'note' ? 1 : '',
            'subtype'         => $kind == 'forward' ? Thread::SUBTYPE_FORWARD : '',
            'conv_history'    => in_array($message['convHistory'] ?? '', Conversation::$email_history_codes, true) ? $message['convHistory'] : '',
            'from_alias'      => $text('from'),
            'cc'              => $kind == 'note' ? [] : $list('cc'),
            'bcc'             => $kind == 'note' ? [] : $list('bcc'),
            // Markdown made HTML with the formats the editor allows (a note and a new conversation have all).
            'body'            => $markdown !== null ? \App\Misc\Markdown::toHtml($markdown, in_array($kind, ['note', 'new'], true) ? null : $conversation->editorFormats()) : $text('bodyHtml'),
            'body_markdown'   => $markdown,
            'attachments'     => $ids,
            'attachments_all' => $ids,
            'embeds'          => array_column(array_filter($attachments, fn ($attachment) => !empty($attachment['embed'])), 'id'),
        ];
        if ($kind == 'forward') {
            $fields['to_email'] = $list('to');
        } elseif ($kind == 'new') {
            $fields['to'] = $list('to');
        } elseif ($kind == 'reply' && is_string($message['to'] ?? null) && $message['to'] !== '') {
            $fields['to'] = $message['to'];
        }
        $translation = $message['aiTranslation'] ?? null;
        if ($translation !== null) {
            $html = is_array($translation) && is_string($translation['markdown'] ?? null) && !isset($translation['html'])
                ? \App\Misc\Markdown::toHtml($translation['markdown'], $conversation->editorFormats())
                : ($translation['html'] ?? null);
            if (!is_array($translation) || !is_string($html) || !is_string($translation['language'] ?? null)) {
                throw new SetError('invalidProperties', 'aiTranslation is {html or markdown, language}.', ['aiTranslation']);
            }
            if (trim(strip_tags($html)) !== '') {
                $fields['ai_draft_translation'] = $html;
                $fields['ai_draft_translation_language'] = $translation['language'];
            }
        }

        return $fields;
    }

    /**
     * Visually empty content (<p></p>) counts as empty, images do not.
     */
    protected static function hasText($html)
    {
        return trim(str_replace('&nbsp;', ' ', strip_tags((string) $html, '<img>'))) !== '';
    }

    /**
     * Copies of the conversation's files for a forward, as the composer adds them.
     */
    protected function forwardAttachments(Conversation $conversation)
    {
        $attachments = [];
        if ($conversation->has_attachments) {
            foreach ($conversation->threads as $thread) {
                if ($thread->has_attachments && (!$thread->isDraft() || count($conversation->threads) == 1)) {
                    foreach ($thread->attachments as $attachment) {
                        if ($copy = $attachment->duplicate()) {
                            $attachments[] = self::composerAttachment($copy, false);
                        }
                    }
                }
            }
        }

        return $attachments;
    }

    /**
     * Files of messages copied for one being written (Composer/prefill's copyOf): copied, by ID, each
     * as an upload gives it; notCopied, the IDs of those gone, or not the user's to see.
     */
    public function copyAttachments(array $arguments)
    {
        $ids = $arguments['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, fn ($id) => !is_string($id) || !ctype_digit($id))) {
            throw new MethodError('invalidArguments', 'ids is a list of IDs.');
        }
        $copied = [];
        $not_copied = [];
        foreach (array_unique($ids) as $id) {
            $attachment = \App\Attachment::find((int) $id);
            $thread = $attachment && $attachment->thread_id ? Thread::find($attachment->thread_id) : null;
            $copy = $thread && $this->conversation($thread->conversation_id) ? $attachment->duplicate() : null;
            if ($copy) {
                $copied[$id] = self::composerAttachment($copy, (bool) $copy->embedded);
            } else {
                $not_copied[] = $id;
            }
        }

        return ['copied' => (object) $copied, 'notCopied' => $not_copied];
    }

    /**
     * A file as the composer holds it: its ID as an upload gives it (encrypted).
     */
    public static function composerAttachment($attachment, $embed)
    {
        return [
            'id'    => encrypt($attachment->id),
            'name'  => (string) $attachment->file_name,
            'size'  => (int) $attachment->size,
            'url'   => $attachment->url(),
            'embed' => (bool) $embed,
        ];
    }

    /**
     * A draft as the composer continues it.
     */
    protected function draft(Thread $thread, $mailbox)
    {
        $forward = $thread->isForward();

        return [
            'kind'        => $forward ? 'forward' : 'reply',
            // As written (bodyHtml is as it shows): Markdown, or HTML.
            'body'        => $thread->body_markdown ?? \Helper::stripDangerousTags((string) $thread->body),
            'markdown'    => $thread->body_markdown !== null,
            'to'          => $forward ? array_values($thread->getToArray()) : (string) $thread->getToFirst(),
            'cc'          => array_values($thread->getCcArray()),
            'bcc'         => array_values($thread->getBccArray()),
            'from'        => $thread->from && $thread->from != $mailbox->email ? (string) $thread->from : '',
            'attachments' => $thread->attachments->map(fn ($attachment) => self::composerAttachment($attachment, (bool) $attachment->embedded))->values()->all(),
        ];
    }

    /**
     * Replies that failed, sent again (their Retry): {retried, notRetried}.
     */
    public function retry(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $retried = [];
        $not_retried = [];
        foreach ($ids as $id) {
            try {
                $this->result(\App\Misc\ConversationActions::retrySend($this->thread($id), $this->user));
                $retried[] = $id;
            } catch (SetError $e) {
                $not_retried[$id] = $e->toArray();
            }
        }

        return ['accountId' => Session::ACCOUNT_ID, 'retried' => $retried, 'notRetried' => $not_retried ?: null];
    }

    /**
     * A message the user sent a moment ago taken back (the toast's Undo, within the mailbox's Undo
     * Send): a draft again, its email not sent and what went out of it on Telegram deleted; the
     * conversation as it was before it (a new one: a draft). Not a note added to a conversation:
     * it isn't sent, and can be edited or deleted. {id, conversationId, url}: the conversation's
     * page with the draft open.
     */
    public function undo(array $arguments)
    {
        try {
            $thread = $this->thread($arguments['id'] ?? null);
        } catch (SetError $e) {
            throw new MethodError('notFound', __('Thread not found'));
        }
        $conversation = $thread->conversation;
        $undo_seconds = $conversation->mailbox->undoSeconds();
        if ($thread->created_by_user_id != $this->user->id || !$undo_seconds || (int) $thread->created_at->diffInSeconds(now(), true) > $undo_seconds
            || ($thread->type == Thread::TYPE_NOTE && !$thread->first && !$thread->isForward())
        ) {
            throw new MethodError('forbidden', __('Sending can not be undone'));
        }

        $thread->state = Thread::STATE_DRAFT;
        $thread->save();

        // https://github.com/freescout-helpdesk/freescout/issues/3300
        // Cancel all SendReplyToCustomer jobs for this thread.
        foreach (\App\Job::pending('emails', 'App\Jobs\SendReplyToCustomer') as $job) {
            $job_thread = $job->getCommandLastThread();
            if ($job_thread && $job_thread->id == $thread->id) {
                $job->cancel();
            }
        }
        // Delete from the Telegram chat whatever of the reply went out already.
        if ($conversation->channel == \App\Telegram\Telegram::CHANNEL) {
            \App\Jobs\SendReplyToTelegram::undo($thread);
        }

        // The conversation as the message before it left it.
        $last_thread = $conversation->threads()
            ->where('id', '<>', $thread->id)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->first();
        $folder_id = $conversation->folder_id;
        if ($last_thread) {
            $conversation->setCc($last_thread->cc);
            $conversation->setBcc($last_thread->bcc);
            $conversation->last_reply_at = $last_thread->created_at;
            $conversation->last_sent_at = $last_thread->sent_at ?: $last_thread->created_at;
            $conversation->last_reply_from = $last_thread->source_via;
            $conversation->user_updated_at = date('Y-m-d H:i:s');
        }
        if ($thread->first) {
            // A new conversation: a draft again.
            $conversation->state = Thread::STATE_DRAFT;
            $conversation->addToFolder(\App\Folder::TYPE_DRAFTS);
            $conversation->updateFolder();
            $conversation->mailbox->updateFoldersCounters();
            $folder_id = null;
        }
        $conversation->save();

        // A forward undone: the conversation it made goes.
        if ($thread->isForward()) {
            $forwarded_conversation = $thread->getForwardChildConversation();
            if ($forwarded_conversation) {
                $forwarded_conversation->threads()->delete();
                $forwarded_conversation->delete();
            }
        }

        Conversation::updatePreview($conversation->id);

        return [
            'accountId'      => Session::ACCOUNT_ID,
            'id'             => (string) $thread->id,
            'conversationId' => (string) $conversation->id,
            'url'            => $conversation->url($folder_id, null, ['show_draft' => $thread->id]),
        ];
    }

    /**
     * Messages translated now into the user's language (their Translate), while the request waits:
     * {translated, notTranslated}; "sameLanguage" when the AI takes one to be in it already.
     */
    public function translate(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        if (count($ids) > 1) {
            throw new MethodError('requestTooLarge', 'One message at a time.');
        }
        $translated = [];
        $not_translated = [];
        foreach ($ids as $id) {
            try {
                $thread = $this->thread($id);
                if (!Translations::canForce($thread, $this->user)) {
                    throw new SetError('forbidden', 'This message isn\'t translated on request.');
                }
                $mailbox = $thread->conversation->mailbox;
                if (!AiSettings::withinBudget($mailbox)) {
                    throw new SetError('overQuota', __('This mailbox has used its AI tokens for today.'));
                }
                @set_time_limit(180);
                try {
                    $translation = Translations::forceTranslate($thread, $this->user, $this->keep_alive ? \App\Ai\StreamThrottle::keepAlive($this->keep_alive) : null);
                } catch (\Throwable $e) {
                    $error = \App\Ai\Errors::message($e, 'Translation of thread '.$thread->id.':', \App\Ai\Errors::unavailable($e) ? __('The AI isn’t answering right now') : null);
                    throw new SetError('serverFail', __('Could not translate the message: :error', ['error' => $error]));
                }
                if (!$translation) {
                    throw new SetError('sameLanguage', __('The AI took this message to be in :language already.', ['language' => AiSettings::displayName(AiSettings::language($mailbox, $this->user))]));
                }
                $translated[] = $id;
            } catch (SetError $e) {
                $not_translated[$id] = $e->toArray();
            }
        }

        return ['accountId' => Session::ACCOUNT_ID, 'translated' => $translated, 'notTranslated' => $not_translated ?: null];
    }

    /**
     * Outgoing Emails (a message's menu): the emails sent for it to customers (customers) and the
     * notifications to users (users), each address's tries newest first ({date, status, tone,
     * message}, emails also smtpQueueId and isAutoReply); a chat reply's tries on its channel
     * (channel: {title, entries}) and, not sent, why (notSent).
     */
    public function sendLog(array $arguments)
    {
        $thread = $this->one($arguments);
        $groups = ['customers' => [], 'users' => []];
        $logs = \App\SendLog::where('thread_id', $thread->id)->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get();
        foreach ($logs as $log) {
            $to_user = (bool) $log->user_id;
            $entry = [
                'date'    => \App\User::dateFormat($log->created_at, $to_user ? 'M j, Y H:i' : 'M j, Y H:i:s'),
                'status'  => $log->getStatusName(),
                'tone'    => $log->isErrorStatus() ? 'danger' : ($log->isSuccessStatus() ? 'success' : 'neutral'),
                'message' => (string) $log->status_message,
            ];
            if (!$to_user) {
                $entry['smtpQueueId'] = (string) $log->smtp_queue_id;
                $entry['isAutoReply'] = $log->mail_type == \App\SendLog::MAIL_TYPE_AUTO_REPLY;
            }
            $groups[$to_user ? 'users' : 'customers'][$log->email][] = $entry;
        }
        $list = fn ($group) => array_map(fn ($email, $entries) => ['email' => (string) $email, 'entries' => $entries], array_keys($group), $group);
        $channel = null;
        if ($thread->conversation->hasChannel()) {
            [$name, $entries] = \App\Misc\ChatLog::reply($thread);
            if ($entries) {
                $channel = ['title' => \App\ActivityLog::getLogTitle('out_'.$name), 'entries' => array_map(fn ($entry) => [
                    'date'    => \App\User::dateFormat($entry['date'], 'M j, Y H:i:s'),
                    'status'  => (string) $entry['status'],
                    'tone'    => $entry['tone'],
                    'message' => (string) $entry['message'],
                    'details' => array_values(array_map(fn ($label, $value) => $label.': '.$value, array_keys(array_filter($entry['details'])), array_filter($entry['details']))),
                ], $entries)];
            }
        }

        return [
            'accountId' => Session::ACCOUNT_ID,
            'id'        => (string) $thread->id,
            'customers' => $list($groups['customers']),
            'users'     => $list($groups['users']),
            'channel'   => $channel,
            'notSent'   => $thread->conversation->hasChannel() && $thread->isSendStatusError() ? (string) ($thread->getSendStatusData()['msg'] ?? '') : '',
        ];
    }

    /**
     * Show Original: the email as it came in (App\Incoming\RawSources), else as saved (isFetched
     * false): how it reads (bodyHtml, for a sandboxed frame), its source, and its headers: those an
     * agent looks at first (summary), authentication results, the server it came through
     * (deliveredVia) and all of them; the .eml to download (emlUrl) when it's kept.
     */
    public function original(array $arguments)
    {
        $thread = $this->one($arguments);
        $fetched = true;
        $body = $thread->body;
        $source = $thread->getBodyOriginal();
        $raw = \App\Incoming\RawSources::get($thread);
        if ($thread->isCustomerMessage()) {
            $fetched = false;
            if ($raw !== null) {
                try {
                    $message = \App\Incoming\Parser::parse($raw);
                    $body = $message->htmlBody() ?: nl2br(e((string) $message->textBody()));
                    $source = $raw;
                    $fetched = true;
                } catch (\Throwable $e) {
                    // As saved.
                }
            }
        }
        $headers = $thread->headers ?: null;
        $authentication = $headers ? \App\Incoming\OriginalHeaders::authentication($headers) : null;

        return [
            'accountId'      => Session::ACCOUNT_ID,
            'id'             => (string) $thread->id,
            'isFetched'      => $fetched,
            'bodyHtml'       => safe_raw_html($body),
            'source'         => (string) $source,
            'headers'        => $headers,
            'summary'        => $headers ? array_map(fn ($name, $value) => [$name, (string) $value], array_keys(\App\Incoming\OriginalHeaders::summary($headers)), \App\Incoming\OriginalHeaders::summary($headers)) : [],
            'authentication' => $authentication === null ? null : array_values(array_map(fn ($method, $result) => ['method' => strtoupper($method), 'result' => $result, 'tone' => \App\Incoming\OriginalHeaders::tone($result)], array_keys(array_filter($authentication, fn ($result) => $result !== null)), array_filter($authentication, fn ($result) => $result !== null))),
            'deliveredVia'   => $headers ? \App\Incoming\OriginalHeaders::deliveredVia($headers) : null,
            'allHeaders'     => $headers ? array_map(fn ($header) => [(string) $header[0], (string) $header[1]], \App\Incoming\OriginalHeaders::all($headers)) : [],
            'emlUrl'         => $raw !== null ? route('threads.original_eml', ['thread_id' => $thread->id]) : null,
        ];
    }

    /**
     * A message's images from other servers shown (its notice's Show Images: App\Misc\ExternalImages);
     * always for its customer is the customer's (Customer/set showsExternalImages).
     */
    public function showImages(array $arguments)
    {
        $thread = $this->one($arguments);
        $thread->setMeta(ExternalImages::META_KEY, 1);
        $thread->save();

        return ['accountId' => Session::ACCOUNT_ID, 'id' => (string) $thread->id];
    }

    /**
     * An attachment deleted (id: its ID) by those who may delete conversations: the conversation
     * gets a line saying so. Answers the message it was on (messageId).
     */
    public function deleteAttachment(array $arguments)
    {
        $id = $arguments['id'] ?? null;
        $attachment = is_string($id) && ctype_digit($id) ? \App\Attachment::find((int) $id) : null;
        try {
            $thread = $attachment ? $this->thread((string) $attachment->thread_id) : null;
        } catch (SetError $e) {
            $thread = null;
        }
        if (!$thread) {
            throw new MethodError('notFound', __('Attachment not found'));
        }
        if (!AttachmentsController::canDelete($this->user)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $conversation = $thread->conversation;
        $file_name = $attachment->file_name;
        \App\Attachment::deleteAttachments([$attachment]);

        $line = new Thread();
        $line->conversation_id = $conversation->id;
        $line->user_id = $conversation->user_id;
        $line->type = Thread::TYPE_LINEITEM;
        $line->state = Thread::STATE_PUBLISHED;
        $line->status = Thread::STATUS_NOCHANGE;
        $line->action_type = Thread::ACTION_TYPE_ATTACHMENT_DELETED;
        $line->action_data = mb_substr($file_name, 0, 255);
        $line->source_via = Thread::PERSON_USER;
        $line->source_type = Thread::SOURCE_TYPE_WEB;
        $line->customer_id = $conversation->customer_id;
        $line->created_by_user_id = $this->user->id;
        $line->save();

        return ['accountId' => Session::ACCOUNT_ID, 'id' => $id, 'messageId' => (string) $thread->id];
    }

    /**
     * A file for the composer (blobId: uploaded, name): an attachment (attach true) or an image in
     * its text, kept for the reply, note or draft that names it. Answers its ID as Message/send and
     * drafts take it (attachmentId) and its address (url).
     */
    public function upload(array $arguments)
    {
        $file = self::uploaded($this->user, $arguments);
        try {
            $attachment = \App\Attachment::create($file->getClientOriginalName(), $file->getMimeType(), null, '', $file, empty($arguments['attach']), null, $this->user->id);
        } finally {
            @unlink($file->getPathname());
        }
        if (!$attachment) {
            throw new MethodError('invalidArguments', __('Error occurred uploading file'));
        }
        \App\Jmap\Blobs::delete($this->user, $arguments['blobId']);

        return ['accountId' => Session::ACCOUNT_ID, 'attachmentId' => encrypt($attachment->id), 'url' => $attachment->url()];
    }

    /**
     * An uploaded file (blobId, name: a file name) as an upload, else invalidArguments or blobNotFound.
     */
    public static function uploaded(\App\User $user, array $arguments)
    {
        $name = $arguments['name'] ?? null;
        if (!is_string($arguments['blobId'] ?? null) || !is_string($name) || trim($name) === '') {
            throw new MethodError('invalidArguments', 'blobId is an uploaded file, name its file name.');
        }
        $file = \App\Jmap\Blobs::file($user, $arguments['blobId'], trim($name));
        if (!$file) {
            throw new MethodError('blobNotFound', 'No such blob: '.$arguments['blobId'].'.');
        }

        return $file;
    }

    /**
     * The message one of these methods is for (id), or notFound.
     */
    protected function one(array $arguments)
    {
        try {
            return $this->thread($arguments['id'] ?? null);
        } catch (SetError $e) {
            throw new MethodError('notFound', __('Thread not found'));
        }
    }

    /**
     * Called now and then while a method waits for the AI (App\Jmap\Api::handle()).
     */
    protected $keep_alive = null;

    public function keepAlive(?callable $send)
    {
        $this->keep_alive = $send;
    }

    /**
     * A message of a conversation the user sees, or notFound; with lock, its row locked for the
     * transaction it's read in.
     */
    protected function thread($id, $lock = false)
    {
        $thread = is_string($id) && ctype_digit($id) ? Thread::whereKey((int) $id)->when($lock, fn ($query) => $query->lockForUpdate())->first() : null;
        $conversation = $thread ? $this->conversation($thread->conversation_id) : null;
        if (!$conversation) {
            throw new SetError('notFound');
        }
        $thread->setRelation('conversation', $conversation);

        return $thread;
    }

    /**
     * What ConversationActions answered, as a SetError when it refused.
     */
    protected function result($result)
    {
        if (!empty($result['msg'])) {
            throw new SetError(match ($result['msg']) {
                __('Not enough permissions') => 'forbidden',
                __('Thread not found')       => 'notFound',
                default                      => 'invalidProperties',
            }, $result['msg']);
        }
        if (($result['status'] ?? null) !== 'success') {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
    }

    /**
     * One the user sees, with what its messages use.
     */
    protected function conversation($id)
    {
        $id = (int) $id;
        if (!array_key_exists($id, $this->conversations)) {
            $this->conversations[$id] = (new Conversations($this->user))->visible(Conversation::where('id', $id))->with(['mailbox', 'customer'])->first();
        }

        return $this->conversations[$id];
    }

    /**
     * Its history, oldest first, as the page shows it (conversation.view.threads).
     */
    protected function shown(Conversation $conversation)
    {
        $threads = $conversation->threads()->with(['attachments'])->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get();
        foreach ($threads as $thread) {
            $thread->setRelation('conversation', $conversation);
        }

        return collect(\Eventy::filter('conversation.view.threads', $threads))->reverse()->values();
    }

    protected function object(Thread $thread, Conversation $conversation, $threads)
    {
        $mailbox = $conversation->mailbox;
        $is_draft = $thread->type == Thread::TYPE_MESSAGE && $thread->state == Thread::STATE_DRAFT;
        $is_event = $thread->type == Thread::TYPE_LINEITEM && !$thread->isAutoReply();
        $send_status = $is_draft ? [] : $thread->getSendStatusData();
        $report = $is_draft || $is_event ? null : DeliveryReports::forThread($thread);
        $object = [
            'id'              => (string) $thread->id,
            'conversationId'  => (string) $conversation->id,
            'type'            => (int) $thread->type,
            'state'           => (int) $thread->state,
            'actionType'      => $thread->action_type ? (int) $thread->action_type : null,
            // The conversation's status and assignee it left.
            'status'          => $thread->status ? (int) $thread->status : null,
            'assigneeId'      => $thread->user_id ? (string) $thread->user_id : null,
            'isFirst'         => (bool) $thread->first,
            'isAutoReply'     => $thread->isAutoReply(),
            // A note saying the conversation was forwarded.
            'isForward'       => $thread->isForward(),
            'author'          => $is_event ? null : $this->author($thread, $mailbox),
            'createdByUserId' => $thread->created_by_user_id ? (string) $thread->created_by_user_id : null,
            // An event in words, the person in it.
            'eventHtml'       => $is_event ? safe_raw_html($thread->getActionText('', true, false, null, e($thread->getActionPerson()))) : null,
            'bodyHtml'        => null,
            // A note written in Markdown is edited as written.
            'bodyMarkdown'    => $thread->body_markdown !== null ? (string) $thread->body_markdown : null,
            'signatureHtml'   => null,
            'headers'         => null,
            'nostrSender'     => null,
            'attachments'     => [],
            'downloadAllUrl'  => null,
            'sendError'       => null,
            'deliveryNotice'  => null,
            'deliveryReport'  => null,
            'bounceFor'       => null,
            'forwardedFrom'   => null,
            'forwardedTo'     => null,
            'externalImages'  => null,
            'workflow'        => null,
            'edited'          => null,
            'translation'     => null,
            'untranslated'    => null,
            'isTranslating'   => false,
            'senderTime'      => null,
            'mayTranslate'    => false,
            'mayEdit'         => false,
            'mayDelete'       => false,
            'createdAt'       => self::date($thread->created_at),
            // An email sent a while before it arrived.
            'sentAt'          => $thread->sent_at && abs($thread->sent_at->diffInSeconds($thread->created_at)) > 60 ? self::date($thread->sent_at) : null,
            'openedAt'        => self::date($thread->opened_at),
            // A draft as the composer continues it.
            'draft'           => null,
            // What its editor starts with (asked for by name, when it's edited).
            'bodyEditable'    => null,
        ];
        if ($is_event) {
            return $object;
        }

        if ($is_draft) {
            $object['bodyHtml'] = EmailColors::neutral(safe_raw_html($thread->getCleanBody()));
            $object['draft'] = $this->draft($thread, $mailbox);
        } elseif (!$report) {
            [$object['bodyHtml'], $object['signatureHtml']] = MessageBody::forThread($thread, $conversation, $mailbox);
        }
        if ($thread->isAutoReply()) {
            return $object;
        }

        if (!$is_draft && ($thread->type != Thread::TYPE_NOTE || $thread->isForward())) {
            $object['headers'] = $this->headers($thread, $conversation, $mailbox, (bool) $report);
        }
        if ($thread->isCustomerMessage() && \App\Nostr\Nostr::isNostr($conversation) && ($sender = \App\Nostr\NostrEvent::sender($conversation, $threads, $thread))) {
            $object['nostrSender'] = [
                'pubkey' => (string) $sender->pubkey,
                'label'  => (string) $sender->label,
                // Modules may say where it was sent from (app, version).
                'source' => (string) \Eventy::filter('nostr.message_source', '', $thread),
            ];
        }
        if ($thread->has_attachments) {
            $object['attachments'] = $thread->attachments->map(fn ($attachment) => $this->attachment($attachment))->values()->all();
            if (count($thread->attachments) > 1) {
                $object['downloadAllUrl'] = route('attachments.download_all', ['thread_id' => $thread->id]);
            }
        }

        if ($thread->isSendStatusError()) {
            $object['sendError'] = [
                'canRetry'  => $thread->canRetrySend(),
                'bouncedBy' => $this->link($send_status['bounced_by_conversation'] ?? null, $send_status['bounced_by_thread'] ?? null),
                // Reported by the sending service (App\Misc\DeliveryReports::recordFromService()).
                'problemHtml' => !empty($send_status['delivery_problem']['kind'])
                    ? safe_raw_html(DeliveryReports::headline($send_status['delivery_problem']['kind'], e(implode(', ', (array) ($send_status['delivery_problem']['recipients'] ?? []))))).': '.e(DeliveryReports::reasonText($send_status['delivery_problem']['reason'] ?? ''))
                    : null,
            ];
        } elseif (!$is_draft && ($notice = DeliveryReports::replyNotice($thread))) {
            $object['deliveryNotice'] = ['kind' => $notice['kind'], 'text' => $notice['text'], 'detailsHtml' => $notice['details']];
        }
        if ($report) {
            $object['deliveryReport'] = $this->report($thread, $conversation, $mailbox, $report, $send_status);
        } elseif (!empty($send_status['is_bounce'])) {
            $object['bounceFor'] = $this->link($send_status['bounce_for_conversation'] ?? null, $send_status['bounce_for_thread'] ?? null) ?? (object) [];
        }
        if ($thread->isForwarded()) {
            $object['forwardedFrom'] = [
                'conversationId' => (string) $thread->getMetaFw(Thread::META_FORWARD_PARENT_CONVERSATION_ID),
                'number'         => (int) $thread->getMetaFw(Thread::META_FORWARD_PARENT_CONVERSATION_NUMBER),
                'messageId'      => (string) $thread->getMetaFw(Thread::META_FORWARD_PARENT_THREAD_ID),
            ];
        }
        if (!$is_draft && $thread->isForward()) {
            $object['forwardedTo'] = [
                'conversationId' => (string) $thread->getMetaFw(Thread::META_FORWARD_CHILD_CONVERSATION_ID),
                'number'         => (int) $thread->getMetaFw(Thread::META_FORWARD_CHILD_CONVERSATION_NUMBER),
                'byName'         => \Illuminate\Support\Str::ucfirst($thread->getForwardByFullName($this->user)),
            ];
        }
        if (!$report && ($blocked = ExternalImages::blockedCount($thread))) {
            // Their customer's (customerId) to show always.
            $object['externalImages'] = [
                'count'        => $blocked,
                'customerName' => $thread->customer_cached ? $thread->customer_cached->getFullName(true) : null,
                'customerId'   => $thread->customer_cached ? (string) $thread->customer_cached->id : null,
            ];
        }
        if ($workflow_id = $thread->getMeta(\App\Workflows\Actions::META_WORKFLOW)) {
            $workflow = \App\Workflow::find($workflow_id);
            $object['workflow'] = ['id' => (string) $workflow_id, 'name' => $workflow ? $workflow->name : __('Deleted')];
        }
        if ($thread->body_original) {
            $object['edited'] = [
                // The editor's account may be gone since.
                'byName'       => trim($thread->getEditedByUserName()) !== '' ? $thread->getEditedByUserName() : null,
                'at'           => self::date($thread->edited_at),
                'originalHtml' => EmailColors::neutral(safe_raw_html(ExternalImages::original($thread))),
            ];
        }
        if (!$is_draft) {
            $this->translation($thread, $object);
        }
        if ($sent_at = SenderTime::sentAt($thread)) {
            $object['senderTime'] = ['time' => SenderTime::format($sent_at, $sent_at->getOffsetString()), 'offset' => $sent_at->getOffsetString()];
        }
        $object['mayTranslate'] = Translations::canForce($thread, $this->user);
        $object['mayEdit'] = $this->user->can('edit', $thread);
        $object['mayDelete'] = $thread->isNote() && !$thread->first && $this->user->can('delete', $thread);

        return $object;
    }

    /**
     * Who wrote it: the customer, a user, the mailbox (its auto reply), or an address replying
     * from another mailbox (a chat's external sender).
     */
    protected function author(Thread $thread, $mailbox)
    {
        if ($thread->isAutoReply()) {
            return [
                'type'     => 'mailbox',
                'id'       => (string) $mailbox->id,
                'name'     => (string) $mailbox->name,
                'initials' => mb_strtoupper(mb_substr((string) $mailbox->name, 0, 1)),
                'photoUrl' => $mailbox->photo_url ? $mailbox->getPhotoUrl() : null,
                'url'      => null,
            ];
        }
        $person = $thread->getPerson(true);
        $initials = $person ? mb_strtoupper(mb_substr((string) $person->first_name, 0, 1).mb_substr((string) $person->last_name, 0, 1)) : '';
        if ($initials === '' && $person && method_exists($person, 'getMainEmail')) {
            $initials = mb_strtoupper(mb_substr((string) $person->getMainEmail(), 0, 1));
        }
        $author = [
            'type'     => $thread->type == Thread::TYPE_CUSTOMER ? 'customer' : 'user',
            'id'       => $person ? (string) $person->id : null,
            'name'     => '',
            'initials' => $initials,
            'photoUrl' => $person && $person->photo_url ? $person->getPhotoUrl() : null,
            'url'      => $person ? $person->url() : null,
        ];
        if ($thread->type == Thread::TYPE_CUSTOMER) {
            $author['name'] = $thread->customer_cached ? $thread->customer_cached->getFullName(true) : '';
        } elseif ($thread->getMeta('chat_external_sender')) {
            $author = ['type' => 'external', 'name' => $thread->getActionPerson(), 'url' => null] + $author;
        } else {
            $author['name'] = $thread->created_by_user_cached ? $thread->created_by_user_cached->getFullName() : '';
        }

        return $author;
    }

    /**
     * Senders and recipients, and which are worth showing: From when it isn't the usual sender
     * (warning: Reply-To differs, or another customer wrote it), To when it isn't the customer
     * (the history shows it on its first message too).
     */
    protected function headers(Thread $thread, Conversation $conversation, $mailbox, $is_report)
    {
        $customer = $conversation->customer;
        $from_header = $thread->isCustomerMessage() ? $thread->getFromIfDifferentFromReplyTo($customer) : '';
        // A delivery report's conversation is about the recipient, not its sender.
        $owner_mismatch = $thread->isCustomerMessage() && $thread->customer_id != $conversation->customer_id && !$is_report;
        $to = $thread->getToArray();
        $customer_emails = $customer ? count($customer->emails) : 0;

        return [
            'from'        => (string) $thread->from,
            'fromHeader'  => $from_header && $from_header != $thread->from ? $from_header : null,
            'fromWarning' => !empty($from_header) || $owner_mismatch,
            'showFrom'    => !\App\Nostr\Nostr::isNostr($conversation) && (($thread->isUserMessage() && $thread->from && array_key_exists($thread->from, $mailbox->getAliases()))
                || ($thread->isCustomerMessage() && $customer_emails > 1)
                || !empty($from_header)
                || $owner_mismatch
                || $is_report),
            'to'          => $to,
            'showTo'      => (bool) $to && ($thread->isForward()
                || ($thread->type == Thread::TYPE_CUSTOMER && count($thread->getToArray($mailbox->getEmails())))
                || ($thread->type == Thread::TYPE_MESSAGE && !in_array($conversation->customer_email, $to))
                || ($thread->type == Thread::TYPE_MESSAGE && $customer_emails > 1)),
            'cc'          => $thread->getCcArray(),
            'bcc'         => $thread->getBccArray(),
        ];
    }

    /**
     * A file: images with a thumbnail (App\Misc\AttachmentImages); a HEIC photo without one the
     * server made gets its thumbnail from the browser.
     */
    protected function attachment($attachment)
    {
        $thumbnail = AttachmentImages::hasThumbnail($attachment);
        $heic = AttachmentImages::isHeic($attachment);
        $converted = $heic ? AttachmentImages::convertedUrl($attachment) : null;

        return [
            'id'           => (string) $attachment->id,
            'name'         => (string) $attachment->file_name,
            'type'         => (string) $attachment->mime_type,
            'size'         => (int) $attachment->size,
            'sizeName'     => $attachment->getSizeName(),
            'url'          => $attachment->url(),
            'hasThumbnail' => $thumbnail,
            'thumbnailUrl' => $thumbnail && (!$heic || $converted) ? AttachmentImages::thumbnailUrl($attachment) : null,
            'isHeic'       => $heic,
            'convertedUrl' => $converted,
            // An email (.eml) opens in the viewer as one.
            'emailUrl'     => AttachmentsController::isEmail($attachment) ? route('attachments.email', ['id' => $attachment->id]) : null,
        ];
    }

    /**
     * A delivery report (App\Misc\DeliveryReports): which email failed (or arrived), to whom and
     * why, the customer's other conversations and channels, the original email and the report.
     */
    protected function report(Thread $thread, Conversation $conversation, $mailbox, array $report, array $send_status)
    {
        $kind = $report['kind'];
        $recipients = [];
        $customer = null;
        foreach ($report['recipients'] as $address) {
            $email = \App\Email::where('email', $address)->first();
            if (!$customer && $email && $email->customer) {
                $customer = $email->customer;
            }
            $recipients[] = $email && $email->customer
                ? '<a href="'.e($email->customer->url()).'" class="delivery-report__recipient">'.e($address).'</a>'
                : '<strong>'.e($address).'</strong>';
        }
        $others = $customer ? Conversation::where('customer_id', $customer->id)
            ->where('id', '!=', $conversation->id)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->whereIn('mailbox_id', $this->mailboxIds() ?: [0])
            ->count() : 0;
        $channels = $customer ? $customer->getChannels()->map(fn ($channel) => $channel->getChannelName())->filter()->unique()->values()->all() : [];
        $original = $report['original'] ?? [];
        $original_body = DeliveryReports::originalBody($thread);
        $reporter = $report['reporter'] ?? '';

        return [
            'kind'               => $kind,
            'headlineHtml'       => safe_raw_html(DeliveryReports::headline($kind, implode(', ', $recipients))),
            'reason'             => DeliveryReports::reasonText($report['reason'] ?? ''),
            'reporter'           => $reporter !== '' ? ($kind == DeliveryReport::SUPPRESSED ? __('Suppressed by :reporter', ['reporter' => $reporter]) : __('Reported by :reporter', ['reporter' => $reporter])) : null,
            'status'             => ($report['status'] ?? '') ?: null,
            'diagnostic'         => ($report['diagnostic'] ?? '') ?: null,
            'otherConversations' => $others ? ['count' => $others, 'url' => $customer->urlView()] : null,
            'otherChannels'      => $channels,
            'reportFor'          => $this->link($send_status['bounce_for_conversation'] ?? null, $send_status['bounce_for_thread'] ?? null),
            'original'           => $original ? [
                'from'    => ($original['from'] ?? '') ?: null,
                'to'      => ($original['to'] ?? '') ?: null,
                'subject' => ($original['subject'] ?? '') ?: null,
                'date'    => !empty($original['date']) ? self::date($original['date']) : null,
            ] : null,
            'originalBodyHtml'    => $original_body ? EmailColors::neutral($original_body['html']) : null,
            'originalAttachments' => $original_body ? $original_body['attachments']->map(fn ($attachment) => $this->attachment($attachment))->values()->all() : [],
            'textHtml'            => EmailColors::neutral(safe_raw_html(\Eventy::filter('thread.body_output', $thread->getBodyWithFormatedLinks(), $thread, $conversation, $mailbox))),
            'details'             => ($report['details'] ?? '') ?: null,
        ];
    }

    /**
     * Its translation into the user's language (App\Ai\Translations): a customer's message read
     * translated (mode "read", the original folded), or a reply written in their language and
     * sent translated (mode "written", what was sent folded); else why there is none. A quick
     * one (App\Ai\QuickTranslation) says so, and while the AI's is coming (isTranslating) or why it
     * isn't (note).
     */
    protected function translation(Thread $thread, array &$object)
    {
        ['wanted' => $wanted, 'language' => $language, 'translation' => $translation] = Translations::forThread($thread, $this->user, false);
        if ($translation) {
            $data = $thread->type == Thread::TYPE_MESSAGE ? Summaries::data($thread) : [];
            // (Replies kept before written_in was recorded: their translation was never detected.)
            $written = $data && ($data['written_in'] ?? (empty($data['language']) ? $language : null)) === $language;
            $quick = $thread->type == Thread::TYPE_CUSTOMER ? (Summaries::data($thread)['quick'][$language] ?? null) : null;
            $other = $written ? ($data['sent_in'] ?? $data['language'] ?? null) : (Summaries::data($thread)['language'] ?? $quick);
            // As the message looks (links, images, a business card), made safe like the message; older translations are text.
            $html = Translations::isHtml($thread, $language) && preg_match('/<[a-z][^>]*>/i', $translation)
                ? '<div class="ai-translation-html">'.EmailColors::neutral(safe_raw_html($translation)).'</div>'
                : nl2br(e($translation));
            $object['translation'] = [
                'mode'              => $written ? 'written' : 'read',
                'language'          => $language,
                'html'              => MessageImages::thumbnails($html),
                'otherLanguage'     => $other,
                'otherLanguageName' => $other ? AiSettings::displayName($other) : null,
                'truncated'         => !empty(Summaries::data($thread)['truncated']),
                'quick'             => (bool) $quick,
                'note'              => null,
            ];
            // (Not while the AI doesn't translate: switched off since.)
            if ($quick && Translations::isWanted($thread)) {
                $reason = Translations::reason($thread, $language);
                if (($reason[0] ?? null) == 'waiting') {
                    $object['isTranslating'] = true;
                } else {
                    $object['translation']['note'] = $this->untranslated($reason, $language);
                }
            }

            return;
        }
        if (!$wanted || $thread->type != Thread::TYPE_CUSTOMER) {
            return;
        }
        $reason = Translations::reason($thread, $language);
        if (($reason[0] ?? null) == 'waiting') {
            $object['isTranslating'] = true;
        } elseif ($reason) {
            $object['untranslated'] = $this->untranslated($reason, $language);
        }
    }

    /**
     * Why a message has no translation by the AI (Translations::reason()), to say so.
     */
    protected function untranslated($reason, $language)
    {
        return match ($reason[0] ?? null) {
            'same'                       => __('The AI took this message to be in :language already, though it detected :detected.', ['language' => AiSettings::displayName($language), 'detected' => AiSettings::displayName($reason[1])]),
            'no_text'                    => __('The message has no text.'),
            Translations::LIMIT_BUDGET   => __('This mailbox has used its AI tokens for today.'),
            Translations::LIMIT_CUSTOMER => __('This customer sent more messages in the last hour than are translated.'),
            'error'                      => __('The AI failed (:error). It tries again when the conversation is opened.', ['error' => $reason[1]]),
            default                      => null,
        };
    }

    /**
     * Another conversation's message: {conversationId, number, messageId}, or null.
     */
    protected function link($conversation_id, $thread_id)
    {
        if (!$conversation_id || !$thread_id || !($conversation = Conversation::find($conversation_id))) {
            return null;
        }

        return ['conversationId' => (string) $conversation->id, 'number' => (int) $conversation->number, 'messageId' => (string) $thread_id];
    }
}
