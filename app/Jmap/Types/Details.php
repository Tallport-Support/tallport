<?php

namespace App\Jmap\Types;

use App\Ai\ChatAgent;
use App\Ai\ChatTranslation;
use App\Ai\Drafts;
use App\Conversation;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Misc\ConversationActionButtons;
use App\Thread;
use App\WebChat\Spam;
use App\WebChat\Visitor;

/**
 * What the open conversation's toolbar and customer inspector need besides the conversation (its
 * ID is the conversation's): what the user may do with it (actions: reply, note, forward, delete,
 * follow, merge, move, print, as App\Misc\ConversationActionButtons and modules allow), the status
 * Not Spam goes back to, legal hold (administrators), a website chat's visitor (the page they wrote
 * from, what the website says about them, blocked or not), the customer's time zone as their latest
 * email says (senderTimeOffset), whether the AI agent is still asking the customer (aiAgentAsking:
 * Draft with AI waits for it), whether replies are translated, the AI tokens it used and the
 * manual workflows the user may run on it (App\Workflows\Runner). Read when it opens: not synced,
 * so there is no Details/changes.
 */
class Details extends Type
{
    const PROPERTIES = [
        'id', 'actions', 'aiDrafts', 'aiAgentAsking', 'chatUnavailable', 'unspamStatus', 'isOnLegalHold', 'visitor', 'senderTimeOffset',
        'isTranslated', 'aiTokens', 'workflows',
    ];

    const ACTIONS = ['reply', 'note', 'forward', 'delete', 'follow', 'merge', 'move', 'print'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $conversations = new Conversations($this->user);

        $objects = [];
        foreach ($this->conversations($conversations, $ids) as $conversation) {
            $objects[$conversation->id] = $this->object($conversation);
        }

        return $this->found($objects, $ids, $properties, $conversations->state());
    }

    /**
     * What's changed here: legal hold (isOnLegalHold, administrators) and a website chat's visitor
     * blocked or not (visitor/isBlocked: their messages are taken and dropped).
     */
    public function set(array $arguments)
    {
        $update = $arguments['update'] ?? [];
        if (!is_array($update) || ($update && array_is_list($update)) || !empty($arguments['create']) || !empty($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'Only update, an object.');
        }
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $conversations = new Conversations($this->user);
        $found = $this->conversations($conversations, array_map('strval', array_keys($update)))->keyBy('id');
        $updated = [];
        $not_updated = [];
        foreach ($update as $id => $patch) {
            try {
                $this->update($found->get((int) $id), $patch);
                $updated[(string) $id] = null;
            } catch (SetError $e) {
                $not_updated[(string) $id] = $e->toArray();
            }
        }

        return [
            'accountId'    => Session::ACCOUNT_ID,
            'oldState'     => null,
            'newState'     => $conversations->state(),
            'created'      => null,
            'updated'      => $updated ?: null,
            'destroyed'    => null,
            'notCreated'   => null,
            'notUpdated'   => $not_updated ?: null,
            'notDestroyed' => null,
        ];
    }

    protected function update($conversation, $patch)
    {
        if (!$conversation) {
            throw new SetError('notFound');
        }
        if (!is_array($patch) || ($patch && array_is_list($patch))) {
            throw new SetError('invalidPatch', 'A patch is an object.');
        }
        foreach ($patch as $path => $value) {
            if (!in_array($path, ['isOnLegalHold', 'visitor/isBlocked'], true)) {
                throw new SetError('invalidProperties', 'Not set here.', [$path]);
            }
            if (!is_bool($value)) {
                throw new SetError('invalidProperties', $path.' is true or false.', [$path]);
            }
        }
        if (array_key_exists('isOnLegalHold', $patch) && !$this->user->isAdmin()) {
            throw new SetError('forbidden', __('Not enough permissions'));
        }
        if (array_key_exists('visitor/isBlocked', $patch) && !Visitor::where('conversation_id', $conversation->id)->exists()) {
            throw new SetError('invalidProperties', 'Not a website chat.', ['visitor/isBlocked']);
        }
        if (array_key_exists('isOnLegalHold', $patch) && $patch['isOnLegalHold'] != (bool) $conversation->retention_hold_at) {
            // Retention (Settings » Retention) never deletes a conversation on legal hold.
            $conversation->retention_hold_at = $patch['isOnLegalHold'] ? now() : null;
            $conversation->retention_hold_by = $patch['isOnLegalHold'] ? $this->user->id : null;
            $conversation->save();
        }
        if (array_key_exists('visitor/isBlocked', $patch) && $patch['visitor/isBlocked'] != Spam::isBlocked($conversation)) {
            $patch['visitor/isBlocked'] ? Spam::block($conversation) : Spam::unblock($conversation);
        }
    }

    /**
     * The user's conversations among these IDs (not drafts: those are written on their own page).
     */
    protected function conversations(Conversations $conversations, array $ids)
    {
        $numbers = array_filter($ids, fn ($id) => ctype_digit($id));

        return ($numbers ? $conversations->visible(Conversation::whereIn('id', $numbers))->with(['mailbox', 'customer'])->get() : collect())
            ->filter(fn ($conversation) => $conversation->state != Conversation::STATE_DRAFT && $this->user->can('view', $conversation))
            ->values();
    }

    protected function object(Conversation $conversation)
    {
        $user = $this->user;
        $unavailable = $conversation->isChatUnavailable();
        $allowed = ConversationActionButtons::getActions($conversation, $user, $conversation->mailbox);
        $actions = [];
        foreach (self::ACTIONS as $action) {
            $actions[$action] = isset($allowed[$action]);
        }
        $visitors = $conversation->channel == \App\WebChat\WebChat::CHANNEL
            ? Visitor::where('conversation_id', $conversation->id)->orderBy('updated_at', 'desc')->get() : collect();
        $visitor = null;
        if ($visitors->isNotEmpty()) {
            // What the website says about them when they're signed in there (App\WebChat\Identity): plan, account ID.
            $data = [];
            foreach ((array) json_decode((string) $visitors->whereNotNull('data')->first()?->data, true) as $name => $value) {
                if (is_scalar($value)) {
                    $data[] = ['name' => ucfirst(str_replace(['_', '-'], ' ', (string) $name)), 'value' => (string) $value];
                }
            }
            $visitor = [
                'isBlocked' => $visitors->whereNotNull('blocked_at')->isNotEmpty(),
                'page'      => $visitors->whereNotNull('page')->first()?->page,
                'data'      => $data,
            ];
        }

        return [
            'id'               => (string) $conversation->id,
            'actions'          => $actions,
            'aiDrafts'         => !$unavailable && Drafts::allowed($user, $conversation),
            'aiAgentAsking'    => ChatAgent::handles($conversation),
            'chatUnavailable'  => $unavailable,
            'unspamStatus'     => $conversation->isSpam() ? $this->unspamStatus($conversation) : null,
            'isOnLegalHold'    => $user->isAdmin() ? (bool) $conversation->retention_hold_at : null,
            'visitor'          => $visitor,
            'senderTimeOffset' => \App\Misc\SenderTime::offset($conversation),
            'isTranslated'     => ChatTranslation::isOn($conversation),
            'aiTokens'         => \App\Ai\Usage::forConversation($conversation),
            'workflows'        => \App\Workflow::activeFor($conversation->mailbox_id, \App\Workflow::TYPE_MANUAL)
                ->map(fn ($workflow) => ['id' => (string) $workflow->id, 'name' => (string) $workflow->name])->values()->all(),
        ];
    }

    /**
     * Not Spam: the status it had before it was marked as spam.
     */
    protected function unspamStatus(Conversation $conversation)
    {
        return (int) ($conversation->threads()
            ->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->where('status', '!=', Thread::STATUS_SPAM)
            ->where('type', Thread::TYPE_LINEITEM)
            ->where('action_type', Thread::ACTION_TYPE_STATUS_CHANGED)
            ->value('status') ?: Thread::STATUS_ACTIVE);
    }
}
