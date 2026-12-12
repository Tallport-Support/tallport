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
use App\Misc\AttachmentImages;
use App\Misc\DeliveryReports;
use App\Misc\EmailColors;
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
 * here asks the AI for a translation: opening the conversation does (ConversationPane).
 *
 * Its state is the conversations' (a change to a message changes its conversation's paneVersion):
 * the browser fetches a conversation's messages again when that changes, so there is no
 * Message/changes. Messages are written by the composer; here a note is edited or deleted
 * (/set), a reply that failed is sent again (Message/retry) and a message translated on request
 * (Message/translate).
 */
class Messages extends Type
{
    const PROPERTIES = [
        'id', 'conversationId', 'type', 'state', 'actionType', 'status', 'assigneeId', 'isFirst', 'isAutoReply', 'isForward',
        'author', 'createdByUserId', 'eventHtml', 'bodyHtml', 'bodyMarkdown', 'signatureHtml', 'headers', 'nostrSender', 'attachments',
        'downloadAllUrl', 'sendError', 'deliveryNotice', 'deliveryReport', 'bounceFor', 'forwardedFrom', 'forwardedTo',
        'externalImages', 'workflow', 'edited', 'translation', 'untranslated', 'isTranslating', 'senderTime',
        'mayTranslate', 'mayEdit', 'mayDelete', 'createdAt', 'sentAt', 'openedAt',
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
     * A note edited (bodyHtml, or bodyMarkdown for one written in Markdown) or deleted, as the
     * history's menu does. Messages aren't created here: the composer sends them.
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

        $not_created = array_map(fn () => (new SetError('forbidden', 'Messages are sent from the composer.'))->toArray(), $create);
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $thread = $this->thread($id);
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), ['bodyHtml', 'bodyMarkdown'])) {
                    throw new SetError('invalidProperties', 'Only a note\'s body is changed here.', array_values(array_diff(array_keys((array) $patch), ['bodyHtml', 'bodyMarkdown'])));
                }
                $property = $thread->body_markdown !== null ? 'bodyMarkdown' : 'bodyHtml';
                if (!is_string($patch[$property] ?? null) || count($patch) != 1) {
                    throw new SetError('invalidProperties', 'This message is edited as '.$property.'.', array_keys($patch));
                }
                $this->result(\App\Misc\ConversationActions::editThread($thread, $patch[$property], $this->user));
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
                if (!$thread->isNote()) {
                    throw new SetError('forbidden', 'Only notes are deleted.');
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
            'created'      => null,
            'updated'      => $updated ?: null,
            'destroyed'    => $destroyed ?: null,
            'notCreated'   => $not_created ?: null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => $not_destroyed ?: null,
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
     * Called now and then while a method waits for the AI (App\Jmap\Api::handle()).
     */
    protected $keep_alive = null;

    public function keepAlive(?callable $send)
    {
        $this->keep_alive = $send;
    }

    /**
     * A message of a conversation the user sees, or notFound.
     */
    protected function thread($id)
    {
        $thread = is_string($id) && ctype_digit($id) ? Thread::find((int) $id) : null;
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
        ];
        if ($is_event) {
            return $object;
        }

        if ($is_draft) {
            $object['bodyHtml'] = EmailColors::neutral(safe_raw_html($thread->getCleanBody()));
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
            $object['externalImages'] = ['count' => $blocked, 'customerName' => $thread->customer_cached ? $thread->customer_cached->getFullName(true) : null];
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
     * sent translated (mode "written", what was sent folded); else why there is none.
     */
    protected function translation(Thread $thread, array &$object)
    {
        ['wanted' => $wanted, 'language' => $language, 'translation' => $translation] = Translations::forThread($thread, $this->user, false);
        if ($translation) {
            $data = $thread->type == Thread::TYPE_MESSAGE ? Summaries::data($thread) : [];
            // (Replies kept before written_in was recorded: their translation was never detected.)
            $written = $data && ($data['written_in'] ?? (empty($data['language']) ? $language : null)) === $language;
            $other = $written ? ($data['sent_in'] ?? $data['language'] ?? null) : (Summaries::data($thread)['language'] ?? null);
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
            ];

            return;
        }
        if (!$wanted || $thread->type != Thread::TYPE_CUSTOMER) {
            return;
        }
        $reason = Translations::reason($thread, $language);
        if (($reason[0] ?? null) == 'waiting') {
            $object['isTranslating'] = true;
        } elseif ($reason) {
            $object['untranslated'] = match ($reason[0]) {
                'same'                       => __('The AI took this message to be in :language already, though it detected :detected.', ['language' => AiSettings::displayName($language), 'detected' => AiSettings::displayName($reason[1])]),
                'no_text'                    => __('The message has no text.'),
                Translations::LIMIT_BUDGET   => __('This mailbox has used its AI tokens for today.'),
                Translations::LIMIT_CUSTOMER => __('This customer sent more messages in the last hour than are translated.'),
                'error'                      => __('The AI failed (:error). It tries again when the conversation is opened.', ['error' => $reason[1]]),
                default                      => null,
            };
        }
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
