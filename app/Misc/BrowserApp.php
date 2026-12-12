<?php

namespace App\Misc;

use App\Conversation;
use App\Folder;
use App\Jmap\Api;
use App\Jmap\Session;
use App\User;

/**
 * The app the browser runs (public/js/app, ES modules with Preact): its import map, what it needs
 * to know (the user, their language, the words it shows) and, for a folder's page, the API's
 * answers it draws the list from at once (layouts/app, conversations/partials/app_list).
 */
class BrowserApp
{
    /**
     * Where the browser finds each module: the libraries (public/js/lib, dev/js-libs.php),
     * FruitUI's components, and the app's own modules, each address versioned by its file so a
     * release reaches browsers at once.
     */
    public static function importMap()
    {
        $libraries = json_decode((string) @file_get_contents(public_path('js/lib/importmap.json')), true)['imports'] ?? [];
        $imports = array_map(fn ($path) => asset($path), $libraries);
        $imports['fruitui/preact'] = self::versioned('vendor/fruitui/preact.js');
        foreach (self::modules() as $path) {
            $imports[asset($path)] = self::versioned($path);
        }

        return ['imports' => $imports];
    }

    /**
     * Every module the app loads, to fetch at once rather than one import after another.
     */
    public static function preloads()
    {
        return array_values(self::importMap()['imports']);
    }

    /**
     * The app's entry module.
     */
    public static function entry()
    {
        return self::versioned('js/app/main.js');
    }

    protected static function modules()
    {
        return array_map(fn ($file) => 'js/app/'.basename($file), glob(public_path('js/app/*.js')) ?: []);
    }

    protected static function versioned($path)
    {
        $file = public_path($path);

        return asset($path).(is_file($file) ? '?v='.filemtime($file) : '');
    }

    /**
     * What the app needs to know besides the API: who the user is, their language and time zone,
     * and the words it shows, in their language.
     */
    public static function config(User $user)
    {
        $locale = app()->getLocale();
        $statuses = [];
        foreach (array_keys(Conversation::STATUS_TONES) as $status) {
            $statuses[$status] = ['name' => Conversation::statusCodeToName($status), 'tone' => Conversation::STATUS_TONES[$status]];
        }

        return [
            'user'      => (string) $user->id,
            'locale'    => $locale,
            'timezone'  => $user->timezone ?: config('app.timezone'),
            'hour12'    => $user->time_format == User::TIME_FORMAT_12,
            'api'       => ['url' => route('jmap.api'), 'account' => Session::ACCOUNT_ID, 'using' => [Session::CORE, Session::TALLPORT]],
            // A conversation's address to share: its ID in place of 0.
            'share_url' => route('conversations.view', ['id' => 0]),
            'may_delete' => $user->can('delete', new Conversation()),
            'times'     => \App\Inbox\Sync::times($locale),
            'statuses'  => $statuses,
            'folder_types' => [
                'unassigned' => Folder::TYPE_UNASSIGNED, 'mine' => Folder::TYPE_MINE, 'starred' => Folder::TYPE_STARRED,
                'drafts' => Folder::TYPE_DRAFTS, 'assigned' => Folder::TYPE_ASSIGNED, 'closed' => Folder::TYPE_CLOSED,
                'deleted' => Folder::TYPE_DELETED, 'spam' => Folder::TYPE_SPAM, 'known' => array_keys(Folder::$types),
            ],
            'is_admin'  => $user->isAdmin(),
            'may_delete_attachments' => \App\Http\Controllers\AttachmentsController::canDelete($user),
            'translation_chars' => \App\Ai\Summaries::MAX_THREAD_CHARS,
            // Addresses with :name for each value.
            'urls'      => [
                'conversation'       => route('conversations.view', ['id' => ':id']),
                'ajax_html'          => route('conversations.ajax_html', ['action' => ':action']),
                'new_conversation'   => route('conversations.create', ['mailbox_id' => ':mailbox']),
                'clone_conversation' => route('conversations.clone_conversation.submit', ['mailbox_id' => ':mailbox', 'from_thread_id' => ':thread']),
            ],
            'labels'    => self::labels(),
        ];
    }

    /**
     * The words the app shows (key => English); a line with plural forms (|) is chosen in the
     * browser, as trans_choice() chooses.
     */
    const LABELS = [
        'sort_by' => 'Sort By', 'waiting_since' => 'Waiting Since', 'closed' => 'Closed', 'last_updated' => 'Last Updated',
        'deleted' => 'Deleted', 'last_activity' => 'Last Activity', 'date_sent' => 'Date Sent', 'number' => 'Number',
        'conversation' => 'Conversation', 'filter' => 'Filter', 'show' => 'Show', 'unread' => 'Unread', 'status' => 'Status',
        'any_status' => 'Any Status', 'assigned_to' => 'Assigned To', 'anyone' => 'Anyone', 'me' => 'Me',
        'clear_filters' => 'Clear Filters', 'conversations' => 'Conversations', 'selected' => ':count selected',
        'selected_conversations' => 'Selected conversations', 'assignee' => 'Assignee', 'delete' => 'Delete', 'more' => 'More',
        'mark_read' => 'Mark as Read', 'mark_unread' => 'Mark as Unread', 'clear_selection' => 'Clear Selection',
        'delete_confirm' => 'Delete the conversations?', 'select_conversation' => 'Select Conversation',
        'mailbox' => ':name mailbox', 'phone' => 'Phone', 'attachments' => 'Attachments',
        'expired' => 'Expired', 'expired_title' => 'Expired by retention: deleted for good unless restored or the customer writes again.',
        'spam' => 'Spam', 'drafts' => 'Drafts', 'replying' => ':user is replying', 'viewing' => ':user is viewing',
        'actions' => 'Conversation Actions', 'actions_for' => 'Actions for :count conversation|Actions for :count conversations',
        'open_new_tab' => 'Open in New Tab', 'copy_link' => 'Copy Link', 'copied' => 'Copied', 'star' => 'Star',
        'unstar' => 'Unstar', 'assign_to_me' => 'Assign to Me', 'reopen' => 'Reopen', 'close' => 'Close',
        'empty' => 'There are no conversations here', 'assignee_updated' => 'Assignee updated', 'status_updated' => 'Status updated',
        'starred' => 'Starred', 'unstarred' => 'Unstarred', 'deleted_toast' => 'Conversations deleted', 'undo' => 'Undo',
        'created_by' => 'Created by :person', 'last_reply_by' => 'Last reply by :person',
        'customer' => 'Customer', 'user' => 'User', 'just_now' => 'Just now', 'count' => ':count conversation|:count conversations',
        'error' => 'Error occurred. Please try again later.',
        // The open conversation (js/app/pane.js).
        'star_conversation' => 'Star Conversation', 'unstar_conversation' => 'Unstar Conversation', 'subject' => 'Subject', 'save' => 'Save',
        'summary' => 'Summary', 'conversation_history' => 'Conversation History', 'jump_to_latest' => 'Jump to Latest', 'today' => 'Today',
        'yesterday' => 'Yesterday', 'received' => 'Received: :date', 'sent' => 'Sent: :date', 'outgoing_emails' => 'Outgoing Emails',
        'more_actions' => 'More Actions', 'auto_reply' => 'Auto Reply', 'message_actions' => 'Message actions', 'event_actions' => 'Event actions',
        'show_more' => 'Show More', 'show_less' => 'Show Less', 'signature' => 'Signature', 'you' => 'you', 'assigned' => 'Assigned to',
        'unassigned' => 'Unassigned', 'sent_in' => 'Sent to the customer in :language', 'as_sent' => 'As sent to the customer',
        'translated_from' => 'Translated from :language', 'as_written' => 'As the customer wrote it', 'not_translated' => 'Not translated',
        'not_sent' => 'Message not sent to customer', 'bounced' => 'Message bounced (:link)', 'retry' => 'Retry', 'log' => 'Log', 'view_log' => 'View log',
        'translating' => 'Translating…', 'customer_viewed' => 'Customer viewed :when', 'draft' => 'Draft', 'are_forwarding' => 'are forwarding',
        'note' => 'Note', 'forward' => 'Forward', 'bounce_for' => 'This is a bounce message for :link', 'bounce' => 'This is a bounce message.',
        'forwarded' => 'This is a forwarded conversation.', 'original_conversation' => 'Original conversation: :forward_parent_conversation_number',
        'forwarded_by' => ':person forwarded this conversation. Forwarded conversation: :forward_child_conversation_number',
        'only_first' => 'Only the first :count characters were translated.', 'edited_by' => 'Edited by :whom :when', 'edited' => 'Edited :when',
        'hide' => 'Hide', 'show_before_editing' => 'Show Before Editing', 'workflow' => 'Triggered by the :workflow workflow', 'from' => 'From',
        'to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc', 'attachment_actions' => 'Attachment actions', 'download_all' => 'Download all',
        'delete_file' => 'Delete :file_name?', 'show_images' => 'Show Images', 'always_show_images' => 'Always Show Images from :customer',
        'images_not_shown' => 'Images from other servers are not shown.', 'other_conversations' => 'Other conversations: :count',
        'other_channels' => 'Other channels: :channels', 'delivery_notice_for' => 'Delivery notice for :link', 'original_message' => 'Original Message',
        'date' => 'Date', 'delivery_report' => 'Delivery Report', 'edit' => 'Edit', 'discard_draft' => 'Discard this draft?', 'discard' => 'Discard',
        'sender_time' => 'Sent at :time their time (GMT:offset)', 'translate' => 'Translate', 'new_conversation' => 'New Conversation',
        'clone_conversation' => 'Clone Conversation', 'show_original' => 'Show Original', 'print' => 'Print',
    ];

    protected static function labels()
    {
        return array_map(fn ($text) => __($text), self::LABELS);
    }

    /**
     * A folder's list as the API gives it, for the first page to draw at once: the folders,
     * mailboxes and people, the folder's first conversations (in its order) and who has them open.
     */
    public static function listData(User $user, Folder $folder)
    {
        $ids = ['resultOf' => 'query', 'name' => 'Conversation/query', 'path' => '/ids'];
        $account = ['accountId' => Session::ACCOUNT_ID];
        [$status, $response] = (new Api($user))->handle(json_encode([
            'using'       => [Session::CORE, Session::TALLPORT],
            'methodCalls' => [
                ['Folder/get', $account + ['ids' => null], 'folders'],
                ['Mailbox/get', $account + ['ids' => null], 'mailboxes'],
                ['User/get', $account + ['ids' => null], 'users'],
                ['Conversation/query', $account + ['filter' => ['folderId' => (string) $folder->id], 'limit' => 100, 'calculateTotal' => true], 'query'],
                ['Conversation/get', $account + ['#ids' => $ids], 'conversations'],
                ['Presence/get', $account + ['#ids' => $ids], 'presence'],
            ],
        ]));

        return $status == 200 ? $response['methodResponses'] : [];
    }

    /**
     * The open conversation and its messages as the API gives them, for the page to draw at once
     * (js/app/messages.js seed()).
     */
    public static function paneData(User $user, Conversation $conversation)
    {
        $account = ['accountId' => Session::ACCOUNT_ID];
        [$status, $response] = (new Api($user))->handle(json_encode([
            'using'       => [Session::CORE, Session::TALLPORT],
            'methodCalls' => [
                ['Conversation/get', $account + ['ids' => [(string) $conversation->id]], 'c'],
                ['Message/query', $account + ['filter' => ['conversationId' => (string) $conversation->id]], 'q0'],
                ['Message/get', $account + ['#ids' => ['resultOf' => 'q0', 'name' => 'Message/query', 'path' => '/ids']], 'g0'],
            ],
        ]));

        return $status == 200 ? $response['methodResponses'] : [];
    }
}
