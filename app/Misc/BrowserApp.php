<?php

namespace App\Misc;

use App\Conversation;
use App\Folder;
use App\Jmap\Api;
use App\Jmap\Session;
use App\Mailbox;
use App\TeamMessage;
use App\User;

/**
 * The app the browser runs (public/js/app, ES modules with Preact): its import map, what it needs
 * to know (the user, their language), the words it shows (words()), the window the page loaded has
 * (layouts/app) and its sidebar; what its pages show, it asks the API.
 */
class BrowserApp
{
    /**
     * Where the browser finds each module: the libraries (public/js/lib, dev/js-libs.php),
     * FruitUI's components, and the app's own modules, each address versioned by its file so a
     * release reaches browsers at once.
     */
    public static function importMap($guest = false)
    {
        $libraries = json_decode((string) @file_get_contents(public_path('js/lib/importmap.json')), true)['imports'] ?? [];
        $imports = array_map(fn ($path) => asset($path), $libraries);
        $imports['fruitui/preact'] = self::versioned('vendor/fruitui/preact.js');
        // The rich editor (TipTap), loaded when a composer shows.
        $imports['fruitui/preact-editor'] = self::versioned('vendor/fruitui/preact-editor.js');
        // The words it shows, in the user's language (words()).
        $imports['tallport/labels'] = self::wordsUrl();
        foreach (self::modules() as $path) {
            $imports[asset($path)] = self::versioned($path);
        }
        if ($guest) {
            $own = array_map(fn ($name) => asset('js/app/'.$name.'.js'), ['api', 'config', 'icons', 'passkeys']);
            $needed = array_merge(['preact', 'preact/hooks', 'htm', 'htm/preact', 'fruitui/preact', 'tallport/labels'], $own);
            $imports = array_intersect_key($imports, array_flip($needed));
        }

        return ['imports' => $imports];
    }

    /**
     * Every module the app loads, to fetch at once rather than one import after another.
     */
    public static function preloads($guest = false)
    {
        return array_values(self::importMap($guest)['imports']);
    }

    /**
     * The app's entry module; on a page before signing in, that page's.
     */
    public static function entry($guest = false)
    {
        return self::versioned('js/app/'.($guest ? 'guest' : 'main').'.js');
    }

    /**
     * A page before signing in (the guest view), drawn in the browser (js/app/guest.js): which one it
     * is, where its forms go, and what modules add to them. $more is what only that page needs.
     */
    public static function guest($page, array $more = [])
    {
        return view('guest', ['guest' => $more + [
            'page'     => $page,
            'title'    => __(self::PAGE_LABELS['guest']['title_'.$page]),
            'app_name' => \Eventy::filter('layout.title.name', config('app.name', 'Tallport')),
            'urls'     => [
                'login'            => route('login'),
                'two_factor'       => route('two-factor.login'),
                'password_request' => route('password.request'),
                'password_email'   => route('password.email'),
                'password_reset'   => route('password.update'),
                'passkey_options'  => route('passkey.login-options'),
                'passkey_login'    => route('passkey.login'),
            ],
            'login'    => [
                'before'         => self::printed(fn () => \Eventy::action('login_form.before')),
                'before_submit'  => self::printed(fn () => \Eventy::action('login_form.before_submit')),
                'after'          => self::printed(fn () => \Eventy::action('login_form.after')),
                'submit_class'   => self::printed(fn () => \Eventy::action('login_form.submit_class')),
                'submit_attrs'   => self::printed(fn () => \Eventy::action('login_form.submit_attrs')),
                'password_reset' => (bool) \Eventy::filter('auth.password_reset_available', true),
            ],
            'trusted_days' => \App\Auth\TrustedDevices::DAYS,
        ]]);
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
     * What the app needs to know besides the API: who the user is, their language and time zone
     * (the words it shows come as a module of their own: words()).
     */
    public static function config(User $user)
    {
        $locale = app()->getLocale();
        $team_room = TeamMessage::roomFor($user);
        $statuses = [];
        foreach (array_keys(Conversation::STATUS_TONES) as $status) {
            $statuses[$status] = ['name' => Conversation::statusCodeToName($status), 'tone' => Conversation::STATUS_TONES[$status]];
        }

        return [
            'user'      => (string) $user->id,
            'locale'    => $locale,
            'timezone'  => $user->timezone ?: config('app.timezone'),
            'hour12'    => $user->time_format == User::TIME_FORMAT_12,
            // The session's state now: when an answer's differs (an update), the app loads anew.
            'api'       => ['url' => route('jmap.api'), 'upload' => Session::uploadUrl(), 'account' => Session::ACCOUNT_ID, 'using' => [Session::CORE, Session::TALLPORT], 'session' => Session::state($user)],
            // Push (js/app/push.js): its address, and the events since the page was made.
            'push'      => ['url' => str_replace(['{types}', '{closeafter}', '{ping}'], ['*', 'no', '15'], Session::eventSourceUrl()), 'since' => \App\Push\Broadcaster::latest()],
            'app_name'  => \Eventy::filter('layout.title.name', config('app.name', 'Tallport')),
            // Around the pages (js/app/shell.js): the brand atop the sidebar, the footer, and FruitUI's
            // words (in its own translations): a splitter's width read aloud, confirmations and dialogs.
            'frame'     => [
                'brand'  => view('partials/app_sidebar_brand')->render(),
                'footer' => self::footer($user),
                'pixels' => __('{count} pixels'),
                'words'  => [
                    'ok'      => __('OK'),
                    'cancel'  => __('Cancel'),
                    'close'   => __('Close'),
                    'loading' => __('Loading…'),
                    'failed'  => __('Could not load this content.'),
                    'retry'   => __('Try Again'),
                ],
            ],
            // A conversation's address to share: its ID in place of 0.
            'share_url' => route('conversations.view', ['id' => 0]),
            'may_delete' => $user->can('delete', new Conversation()),
            'times'     => \App\Inbox\Sync::times($locale),
            'statuses'  => $statuses,
            // The search page's (js/app/search.js): results a page at a time, the states and types to
            // filter by, and whether the index is ready (its tips).
            'search'    => [
                'page'    => 50,
                'indexed' => \App\Search\ConversationSearch::available(),
                'states'  => array_map(fn ($code) => [$code, Conversation::stateCodeToName($code)], array_keys(Conversation::$states)),
                'types'   => array_map(fn ($code) => [$code, Conversation::typeToName($code)], array_keys(Conversation::$types)),
            ],
            // A customer's Nostr page shows with Nostr in a mailbox (else only with keys: js/app/customer.js).
            'nostr_active' => \App\Nostr\NostrMailbox::anyActive(),
            // A team chat's (js/app/teamchat.js): the newest messages the room opens with, how many it
            // shows at most, how far Load Older and Load Newer move, the largest file, and the room
            // Team Chat opens.
            'team_chat' => [
                'first'       => 60,
                'window'      => \App\Jmap\Types\TeamMessages::WINDOW,
                'page'        => 100,
                'maxFileSize' => \App\Jmap\Blobs::maxSize(),
                'current'     => $team_room ? ['id' => (string) $team_room->id, 'name' => (string) $team_room->name] : null,
            ],
            'folder_types' => [
                'unassigned' => Folder::TYPE_UNASSIGNED, 'mine' => Folder::TYPE_MINE, 'starred' => Folder::TYPE_STARRED,
                'drafts' => Folder::TYPE_DRAFTS, 'assigned' => Folder::TYPE_ASSIGNED, 'closed' => Folder::TYPE_CLOSED,
                'deleted' => Folder::TYPE_DELETED, 'spam' => Folder::TYPE_SPAM, 'known' => array_keys(Folder::$types),
            ],
            // The inbox (js/app/inboxpage.js): the words of folders' addresses (App\Misc\Addresses), and
            // what an admin should know above its list.
            'folder_words' => array_values(Addresses::FOLDER_WORDS),
            'alerts'       => self::alerts(),
            // The sidebar's footer (js/app/sidebar.js), on every page: notifications and the account menu.
            'account'      => self::account($user),
            'is_admin'  => $user->isAdmin(),
            // Settings › Users (UsersController::users()); the own email, for password managers.
            'may_manage_users' => $user->can('create', User::class),
            // The operator's settings (HOSTING.md).
            'is_operator' => $user->can('operate'),
            'email'     => (string) $user->email,
            // Deleting a mailbox asks for one's password, if one has one of one's own (js/app/mailboxsettings.js).
            'has_own_password' => !$user->isDummyPassword(),
            // After changing a conversation's status or assignee: stay in it, else on to the next.
            'stay_in_conversation' => (bool) $user->stay_in_conversation,
            // New Conversation from All Mailboxes: in the mailbox used last (App\Misc\Sidebar).
            'new_conversation_mailbox_id' => Sidebar::newConversationMailboxId($user) ? (string) Sidebar::newConversationMailboxId($user) : null,
            // The languages replies can be translated into (the customer's language, App\Ai\ChatTranslation).
            'languages' => array_map(fn ($code) => [$code, \App\Ai\Settings::optionName($code)], array_keys(\App\Ai\Settings::displayNames())),
            'language_names' => \App\Ai\Settings::displayNames(),
            'may_delete_attachments' => \App\Http\Controllers\AttachmentsController::canDelete($user),
            'translation_chars' => \App\Ai\Summaries::MAX_THREAD_CHARS,
            // What Enter does in a chat's field and in another message's (App\Misc\KeyboardShortcuts).
            'editor_enter' => ['chat' => KeyboardShortcuts::editorEnter('chat'), 'message' => KeyboardShortcuts::editorEnter('message')],
            // The keys that send what's being written, and a new line in a chat (js/app/shortcuts.js).
            'send_keys' => KeyboardShortcuts::SEND,
            'chat_new_line' => KeyboardShortcuts::CHAT_NEW_LINE,
            // Addresses with :name for each value.
            'urls'      => [
                'conversation'       => route('conversations.view', ['id' => ':id']),
                'new_conversation'   => route('conversations.create', ['mailbox_id' => ':mailbox']),
                // The composer's (js/app/composer.js).
                'ai_draft'           => route('ai.drafts.store', ['id' => ':id']),
                'reply_translation'  => route('ai.translations.reply', ['id' => ':id']),
                // The customer inspector's and the list's toolbar (js/app/inspector.js, listbar.js).
                'customer'               => route('customers.update', ['id' => ':id']),
                'customer_conversations' => route('customers.conversations', ['id' => ':id']),
                'customer_nostr'         => route('customers.nostr', ['id' => ':id']),
                'mailbox_settings'       => route('mailboxes.update', ['id' => ':id']),
                // The search and customer pages (js/app/search.js, customer.js).
                'search'                 => route('conversations.search'),
                'customer_merge'         => route('customers.merge', ['id' => ':id']),
                // The sidebar's notifications and Team Chat (js/app/notifications.js, teamchat.js): a room, and the one opened last.
                'team_chat'              => route('mailboxes.team_chat', ['id' => ':id']),
                'chat'                   => route('team_chat'),
                'own_notifications'      => route('own.notifications'),
                // The pages drawn in the browser (js/app/router.js) and those they lead to.
                // Where the app starts: All Mailboxes where there is one, else the dashboard.
                'start'                  => AllMailboxes::isAvailable($user) ? route('mailboxes.all') : route('dashboard'),
                'dashboard'              => route('dashboard'),
                'settings'               => route('settings'),
                'settings_section'       => route('settings', ['section' => ':section']),
                'webhook'                => route('settings.api.webhook', ['id' => ':id']),
                'users'                  => route('users'),
                'user_create'            => route('users.create'),
                'user_profile'           => route('users.profile', ['id' => ':id']),
                'user_permissions'       => route('users.permissions', ['id' => ':id']),
                'user_security'          => route('users.security', ['id' => ':id']),
                'own_profile'            => route('own.profile'),
                'own_password'           => route('own.password'),
                'own_preferences'        => route('own.preferences'),
                'own_security'           => route('own.security'),
                'own_api_keys'           => route('own.api_keys'),
                'enable_push'            => asset('img/enable-push.png'),
                'logs'                   => route('logs'),
                'log'                    => route('logs', ['name' => ':name']),
                'modules'                => route('modules'),
                'module'                 => route('modules.module', ['alias' => ':alias']),
                'system'                 => route('system'),
                'system_updates'         => route('system.updates'),
                'mailboxes'              => route('mailboxes'),
                'mailbox'                => route('mailboxes.view', ['id' => ':id']),
                'mailbox_general'        => route('mailboxes.general', ['id' => ':id']),
                'mailbox_permissions'    => route('mailboxes.permissions', ['id' => ':id']),
                'mailbox_email'          => route('mailboxes.email', ['id' => ':id']),
                'mailbox_email_sending'  => route('mailboxes.connection', ['id' => ':id']),
                'mailbox_email_fetching' => route('mailboxes.connection.incoming', ['id' => ':id']),
                'mailbox_web_chat'       => route('mailboxes.web_chat', ['id' => ':id']),
                'mailbox_telegram'       => route('mailboxes.telegram', ['id' => ':id']),
                'mailbox_matrix'         => route('mailboxes.matrix', ['id' => ':id']),
                'mailbox_nostr'          => route('mailboxes.nostr', ['id' => ':id']),
                'mailbox_greeting'       => route('mailboxes.greeting', ['id' => ':id']),
                'mailbox_auto_reply'     => route('mailboxes.auto_reply', ['id' => ':id']),
                'mailbox_ai'             => route('mailboxes.ai', ['id' => ':id']),
                'mailbox_documentation'  => route('mailboxes.documentation', ['id' => ':id']),
                'mailbox_saved_replies'  => route('mailboxes.saved_replies', ['id' => ':id']),
                'mailbox_saved_reply_new' => route('mailboxes.saved_replies.create', ['id' => ':id']),
                'mailbox_saved_reply'    => route('mailboxes.saved_replies.edit', ['id' => ':id', 'saved_reply_id' => ':reply']),
                'mailbox_workflows'      => route('mailboxes.workflows', ['mailbox_id' => ':id']),
                'mailbox_workflow_new'   => route('mailboxes.workflows.create', ['mailbox_id' => ':id']),
                'mailbox_workflow'       => route('mailboxes.workflows.update', ['mailbox_id' => ':id', 'id' => ':workflow']),
                'workflows'              => route('workflows'),
                'workflow_new'           => route('workflows.create'),
                'workflow'               => route('workflows.update', ['id' => ':workflow']),
                'report_conversations'   => route('reports.conversations'),
                'report_productivity'    => route('reports.productivity'),
                'kb'                     => route('kb'),
                'kb_new'                 => route('kb.create'),
                'kb_article'             => route('kb.article', ['id' => ':id']),
                'kb_edit'                => route('kb.edit', ['id' => ':id']),
                'web_chat_examples'      => \App\WebChat\WebChat::EXAMPLES_URL,
                // Updating Tallport (SystemController::ajax(), js/app/system.js).
                'system_ajax'            => route('system.ajax'),
            ],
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
        // The sidebar (js/app/sidebar.js): its headings, and its rows' names for screen readers.
        'mailboxes' => 'Mailboxes', 'mailbox_heading' => 'Mailbox', 'navigation' => 'Navigation', 'account' => 'Account',
        'toggle_navigation' => 'Toggle Navigation', 'inbox_back' => 'Inbox', 'search_settings' => 'Search Settings',
        'no_settings_found' => 'No Settings Found', 'offline_copy' => 'Offline: showing the copy saved in this browser.',
        'offline_unavailable' => 'Not available offline.',
        'row_unread' => ':mailbox, :count unread', 'row_read' => ':mailbox, conversations for you, all read',
        'row_muted' => ':label, notifications muted', 'for_you_read' => 'Conversations for you, all read',
        'team_chat_unread' => 'Team Chat, :count unread', 'keyboard_shortcuts' => 'Keyboard Shortcuts', 'log_out' => 'Log Out',
        'expired' => 'Expired', 'expired_title' => 'Expired by retention: deleted for good unless restored or the customer writes again.',
        'spam' => 'Spam', 'drafts' => 'Drafts', 'replying' => ':user is replying', 'viewing' => ':user is viewing',
        'actions' => 'Conversation Actions', 'actions_for' => 'Actions for :count conversation|Actions for :count conversations',
        'open_new_tab' => 'Open in New Tab', 'copy_link' => 'Copy Link', 'copied' => 'Copied', 'star' => 'Star',
        'unstar' => 'Unstar', 'assign_to_me' => 'Assign to Me', 'reopen' => 'Reopen', 'close' => 'Close',
        'empty' => 'There are no conversations here', 'assignee_updated' => 'Assignee updated', 'status_updated' => 'Status updated',
        'starred' => 'Starred', 'unstarred' => 'Unstarred', 'deleted_toast' => 'Conversations deleted', 'undo' => 'Undo',
        'created_by' => 'Created by :person', 'last_reply_by' => 'Last reply by :person',
        'customer' => 'Customer', 'search_conversations' => 'Search conversations', 'user' => 'User', 'just_now' => 'Just now', 'count' => ':count conversation|:count conversations',
        'error' => 'Error occurred. Please try again later.',
        // A page that couldn't be loaded (js/app/router.js).
        'loading' => 'Loading', 'page_failed' => 'Something went wrong. Try again.', 'try_again' => 'Try Again',
        // The open conversation (js/app/pane.js).
        'star_conversation' => 'Star Conversation', 'unstar_conversation' => 'Unstar Conversation', 'subject' => 'Subject', 'save' => 'Save',
        'summary' => 'Summary', 'conversation_history' => 'Conversation History', 'jump_to_latest' => 'Jump to Latest', 'today' => 'Today',
        // Whether it reads like research (App\Ai\Research).
        'research_likely' => 'This reads like research, not a customer’s need.', 'research_possible' => 'This might be research, not a customer’s need.',
        'research_marked' => ':user marked this as research.', 'research_earlier' => 'This customer was marked as research in conversation #:number.',
        'research_advice' => 'Point to the documentation instead of restating it, and share nothing it doesn’t publish.',
        'research_why' => 'Why', 'research_questions' => 'Questions: :count', 'research_subjects' => 'Subjects: :count',
        'research_answered' => 'Answered in the documentation: :count', 'research_sensitive' => 'Asks for details the documentation doesn’t publish: :details',
        'research_many_subjects' => 'Many questions on unrelated subjects', 'research_documented' => 'Asks what the documentation already answers',
        'research_cant_find' => 'Says they can’t find information that is published', 'research_expert_but_lost' => 'Expert questions, yet can’t find basic information',
        'research_written_confirmation' => 'Wants statements confirmed in writing', 'research_questionnaire' => 'Reads like a questionnaire or review checklist',
        'research_business_internals' => 'Asks how the business is run, not how to use it', 'research_widening' => 'Each answer brings new questions',
        'research_no_own_need' => 'No situation or problem of their own', 'research_answer' => 'Research', 'research_genuine' => 'Genuine',
        'research_answer_help' => 'Keep the warning, also on this customer’s later conversations', 'research_genuine_help' => 'Hide the warning for this conversation',
        'research_hidden' => 'Warning hidden',
        'yesterday' => 'Yesterday', 'received' => 'Received: :date', 'sent' => 'Sent: :date', 'outgoing_emails' => 'Outgoing Emails',
        'more_actions' => 'More Actions', 'auto_reply' => 'Auto Reply', 'message_actions' => 'Message actions', 'event_actions' => 'Event actions',
        'show_more' => 'Show More', 'show_less' => 'Show Less', 'signature' => 'Signature', 'you' => 'you', 'assigned' => 'Assigned to',
        'unassigned' => 'Unassigned', 'sent_in' => 'Sent to the customer in :language', 'as_sent' => 'As sent to the customer',
        'translated_from' => 'Translated from :language', 'as_written' => 'As the customer wrote it', 'not_translated' => 'Not translated',
        'quick_translation_from' => 'Quick translation from :language', 'improving_translation' => 'Improving the translation…',
        'not_sent' => 'Message not sent to customer', 'bounced' => 'Message bounced (:link)', 'retry' => 'Retry', 'log' => 'Log', 'view_log' => 'View log',
        'translating' => 'Translating…', 'customer_viewed' => 'Customer viewed :when', 'draft' => 'Draft', 'are_forwarding' => 'are forwarding',
        'note' => 'Note', 'forward' => 'Forward', 'bounce_for' => 'This is a bounce message for :link', 'bounce' => 'This is a bounce message.',
        'forwarded' => 'This is a forwarded conversation.', 'original_conversation' => 'Original conversation: :forward_parent_conversation_number',
        'forwarded_by' => ':person forwarded this conversation. Forwarded conversation: :forward_child_conversation_number',
        'only_first' => 'Only the first :count characters were translated.', 'edited_by' => 'Edited by :whom :when', 'edited' => 'Edited :when',
        'hide' => 'Hide', 'show_before_editing' => 'Show Before Editing', 'workflow' => 'Triggered by the :workflow workflow', 'from' => 'From',
        'to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc', 'attachment_actions' => 'Attachment actions', 'download_all' => 'Download all',
        // The attachment viewer (js/app/viewer.js), and the logs' pages.
        'previous' => 'Previous', 'next' => 'Next', 'download' => 'Download',
        'delete_file' => 'Delete :file_name?', 'show_images' => 'Show Images', 'always_show_images' => 'Always Show Images from :customer',
        'images_not_shown' => 'Images from other servers are not shown.', 'other_conversations' => 'Other conversations: :count',
        'other_channels' => 'Other channels: :channels', 'delivery_notice_for' => 'Delivery notice for :link', 'original_message' => 'Original Message',
        'date' => 'Date', 'delivery_report' => 'Delivery Report', 'edit' => 'Edit', 'discard_draft' => 'Discard this draft?', 'discard' => 'Discard',
        'sender_time' => 'Sent at :time their time (GMT:offset)', 'translate' => 'Translate', 'new_conversation' => 'New Conversation',
        'clone_conversation' => 'Clone Conversation', 'show_original' => 'Show Original', 'print' => 'Print', 'cancel' => 'Cancel',
        // The composer (js/app/composer.js).
        'reply' => 'Reply', 'reply_to' => 'Reply to :name', 'message_to' => 'Message :name', 'note_for_team' => 'Note for your team',
        'add_a_message' => 'Add a message', 'add_note' => 'Add Note', 'send' => 'Send', 'send_reply' => 'Send Reply',
        'send_closed' => 'Send & Close', 'send_active' => 'Send & Active', 'send_pending' => 'Send & Pending',
        'note_closed' => 'Add Note & Close', 'note_active' => 'Add Note & Active', 'note_pending' => 'Add Note & Pending',
        'forward_closed' => 'Forward & Close', 'forward_active' => 'Forward & Active', 'forward_pending' => 'Forward & Pending',
        'more_send_options' => 'More Send Options', 'email_address' => 'Email Address', 'assign_to' => 'Assign to',
        'upload_attachments' => 'Upload Attachments', 'attachment_not_found' => 'Attachment not found', 'saved_replies' => 'Saved Replies', 'knowledge_base' => 'Knowledge Base',
        'search' => 'Search', 'no_saved_replies' => 'No saved replies yet.', 'save_as_saved_reply' => 'Save as saved reply', 'name' => 'Name',
        'paste_plain' => 'Paste as Plain Text', 'saved' => 'Saved', 'save_draft' => 'Save Draft', 'remove' => 'Remove',
        'draft_with_ai' => 'Draft with AI', 'ai_agent_asking' => 'Draft with AI is available once the AI hands this conversation to your team.', 'message' => 'Message', 'enter_to_send' => 'Enter to send, Shift+Enter for a new line.',
        'noreply' => ':email looks like an address that does not read replies.',
        'switch_to_note' => 'This reply will go to the customer. :%switch_start%Switch to a note:%switch_end% if you are replying to :user_name.',
        'attachment_reminder' => 'You mentioned :phrase but there is no attachment. Send anyway?', 'send_anyway' => 'Send Anyway',
        'please_enter_message' => 'Please enter a message', 'sending' => 'Sending', 'writing_reply' => ':user is writing a reply',
        'translation_failed' => 'The reply could not be translated: :error', 'send_as_written' => 'Send as Written',
        'translation' => 'Translation', 'will_be_sent_in' => 'Will be sent in :language', 'send_translation' => 'Send Translation',
        'quick_translation_into' => 'Quick translation into :language', 'send_quick_translation' => 'Send Quick Translation',
        'ai_draft' => 'AI Draft', 'drafting' => 'Drafting…', 'ai_documentation' => 'Searching the documentation…',
        'ai_customer_context' => 'Asking for the customer\'s details…', 'ai_thinking' => 'Thinking…', 'ai_failed' => 'Could not draft a reply.',
        'low_confidence' => 'Low Confidence', 'medium_confidence' => 'Medium Confidence', 'high_confidence' => 'High Confidence',
        'dismiss_draft_details' => 'Dismiss Draft Details', 'dismiss' => 'Dismiss', 'insert_into_reply' => 'Insert Into Reply',
        'draft_again' => 'Draft Again', 'notes' => 'Notes', 'documentation_used' => 'Documentation Used',
        // FruitUI's editor and token field.
        'text_formatting' => 'Text formatting', 'formatting' => 'Formatting', 'bold' => 'Bold', 'italic' => 'Italic', 'bullets' => 'Bullets',
        'numbered_list' => 'Numbered List', 'quote' => 'Quote', 'link' => 'Link', 'image' => 'Image', 'remove_formatting' => 'Remove Formatting',
        'redo' => 'Redo', 'link_address' => 'Link Address', 'image_address' => 'Image Address', 'apply' => 'Apply', 'insert' => 'Insert',
        'remove_link' => 'Remove Link', 'remove_value' => 'Remove {value}', 'removed_value' => 'Removed {value}', 'count_items' => '{count} items',
        'check_value' => 'Check this value before adding it.', 'at_most_characters' => 'Use at most {count} characters.',
        'suggestions' => 'Suggestions', 'count_suggestions' => '{count} suggestions', 'no_suggestions' => 'No suggestions',
        // The toolbar (js/app/toolbar.js).
        'delete_conversation_confirm' => 'Delete this conversation?', 'delete_forever' => 'Delete Forever', 'conversation_deleted' => 'Conversation deleted',
        'conversation_restored' => 'Conversation restored', 'following' => 'Following', 'unfollowed' => 'Unfollowed', 'follow' => 'Follow',
        'unfollow' => 'Unfollow', 'merge' => 'Merge', 'move' => 'Move', 'merge_conversations' => 'Merge Conversations', 'move_conversation' => 'Move Conversation',
        // Merge, Move and Change Customer (js/app/convdialogs.js).
        'merge_warning' => "Merging can't be undone.", 'merge_help' => 'The messages of the conversations you select move into #:number, and those conversations go to Deleted.',
        'merge_search' => 'Search Conversation by Number', 'merge_found' => 'Found #:number', 'merge_none' => 'No conversation #:number',
        'open_conversation' => 'Open Conversation', 'previous_conversations' => 'Previous Conversations', 'conversations_merged' => 'Conversations merged',
        'select_mailbox' => 'Select Mailbox', 'mailbox_email' => 'Or Enter Mailbox Email', 'conversation_moved' => 'Conversation moved',
        'customer_search' => 'Search for a customer by name or email', 'customer_none_create' => 'No customers found. Would you like to create one?',
        'create_customer' => 'Create a New Customer', 'confirm_change_customer' => 'Change the customer to :customer_email?', 'customer_changed' => 'Customer changed',
        'block_visitor' => 'Block Visitor', 'visitor_blocked' => 'Visitor blocked: their messages are dropped.', 'visitor_unblocked' => 'Visitor unblocked.',
        'legal_hold' => 'Legal Hold', 'legal_hold_on' => 'On legal hold: it will not be deleted.', 'legal_hold_lifted' => 'Legal hold lifted.',
        // The keyboard shortcuts' sheet (js/app/shortcuts.js).
        'shortcuts_conversation' => 'In a Conversation', 'shortcuts_writing' => 'Writing', 'shortcuts_list' => 'In the List',
        'shortcuts_everywhere' => 'Everywhere', 'shortcuts_turn_off' => 'Turn them off in your preferences.', 'edit_draft' => 'Edit Draft',
        'assign' => 'Assign', 'star_or_unstar' => 'Star or Unstar', 'send_chat' => 'Send a Chat Message', 'chat_new_line' => 'New Line in a Chat Message',
        'send_message' => 'Send a Reply or Note', 'then' => 'then', 'or' => 'or',
        'restore' => 'Restore', 'not_spam' => 'Not Spam', 'newer' => 'Newer', 'older' => 'Older', 'run_workflow' => 'Run Workflow',
        // The customer inspector (js/app/inspector.js).
        'settings' => 'Settings', 'edit_profile' => 'Edit Profile', 'change_customer' => 'Change Customer', 'hide_external_images' => 'Hide images from other servers',
        'email' => 'Email', 'copy' => 'Copy', 'clear' => 'Clear', 'website' => 'Website', 'page' => 'Page', 'social_profiles' => 'Social Profiles',
        'location' => 'Location', 'address' => 'Address', 'local_time' => 'Local time', 'local_time_title' => 'From the time zone of their latest email',
        'language' => 'Language', 'detect_automatically' => 'Detect Automatically', 'also_reads' => 'also reads :languages', 'reads' => 'Reads :languages',
        'view_all' => 'View all :number', 'ai_tokens' => 'AI: :count tokens',
        // The list's toolbar (js/app/listbar.js) and the pane without a conversation.
        'all_mailboxes' => 'All Mailboxes', 'empty_trash' => 'Empty Trash', 'delete_all' => 'Delete All', 'more_for' => 'More for :name',
        'mailbox_settings' => 'Mailbox Settings', 'mute_notifications' => 'Mute Notifications', 'no_conversation' => 'No conversation selected',
        'choose_conversation' => 'Choose a conversation from the list.',
        // A new conversation (js/app/new.js).
        'type' => 'Type', 'mailbox_field' => 'Mailbox', 'customer_name' => 'Customer Name', 'optional' => '(optional)', 'create' => 'Create',
        'number_pending' => 'Pending', 'author' => 'Author', 'send_separately' => 'Send emails separately to each recipient',
        'deleted_draft' => 'Deleted draft',
        // The search page (js/app/search.js) and a customer's pages (customer.js).
        'filters' => 'Filters', 'remove_filter' => 'Remove Filter', 'search_tips' => 'Search Tips', 'recent' => 'Recent',
        'customers' => 'Customers', 'no_customers' => 'No customers found', 'assigned_filter' => 'Assigned', 'state' => 'State',
        'attachment_name' => 'Attachment Name', 'body' => 'Body', 'id' => 'ID', 'after' => 'After', 'before' => 'Before', 'yes' => 'Yes', 'no' => 'No',
        'tip_words' => 'all words, anywhere in the conversation', 'tip_phrase' => 'words in this order', 'tip_without' => 'without this word',
        'tip_sender' => 'sender', 'tip_recipient' => 'recipient', 'tip_number' => 'conversation number',
        'no_matches' => 'No matches', 'choose_date' => 'Choose Date', 'previous_month' => 'Previous Month', 'next_month' => 'Next Month',
        'customer_profile' => 'Customer Profile', 'profile' => 'Profile', 'first_name' => 'First Name', 'last_name' => 'Last Name',
        'company' => 'Company', 'job_title' => 'Job Title', 'photo' => 'Photo', 'languages' => 'Languages',
        'no_translation_needed' => 'No Translation Needed', 'sent_as_written' => 'Replies in these languages are sent as written.',
        'retention' => 'Retention', 'hold_since' => 'Since :date, by :user.', 'hold_never_delete' => 'Never delete this customer or their conversations.',
        'contact' => 'Contact', 'add_email' => 'Add an email address', 'add_phone' => 'Add a phone number', 'add_website' => 'Add a website',
        'add_social_profile' => 'Add a social profile', 'country' => 'Country', 'city' => 'City', 'zip' => 'ZIP', 'save_profile' => 'Save Profile',
        'customer_saved' => 'Customer saved successfully.', 'unsaved_changes' => 'You have unsaved changes.',
        'email_moved' => 'Email :tag_email_begin:email:tag_email_end has been moved from another customer:  :a_begin:customer:a_end.',
        'merge_with' => 'Merge With', 'search_customer' => 'Search for a customer by name or email', 'customers_merged' => 'Customers merged successfully',
        'nostr' => 'Nostr', 'nostr_footer' => 'Messages from any of these public keys are added to this customer\'s Nostr conversations. Replies go to the key that wrote last.',
        'label' => 'Label', 'public_key' => 'Public Key', 'source' => 'Source', 'last_message' => 'Last message', 'label_placeholder' => 'e.g. iPhone app',
        'save_label' => 'Save label', 'remove_key_confirm' => 'Remove this key from the customer?', 'no_keys' => 'No Nostr public keys are linked to this customer yet.',
        'link_key' => 'Link a Public Key', 'key_help' => 'npub, nprofile or 64 character hex key.', 'key_label_placeholder' => 'e.g. Personal, Android app',
        'add_key' => 'Add Key', 'key_added' => 'Public key added', 'key_removed' => 'Public key removed', 'label_updated' => 'Label updated',
        // The sidebar's notifications (js/app/notifications.js).
        'notifications' => 'Notifications', 'unread_notifications' => 'Unread Notifications', 'mark_all_read' => 'Mark All as Read',
        'load_more' => 'Load More', 'notifications_soon' => 'Notifications will start showing up here soon',
        'notification_settings' => 'Update your notification settings',
        // A team chat (js/app/teamchat.js).
        'team_title' => ':mailbox Team', 'team_chat' => 'Team Chat', 'back_to_team_chat' => 'Back to Team Chat', 'details' => 'Details', 'back' => 'Back', 'switch_team_chat' => 'Switch Team Chat',
        'room_unread' => ':mailbox, :count unread', 'search_loaded' => 'Search loaded messages', 'show_chat_details' => 'Show Chat Details',
        'team_history' => ':mailbox Team Chat', 'load_older' => 'Load older messages', 'load_newer' => 'Load newer messages',
        'new_messages' => 'New Messages', 'new' => 'New', 'new_message' => 'New message',
        'lost_connection' => 'Lost internet connection', 'connection_restored' => 'Connection restored', 'message_from' => 'Message from :name', 'message_from_pinned' => 'Message from :name, pinned',
        'pin_message' => 'Pin Message', 'room_empty_title' => 'A Room for the Team', 'room_empty' => 'Everyone who works in :mailbox can read and write here.',
        'no_loaded_matches' => 'No matches in loaded messages', 'files_to_send' => 'Attachments to Send', 'remove_name' => 'Remove :name',
        'message_team' => 'Message the :mailbox Team', 'attach_files' => 'Attach Files',
        'team_help' => 'Enter to send, Shift+Enter for a new line, @ to mention a teammate.', 'people' => 'People', 'you_label' => 'You',
        'pinned' => 'Pinned', 'pin_help' => 'Pin a message from its actions to keep it here.', 'recent_files' => 'Recent Files',
        'files_help' => 'Files shared here appear in this list.',
        // Outgoing Emails and Show Original (js/app/messagedialogs.js).
        'emails_to_customers' => 'Emails to Customers', 'notification_emails_to_users' => 'Notification Emails to Users', 'remarks' => 'Remarks',
        'auto_reply_remark' => 'auto reply', 'no_send_attempts' => 'There were no send attempts yet', 'headers' => 'Headers',
        'original_not_stored' => 'The original email was not stored, below is the shortened copy saved in the database.',
        'copy_source' => 'Copy Source', 'copy_headers' => 'Copy Headers', 'authentication' => 'Authentication', 'not_checked' => 'Not checked',
        'delivered_via' => 'Delivered via', 'all_headers' => 'All Headers (:count)', 'download_eml' => 'Download .eml', 'done' => 'Done',
        'copy_failed' => 'Could not copy', 'error_occurred' => 'Error occurred',
    ];

    /**
     * The words the app shows, in the current language: its own (app) and each page's (pages, by
     * PAGE_LABELS' names), which a page adds to the app's (js/app/config.js addLabels()). The
     * browser loads them as a module (LabelsController), kept until they change (wordsUrl()).
     */
    public static function words()
    {
        $app = array_map(fn ($text) => __($text), self::LABELS) + [
            // Laravel's own (lang/<locale>/validation.php): a file too large, too many files.
            'file_too_large' => __('validation.max.file'),
            'too_many_files' => __('validation.max.array'),
        ];
        $pages = [];
        foreach (array_keys(self::PAGE_LABELS) as $page) {
            $pages[$page] = self::pageLabels($page);
        }
        // With this installation's name and sizes in them.
        $app_name = ['app_name' => config('app.name')];
        $pages['users']['photo_help'] = __('Image will be re-sized to :dimensions. JPG, GIF, PNG accepted.', ['dimensions' => config('app.user_photo_size').'x'.config('app.user_photo_size')]);
        $pages['guest']['photo_help'] = __('Only visible in :app_name.', $app_name).' '.$pages['users']['photo_help'];
        $pages['preferences']['notify_user'] = __(self::PAGE_LABELS['preferences']['notify_user'], $app_name);
        $pages['settings']['next_number_help'] = __(self::PAGE_LABELS['settings']['next_number_help'], $app_name);
        $pages['settings']['spread_word_help'] = __(self::PAGE_LABELS['settings']['spread_word_help'], $app_name);
        $pages['mailboxes']['from_name_help'] = strip_tags($pages['mailboxes']['from_name_help']);

        return ['app' => $app, 'pages' => $pages];
    }

    /**
     * Where the browser loads words() from: versioned by what they say, so a browser keeps them
     * until a translation, the language or the installation's name changes.
     */
    public static function wordsUrl()
    {
        $locale = app()->getLocale();

        return route('app.labels', ['locale' => $locale]).'?v='.substr(sha1(json_encode(self::words())), 0, 12);
    }

    /**
     * Words only some pages show (key => English), by page (words()).
     */
    const PAGE_LABELS = [
        'guest' => [
            'title_login' => 'Login', 'title_two_factor' => 'Two-Factor Authentication', 'title_password_request' => 'Reset Password',
            'title_password_reset' => 'Reset Password', 'title_user_setup' => 'User Setup Wizard',
            'email_address' => 'Email Address', 'password' => 'Password', 'confirm_password' => 'Confirm Password', 'remember_me' => 'Remember Me',
            'login' => 'Login', 'forgot_password' => 'Forgot Your Password?', 'passkey_login' => 'Sign In with a Passkey',
            'passkey_failed' => 'The passkey could not be used. Please try again.',
            'code' => 'Code', 'code_help' => 'Enter the code from your authenticator app.', 'recovery_code' => 'Recovery Code',
            'use_recovery_code' => 'Use a recovery code', 'remember_device' => 'Remember this device for :days days',
            'send_reset_link' => 'Send Password Reset Link', 'too_many_attempts' => 'Too many attempts. Please try again in :seconds seconds.',
            'ajax_error' => 'Error occurred. Please check your internet connection and try again.',
            'setup_problem' => 'User Setup Problem',
            'no_invite' => 'No invite was found. Please contact your administrator to have a new invite email sent.',
            'welcome' => 'Welcome to :company_name, :first_name!', 'setup_profile' => "Let's setup your profile.", 'your_email' => 'Your Email',
            'create_password' => 'Create a Password', 'password_help' => 'Your password must be at least 8 characters',
            'job_title' => 'Job Title', 'phone_number' => 'Phone Number', 'optional' => '(optional)', 'timezone' => 'Timezone',
            'time_format' => 'Time Format', 'profile_image' => 'Profile Image', 'photo' => 'Photo', 'save_profile' => 'Save Profile',
        ],
        'dashboard' => [
            'dashboard' => 'Dashboard', 'archived' => 'Archived', 'view_conversations' => 'View conversations',
            'not_configured' => 'Administrator has not configured mailbox connection settings yet.', 'configure' => 'Configure',
            'open_mailbox' => 'Open Mailbox', 'manage_mailboxes' => 'Manage Mailboxes', 'welcome_home' => 'Welcome home!',
        ],
        'report' => [
            'reports' => 'Reports', 'tab_conversations' => 'Conversations', 'tab_productivity' => 'Productivity',
            'conversations_report' => 'Conversations Report', 'productivity_report' => 'Productivity Report',
            'period' => 'Period', 'from' => 'From', 'to' => 'To', 'report_mailbox' => 'Mailbox', 'all_mailboxes' => 'All Mailboxes',
            'type' => 'Type', 'all_types' => 'All Types', 'user' => 'User', 'all_users' => 'All Users',
            'metric_total' => 'Conversations', 'metric_total_help' => 'Conversations with messages from customers or replies in this period.',
            'metric_new' => 'New Conversations', 'metric_new_help' => 'Conversations started in this period, by customers or users.',
            'metric_messages' => 'Messages Received', 'metric_messages_help' => 'Messages from customers.',
            'metric_customers' => 'Customers', 'metric_customers_help' => 'Customers who wrote.',
            'metric_convDay' => 'New per Day', 'metric_convDay_help' => 'New conversations per day on average.',
            'metric_busyDay' => 'Busiest Day', 'metric_busyDay_help' => 'Day of the week with the most new conversations on average.',
            'metric_customersHelped' => 'Customers Helped', 'metric_customersHelped_help' => 'Customers who received replies.',
            'metric_replies' => 'Replies Sent', 'metric_replies_help' => 'Replies to customers, including new conversations started by users.',
            'metric_repliesDay' => 'Replies per Day', 'metric_repliesDay_help' => 'Replies per day on average.',
            'metric_closed' => 'Closed', 'metric_closed_help' => 'Conversations closed in this period.',
            'metric_rfr' => 'Resolved on First Reply', 'metric_rfr_help' => 'Conversations closed in this period after a single reply.',
            'compared' => 'Compared with the previous period', 'chart' => 'Chart', 'this_period' => 'This Period',
            'previous_period' => 'Previous Period', 'group_by' => 'Group By', 'group_d' => 'Day', 'group_w' => 'Week', 'group_m' => 'Month',
            'mailboxes' => 'Mailboxes', 'new_conversations' => 'New Conversations', 'messages_received' => 'Messages Received',
            'replies_sent' => 'Replies Sent', 'customers_helped' => 'Customers Helped', 'first_response_time' => 'First Response Time',
            'response_time' => 'Response Time', 'resolution_time' => 'Resolution Time', 'replies_to_resolve' => 'Replies to Resolve',
            'medians_help' => 'Times are medians: half of the conversations took less.', 'most_active_customers' => 'Most Active Customers',
            'nothing_in_period' => 'Nothing in this period.', 'median' => 'Median', 'average' => 'Average', 'users' => 'Users',
            'response_times_help' => 'Response times count every hour, from the customer\'s first message waiting for a reply. Median: half took less.',
            'duration_d' => ':value d', 'duration_h' => ':value h', 'duration_min' => ':value min',
        ],
        'system' => [
            'software_update' => 'Software Update', 'app_version' => 'App Version', 'up_to_date' => 'You have the latest version installed',
            'updating_disabled' => 'Updating is disabled (APP_DISABLE_UPDATING).', 'updates_help' => 'Tallport updates itself from its releases on GitHub.',
            'new_version' => 'A new version is available', 'view_details' => 'View details', 'update_now' => 'Update Now',
            'check_for_updates' => 'Check for Updates', 'update' => 'Update', 'confirm_update' => 'Please backup application files and database before you continue.',
            'update_failed' => 'Error occurred', 'needs_attention' => 'Needs Attention', 'everything_working' => 'Everything is working.',
            'check_again' => 'Check Again', 'update_database' => 'Update Database', 'retry_all' => 'Retry All',
            'copy' => 'Copy', 'copied' => 'Copied', 'copy_failed' => 'Could not copy',
            'background_tasks' => 'Background Tasks', 'not_running' => 'Not running', 'fetch_now' => 'Fetch Now…', 'cant_use_cron' => 'Can\'t use cron?',
            'crontab_intro' => 'Make sure that you have the following line in your crontab:',
            'web_cron' => 'Alternatively cron job can be executed by requesting the following URL every minute (this method is not recommended as some features may not work as expected, use it at your own risk)',
            'queued_jobs' => 'Queued Jobs', 'queued_help' => 'Work waiting to run, such as emails to send. Retry runs a job now; Cancel removes it, so it never runs.',
            'no_queued_jobs' => 'No queued jobs', 'view_log' => 'View log', 'cancel' => 'Cancel', 'retry' => 'Retry',
            'failed_jobs' => 'Failed Jobs', 'jobs_failed' => '1 job failed|:count jobs failed',
            'jobs_cleaned' => 'Queued and failed jobs are cleaned automatically once in a while. No need to worry or delete them manually.',
            'failed_help' => 'Retry runs the queue\'s failed jobs again. Delete removes them for good: what they would have sent is never sent.',
            'queue' => 'Queue', 'delete' => 'Delete', 'view_details_button' => 'View Details', 'no_failed_jobs' => 'No failed jobs',
            'maintenance' => 'Maintenance', 'clear_cache' => 'Clear Cache', 'clear_cache_help' => 'Rebuilds cached settings and pages. Safe at any time.',
            'db_waiting' => 'Updates are waiting to be applied.', 'db_current' => 'The database is up to date.',
            'sign_out_everyone' => 'Sign Out Everyone', 'sign_out_help' => 'Ends every session, including yours.', 'sign_out_title' => 'Sign out everyone?',
            'sign_out_message' => 'Everyone, including you, will need to sign in again.', 'sign_out_button' => 'Sign Out Everyone…',
            'files' => 'Files', 'check_files' => 'Check Files', 'check_files_help' => 'Compares the installed files with release :version on GitHub.',
            'all_files_match' => 'All files match the release.',
            'unexpected_files' => 'Unexpected Files', 'unexpected_help' => 'Not in the release. Leftovers are unchanged files of earlier releases; they can be deleted.',
            'changed_files' => 'Changed Files', 'changed_help' => 'Different from the release, for example edited on the server.',
            'missing_files' => 'Missing Files', 'missing_help' => 'In the release, but not on the server.', 'leftover' => 'Leftover',
            'delete_leftovers_title' => 'Delete leftovers?', 'delete_leftovers_message' => 'The unchanged files of earlier releases are deleted. Nothing of yours is lost.',
            'delete_leftovers' => 'Delete Leftovers', 'delete_leftovers_button' => 'Delete Leftovers…',
            'fetch_emails_now' => 'Fetch Emails Now', 'days' => 'Days', 'days_help' => 'How far back to look for email', 'messages' => 'Messages',
            'unread_only' => 'Unread Only', 'all' => 'All', 'all_help' => 'All also looks at email already read in the mailbox. Email already in Tallport is skipped.',
            'debug_output' => 'Show Debug Output', 'debug_help' => 'Adds the conversation with the mail server, for finding connection problems.',
            'done' => 'Done', 'fetch' => 'Fetch',
        ],
        'logs' => [
            'logs' => 'Logs', 'clear_log' => 'Clear Log…', 'clear_title' => 'Clear :log?', 'clear_message' => 'Its entries are deleted for good.', 'clear_button' => 'Clear Log',
            'log_empty' => 'This log is empty.', 'log_details' => 'Details', 'done' => 'Done',
            'delete_log_file' => 'Delete this log file?', 'delete_files' => 'Delete all log files?',
            'too_large' => 'This log file is larger than 50 MB. Download it to read it.',
            'pagination' => 'Pagination', 'page_range' => ':first–:last of :total', 'page_number' => 'Page :page',
        ],
        'modules' => [
            'modules' => 'Modules', 'no_modules' => 'No modules are installed.', 'installed_modules' => 'Installed Modules', 'version' => 'Version',
            'module_active' => 'Active', 'module_inactive' => 'Inactive', 'author' => 'Author', 'view_details' => 'View details',
            'updates_available' => 'There are updates available', 'new_version' => 'A new version is available', 'update_now' => 'Update Now',
            'activate' => 'Activate', 'deactivate' => 'Deactivate', 'danger_zone' => 'Danger Zone',
            'confirm_delete' => 'Delete this module?', 'module_deleted' => 'Module deleted',
            'broken_links' => 'Invalid or missing modules symlinks', 'links_help' => 'Tallport couldn\'t create them itself. Run this as the web server\'s user:',
            'copied' => 'Copied', 'copy_failed' => 'Could not copy', 'output' => 'Details',
        ],
        'users' => [
            'search_users' => 'Search Users', 'you_marker' => '(You)', 'no_matching_users' => 'No matching users', 'account' => 'Account',
            'status' => 'Status', 'invite_sent_state' => 'Invited', 'invite_none_state' => 'Not Invited', 'first_name' => 'First Name',
            'last_name' => 'Last Name', 'email' => 'Email', 'role' => 'Role', 'role_user' => 'User', 'role_admin' => 'Administrator',
            'own_role' => 'You can\'t change your own role.', 'roles_admin_help' => '<strong>Administrators</strong> can create new users and have access to all mailboxes and settings',
            'roles_user_help' => '<strong>Users</strong> have access to the mailbox(es) specified in their permissions',
            'disabled' => 'Disabled', 'own_sign_in' => 'You can\'t turn off your own sign-in.', 'disabled_help' => 'Prevent user from logging in',
            'only_assigned' => 'User can see only assigned conversations', 'ai_drafts' => 'AI Drafts Per Day',
            'ai_drafts_help' => 'Leave blank to use the limit in the AI settings. 0 turns drafting off.',
            'other_admin' => 'You can\'t change another administrator\'s account.', 'permissions' => 'Permissions', 'all_mailboxes' => 'All Mailboxes',
            'mailbox_count' => '1 mailbox|:count mailboxes', 'your_profile' => 'Your Profile', 'your_profile_help' => 'Password, two-factor, notifications',
            'security' => 'Security', 'oneself_help' => 'What you set for yourself is under Profile and Notifications, as it is for everyone.',
            'reset_password' => 'Reset Password', 'confirm_reset_password' => 'Reset this User\'s password?', 'resend_invite' => 'Re-send Invite Email',
            'send_invite' => 'Send Invite Email', 'invite_sent' => 'Invite email has been sent', 'invite_resent' => 'Invite email has been resent',
            'danger_zone' => 'Danger Zone', 'delete_user' => 'Delete User', 'not_yourself' => 'You can\'t remove yourself.',
            'delete_assign' => 'Deleting :name will deactivate workflows they are tied to and assign their conversations to:', 'anyone' => 'Anyone',
            'delete_type' => 'If you are sure, type :delete and click the red button.', 'type_delete' => 'Type :delete', 'cancel' => 'Cancel',
            'user_deleted' => 'User deleted', 'mailboxes' => 'Mailboxes', 'admins_open_all' => 'Administrators open every mailbox, whichever are chosen.',
            'has_access' => ':first_name has access to the selected mailboxes:', 'all' => 'All', 'none' => 'None', 'user_permissions' => 'User Permissions',
            'default_allowed' => 'Default (Allowed)', 'default_not_allowed' => 'Default (Not Allowed)', 'allowed' => 'Allowed', 'not_allowed' => 'Not Allowed',
            'profile' => 'Profile', 'which_mailboxes' => 'Which mailboxes will user use?', 'password' => 'Password', 'send_invite_email' => 'Send an Invite Email',
            'invite_later' => 'An invite can be sent later if you aren\'t ready', 'create_user' => 'Create User', 'user_created' => 'User created successfully',
            'alternate_emails' => 'Alternate Emails',
            'alternate_emails_help' => 'Comma separated list of email addresses from which user can reply to email notifications in addition to user\'s main Email',
            'optional' => '(optional)', 'job_title' => 'Job Title', 'phone_number' => 'Phone Number', 'photo' => 'Photo', 'delete_photo' => 'Delete Photo',
            'confirm_delete_photo' => 'Delete this photo?', 'replace_photo' => 'Replace Photo', 'photo_help' => 'Image will be re-sized to :dimensions. JPG, GIF, PNG accepted.',
            'change_password' => 'Change your password', 'users' => 'Users', 'manage_users' => 'Manage Users', 'new_user' => 'New User',
            'create_new_user' => 'Create a New User', 'edit_user' => 'Edit User',
        ],
        'preferences' => [
            'general' => 'General', 'language' => 'Language', 'timezone' => 'Timezone', 'time_format' => 'Time Format',
            'time_12' => '12-hour clock (e.g. 2:13pm)', 'time_24' => '24-hour clock (e.g. 14:13)', 'keyboard_shortcuts' => 'Keyboard Shortcuts',
            'keyboard_shortcuts_help' => 'On (press ? to see them)', 'replies' => 'Replies', 'reply_status' => 'Status After a Reply',
            'reply_editor' => 'Reply Editor', 'reply_editor_help' => 'Notes, saved replies and other texts are always written in Markdown.',
            'rich_text' => 'Rich Text', 'stay' => 'When a Conversation Moves', 'stay_help' => 'Stay in Folder opens the next conversation in the folder you are in.',
            'stay_in_folder' => 'Stay in Folder', 'stay_in_conversation' => 'Stay in Conversation', 'translation' => 'Translation',
            'untranslated' => 'No Translation Needed', 'untranslated_help' => 'Messages in these languages are shown as written.',
            'appearance' => 'Appearance', 'installation_accent' => 'Use the Installation Default', 'accent' => 'Accent Color',
            'blue' => 'Blue', 'purple' => 'Purple', 'pink' => 'Pink', 'red' => 'Red', 'orange' => 'Orange', 'yellow' => 'Yellow', 'green' => 'Green',
            'graphite' => 'Graphite', 'error_occurred' => 'Error occurred',
            'notifications' => 'Notifications', 'notify_general' => 'Notify me when…', 'notify_customer' => 'Notify me when a customer replies…',
            'notify_user' => 'Notify me when another :app_name user replies or adds a note…', 'email' => 'Email', 'browser' => 'Browser',
            'event_1' => 'There is a new conversation', 'event_2' => 'A conversation is assigned to me', 'event_6' => 'A conversation is assigned to someone else',
            'event_13' => 'A conversation I\'m following is updated', 'event_4' => 'To an unassigned conversation', 'event_3' => 'To one of my conversations',
            'event_7' => 'To a conversation owned by someone else', 'event_8' => 'To an unassigned conversation', 'event_5' => 'To one of my conversations',
            'event_9' => 'To a conversation owned by someone else', 'push_https' => 'HTTPS protocol is required for the browser push notifications to work.',
            'close' => 'Close', 'current_password' => 'Current Password', 'new_password' => 'New Password', 'confirm_password' => 'Confirm Password',
            'cancel' => 'Cancel', 'save_password' => 'Save Password', 'password_saved' => 'Password saved successfully!',
            'preferences' => 'Preferences', 'change_your_password' => 'Change Your Password',
        ],
        'security' => [
            'confirm_title' => 'Confirm Your Password', 'gate_security' => 'Security settings need your password again.',
            'gate_api_keys' => 'API keys need your password again.', 'password' => 'Password', 'confirm' => 'Confirm',
            'must_turn_on' => 'Two-factor authentication is required. Turn it on to continue.', 'two_factor' => 'Two-Factor Authentication',
            'two_factor_help' => 'After the password, a code from an authenticator app on a phone is asked for.', 'on' => 'On', 'off' => 'Off',
            'passkeys' => 'Passkeys', 'reset' => 'Reset Two-Factor Authentication and Passkeys',
            'reset_help' => 'For a user who lost their phone: they log in with their password only, and then set it up again.',
            'other_admin' => 'You can\'t change another administrator\'s account.', 'reset_done' => 'Two-factor authentication and passkeys have been reset.',
            'recovery_codes' => 'Recovery codes', 'recovery_help' => 'Keep these somewhere safe. Each one logs you in once if you lose your phone.',
            'show_codes' => 'Show recovery codes', 'new_codes' => 'New Recovery Codes', 'turn_off' => 'Turn Off',
            'remembered' => 'Remembered devices: :count', 'forget' => 'Forget Them', 'forgotten' => 'Remembered devices have been forgotten.',
            'scan' => 'Scan this QR code with your authenticator app, or enter the key below.', 'key' => 'Key',
            'enter_code' => 'Enter the code the app shows to finish', 'cancel' => 'Cancel', 'turn_on' => 'Turn On Two-Factor Authentication',
            'passkeys_help' => 'Sign in with a fingerprint, face or device PIN instead of the password and code.', 'name' => 'Name', 'added' => 'Added',
            'last_used' => 'Last used', 'never' => 'Never', 'remove' => 'Remove', 'passkey_name' => 'Name, e.g. Laptop', 'add_passkey' => 'Add a Passkey',
            'passkey_failed' => 'The passkey could not be used. Please try again.', 'passkeys_unsupported' => 'This browser does not support passkeys.',
            'error' => 'Error occurred. Please try again later.', 'api_keys' => 'API Keys',
            'api_help' => 'A key lets a program use the REST API as you: it sees and does what you can, in the mailboxes you choose. Send it in the X-Tallport-API-Key header.',
            'new_key_shown' => 'Your new API key. Copy it now: it is not shown again.', 'api_key' => 'API Key', 'access' => 'Access',
            'read' => 'Read only', 'write' => 'Read and write', 'mailboxes' => 'Mailboxes', 'all' => 'All', 'revoke_confirm' => 'Revoke this API key?',
            'revoke' => 'Revoke', 'revoked' => 'API key revoked', 'new_key' => 'New API Key', 'what_for' => 'What it is for',
            'api_all_mailboxes' => 'None: all your mailboxes.', 'create_key' => 'Create API Key', 'copy' => 'Copy', 'copied' => 'Copied',
            'copy_failed' => 'Could not copy', 'security' => 'Security',
        ],
        'mailboxes' => [
            'mailboxes' => 'Mailboxes', 'mailbox_permissions' => 'Mailbox Permissions', 'new_mailbox' => 'New Mailbox', 'mailbox_name' => 'Mailbox Name', 'create' => 'Create', 'cancel' => 'Cancel',
            'mailbox_settings' => 'Mailbox Settings', 'open_mailbox' => 'Open Mailbox', 'delete_mailbox_menu' => 'Delete Mailbox…',
            'delete_mailbox' => 'Delete Mailbox', 'delete_title' => 'Delete the :mailbox_name mailbox?',
            'delete_help' => 'Deleting this mailbox will remove all historical data and deactivate related workflows and reports.',
            'confirm_password' => 'Please confirm your password:', 'more_for' => 'More for :name', 'more' => 'More', 'archived' => 'Archived',
            'no_email' => 'No email address', 'list_footer' => 'A mailbox’s address, signature, connection and people are in its own settings, in the mailbox.',
            'created' => 'Mailbox created successfully', 'mailbox_deleted' => 'Mailbox deleted', 'error_occurred' => 'Error occurred',
            'general' => 'General', 'channels' => 'Channels', 'automatic_messages' => 'Automatic Messages', 'mailbox_section' => 'Mailbox', 'color' => 'Color',
            'color_help' => 'Marks this mailbox\'s conversations in views across mailboxes and its icon in the sidebar.', 'image' => 'Image',
            'remove' => 'Remove', 'replace_image' => 'Replace Image',
            'image_help' => 'Shown to customers in the website chat, such as your logo. JPG, GIF or PNG, cropped to a square.',
            'conversations' => 'Conversations', 'default_assignee' => 'Default Assignee', 'keep_current' => 'Keep Current', 'anyone' => 'Anyone',
            'replying_unassigned' => 'Person Replying (if Unassigned)', 'person_replying' => 'Person Replying', 'undo_send' => 'Undo Send',
            'undo_help' => 'How long you can take back a reply after sending it, on every channel. It reaches the customer after that.',
            'seconds' => ':count second|:count seconds', 'off' => 'Off', 'chat' => 'Chat',
            'chat_start_new' => 'Start a new conversation when receiving a reply to the closed / deleted Chat conversation',
            'reopen_window' => 'Reopen Window',
            'reopen_help' => 'A new message continues the latest chat conversation if it had activity within this many days; otherwise a new conversation is started.',
            'save' => 'Save', 'settings_saved' => 'Mailbox settings saved', 'users' => 'Users',
            'admins_not_listed' => 'Administrators have access to all mailboxes and are not listed here.',
            'selected_users' => 'Selected Users have access to this mailbox:', 'all' => 'All', 'none' => 'None', 'access_settings' => 'Access Settings',
            'hide_from_assign' => 'Hide from Assign list', 'administrator' => 'Administrator',
            'blue' => 'Blue', 'purple' => 'Purple', 'pink' => 'Pink', 'red' => 'Red', 'orange' => 'Orange', 'yellow' => 'Yellow', 'green' => 'Green',
            'graphite' => 'Graphite',
            'email' => 'Email', 'needs_attention' => 'needs attention', 'close' => 'Close', 'cant_send' => 'This mailbox can\'t send email yet.',
            'cant_send_help' => 'Set up Sending Emails so replies reach customers and agents.', 'set_up_sending' => 'Set Up Sending',
            'cant_receive' => 'This mailbox can\'t receive email yet.', 'cant_receive_help' => 'Set up Fetching Emails so messages sent to :email arrive here.',
            'set_up_fetching' => 'Set Up Fetching', 'address' => 'Address', 'email_address' => 'Email Address',
            'email_address_help' => 'Without one, this mailbox doesn’t send or receive email.', 'aliases' => 'Aliases',
            'aliases_help' => 'Aliases are other email addresses that also forward to your mailbox address. Separate each email with a comma.',
            'aliases_reply' => 'Allow to reply from aliases', 'emails_to_customers' => 'Emails to Customers', 'from_name' => 'From Name',
            'from_name_help' => 'Name that will appear in the <strong>From</strong> field when a customer views your email.', 'from_user' => 'User\'s Name',
            'from_custom' => 'Custom Name', 'custom_from_name' => 'Custom From Name', 'auto_bcc' => 'Auto Bcc',
            'auto_bcc_help' => 'Send a copy of all outgoing replies to specific external addresses.', 'separate_emails' => 'Separate each email with a comma.',
            'email_header' => 'Email Header', 'email_header_help' => 'This text will be added to the beginning of each email reply sent to a customer.',
            'reply_above' => 'Please reply above this line', 'email_signature' => 'Email Signature', 'insert_variable' => 'Insert Variable',
            'switch_markdown' => 'Switch to Markdown', 'switched_markdown' => 'Markdown. Save to keep the change.',
            'before_markdown' => 'Written before Markdown. Switching converts the text; nothing changes until you save.',
            'messages_footer' => 'Written once for every channel, under Automatic Messages.',
            'webmail_help' => 'To send system emails via webmail providers (Gmail, Yahoo, etc) use only SMTP method and make sure that SMTP username is equal to the mailbox email address (:%mailbox_email%), otherwise webmail provider won\'t send emails.',
            'sending_emails' => 'Sending Emails', 'method' => 'Method', 'php_mail' => 'PHP\'s mail() function', 'sendmail' => 'Sendmail', 'smtp' => 'SMTP',
            'sendmail_path' => 'PHP sendmail path:', 'smtp_server' => 'SMTP Server', 'port' => 'Port', 'username' => 'Username', 'password' => 'Password',
            'connect' => 'Connect', 'disconnect' => 'Disconnect', 'encryption' => 'Encryption', 'access_key_id' => 'Access Key ID',
            'secret_access_key' => 'Secret Access Key', 'region' => 'Region', 'domain' => 'Domain', 'api_key' => 'API Key', 'server_token' => 'Server Token',
            'message_stream' => 'Message Stream', 'message_stream_help' => 'Optional; the default transactional stream when empty.', 'webhook_url' => 'Webhook URL',
            'ses_webhook_help' => 'In Amazon SES, send bounce and complaint notifications to an Amazon SNS topic and subscribe this URL to it (HTTPS); the subscription is confirmed automatically.',
            'webhook_help' => 'Add this URL as a webhook for bounces and complaints in :provider, so that replies that were not delivered are marked.',
            'regenerate' => 'Regenerate', 'regenerate_confirm' => 'Make a new webhook URL? The current one stops working until you update the webhook in :provider with the new URL.',
            'new_webhook' => 'New webhook URL made. Update it in your sending service.', 'webhook_key' => 'Webhook Signing Key', 'copy' => 'Copy',
            'copied' => 'Copied', 'copy_failed' => 'Could not copy', 'test' => 'Test', 'send_test_to' => 'Send Test To',
            'send_test_help' => 'Make sure to save settings before testing.', 'send_test' => 'Send Test',
            'email_sent' => 'Email passed for delivery. If you don\'t receive a test email, check your mail server logs.', 'fetching_emails' => 'Fetching Emails',
            'status' => 'Status', 'active' => 'Active', 'inactive' => 'Inactive', 'fetch_from' => 'Fetch From', 'change' => 'Change',
            'change_address' => 'Change address in mailbox settings', 'protocol' => 'Protocol', 'mail_server' => 'Mail Server (Direct Delivery)',
            'mail_server_help' => 'Your mail server hands this mailbox\'s email to Tallport as it arrives, so nothing is fetched. With Postfix, send the address to Tallport\'s transport in /etc/postfix/transport:',
            'server' => 'Server', 'imap_folders' => 'IMAP Folders', 'get_folders' => 'Get Folders',
            'get_folders_help' => 'Retrieve a list of available IMAP folders from the server', 'validate_cert' => 'Validate Certificate',
            'validate_cert_help' => 'Disable certificate validation if receiving "Certificate failure" error.', 'sent_folder' => 'IMAP Folder To Save Outgoing Replies',
            'sent_folder_help' => 'Enter IMAP folder name to save outgoing replies if your mail service provider does not do it automatically (Gmail does it), otherwise leave it blank.',
            'after_fetch' => 'After Fetching', 'after_fetch_help' => 'IMAP only. Keeps the mail server from filling up: Tallport keeps every email it fetched, with its original source.',
            'after_mark_read' => 'Mark email as read', 'after_move' => 'Move to IMAP folder', 'after_remove' => 'Remove from the mail server', 'imap_folder' => 'IMAP Folder',
            'check_help' => 'Make sure to save settings before checking connection.', 'check_connection' => 'Check Connection',
            'connection_established' => 'Connection established!',
            'web_chat_help' => 'A chat button on your websites. Visitors’ messages become conversations in this mailbox, and they see your replies in the chat.',
            'enabled' => 'Enabled', 'websites' => 'Websites', 'websites_help' => 'The websites the chat may be on, one per line, such as https://www.example.com.',
            'what_visitors_see' => 'What Visitors See', 'reply_time' => 'Reply Time',
            'reply_time_help' => 'Below the mailbox’s name, such as “We usually reply within an hour”. Leave it empty for none.', 'accent_color' => 'Accent Color',
            'limits_per_hour' => 'Limits Per Hour',
            'limits_help' => 'So the chat can’t be used to fill your database or load your server. When new chats reach their limit, the chat button doesn’t show for new visitors until the hour is over; visitors who already write keep their chat.',
            'new_chats' => 'New Chats', 'chat_messages' => 'Messages', 'files_mb' => 'Files (MB)', 'on_your_website' => 'On Your Website',
            'snippet_help' => 'Add the code to every page, before the closing body tag.', 'chat_link' => 'Chat Link',
            'chat_link_help' => 'The chat on a page of its own: for a “Chat with Us” link in your menu or emails, and for visitors without JavaScript.',
            'through_domain' => 'Through Your Website’s Domain',
            'through_domain_help' => 'Your website serves the chat’s folder, /t/, so visitors’ browsers only talk to it. Its proxy sends this secret, so Tallport counts each visitor’s own address for its limits.',
            'proxy_secret' => 'Proxy Secret', 'rotate' => 'Rotate', 'make_secret' => 'Make Secret',
            'rotate_proxy_confirm' => 'Make a new proxy secret? Until your website’s proxy sends the new one, its visitors are counted together for the limits.',
            'examples' => 'Examples', 'signed_in_visitors' => 'Signed-In Visitors',
            'signed_in_help' => 'Your website’s server signs who the visitor is with this secret, and the page passes it on. They get their chat back on any device, and your team sees who they are.',
            'secret' => 'Secret', 'rotate_secret_confirm' => 'Make a new secret? Signing in with the old one stops working until your website uses the new one.',
            'secret_rotated' => 'Secret rotated', 'secret_made' => 'Secret made',
            'telegram_help' => 'Messages customers send to your Telegram bot become conversations in this mailbox, and your replies are sent back to them on Telegram. Create a bot with @BotFather and enter its token here.',
            'bot' => 'Bot', 'receiving' => 'Receiving messages', 'messages_waiting' => 'Messages waiting to be received',
            'not_receiving' => 'Not receiving messages: save the settings to connect the bot.', 'last_error' => 'Last error', 'bot_token' => 'Bot Token',
            'bot_token_help' => 'The token @BotFather gives you for the bot.', 'ignore_start' => 'Don\'t add the /start message to conversations',
            'matrix_help' => 'Use a Matrix account for private customer chats, including encrypted messages.', 'homeserver_url' => 'Homeserver URL',
            'next' => 'Next', 'matrix_account' => 'Matrix account', 'disabled' => 'Disabled', 'connected' => 'Connected',
            'verify_device' => 'Verify this device', 'unverified_help' => 'This device is unverified. You can still send and receive messages.',
            'device' => 'Device', 'last_sync' => 'Last successful sync', 'verify_from_client' => 'Verify this device from a trusted Matrix client.',
            'accept' => 'Accept', 'compare_numbers' => 'Compare all three numbers with your trusted Matrix client.', 'numbers_match' => 'The numbers match',
            'waiting_client' => 'Waiting for your Matrix client to finish verification.', 'review_keys' => 'Review Matrix device keys',
            'review_help' => 'Confirm this account and its keys to resume sending.', 'checked_keys' => 'I have checked these keys',
            'reset_help' => 'After restoring a backup, reset this device before reconnecting. Received message keys are kept.', 'reset_device' => 'Reset device',
            'reset_confirm' => 'Reset the Matrix device and reconnect?',
            'nostr_help' => 'Customers can write to this mailbox with any Nostr client that supports private direct messages (NIP-17). Their messages become chat conversations and your replies are delivered back encrypted.',
            'identity' => 'Identity of This Mailbox', 'public_key' => 'Public Key', 'hex' => 'Hex', 'key_since' => 'Key since',
            'served_here' => 'served by this installation', 'needs_file' => 'needs the file below on :domain', 'messages' => 'Messages',
            'in_out' => ':in received, :out sent', 'failed_count' => ':failed failed', 'last_message' => 'Last message', 'never' => 'never',
            'last_announced' => 'Last announced', 'listener' => 'Listener', 'running' => 'Running', 'restarting' => 'Restarting',
            'not_responding' => 'Not responding', 'stopped' => 'Stopped', 'not_started' => 'Not started yet',
            'listener_off' => 'The listener starts automatically once this channel is enabled and has a key and inbox relays.',
            'listener_running' => 'Process :pid on :host, started :started, restarts :ends.', 'last_heartbeat' => 'Last heartbeat :ago.',
            'listener_restarting' => 'The previous process finished its scheduled run :ago; the cron job starts a new one within a minute.',
            'listener_stopped' => 'The listener stopped :ago (:reason) and has not been started again.',
            'listener_stale' => 'No heartbeat since :ago. The process was probably killed or the server rebooted; the cron job should start a new one within a minute.',
            'listener_never' => 'The listener has never reported in. It is started by the cron job (php artisan schedule:run every minute) within a minute of enabling the channel.',
            'cron_down' => 'The cron job last ran :ago. Without it neither emails nor the listener run.', 'cron_ran' => 'The cron job last ran :ago.',
            'inbox_relay' => 'Inbox relay', 'connection' => 'Connection', 'relay_connected' => 'connected', 'relay_connecting' => 'connecting',
            'relay_reconnecting' => 'reconnecting', 'relay_none' => 'not connected', 'since' => 'since', 'last' => 'last', 'subscribed' => 'subscribed',
            'waiting_relay' => 'waiting for the relay', 'authenticated' => 'authenticated', 'retry_in' => 'retry in :s s',
            'legacy_dms' => ':count message(s) arrived as legacy NIP-04 direct messages, which this channel does not support; the last one :ago from :npub.',
            'legacy_help' => 'Ask the sender to use a client that speaks NIP-17 (Damus 1.18 or newer with legacy DMs off, Amethyst, 0xchat, Primal).',
            'check_relays' => 'Check Relays', 'check_relays_help' => 'Asks each relay what it holds for this mailbox (takes up to a minute).',
            'relay' => 'Relay', 'gift_wraps' => 'Gift wraps (3 days)', 'legacy_nip04' => 'Legacy NIP-04', 'profile' => 'Profile', 'dm_relays' => 'DM relay list',
            'inbox' => 'inbox', 'ok' => 'ok', 'failed' => 'failed', 'found' => 'found', 'missing' => 'missing', 'not_yet_received' => ':n not yet received',
            'check_relays_footer' => '"Not yet received" gift wraps sit on a relay the listener does not watch or arrived while it was down; add that relay to the inbox relays or wait for the next run. A missing DM relay list on the relays a sender uses means their client cannot find where to deliver: publish the profile again.',
            'show_log' => 'Show Listener Log', 'private_key' => 'Private key of this mailbox',
            'private_key_note' => '(shown once; store it somewhere safe, anyone who has it can read and send messages as this mailbox)', 'keys' => 'Keys',
            'no_keypair' => 'No keypair yet. Generate one, or import the private key of an existing Nostr identity.', 'generate_keypair' => 'Generate Keypair',
            'import_key' => 'Import Private Key', 'import_key_help' => 'nsec or hex. The private key is stored encrypted with the application key.',
            'import' => 'Import',
            'keys_help' => 'The keypair is the identity customers write to. It is never deleted by accident: replacing it retires the old key, which keeps receiving messages and keeps answering its conversations, and every change below asks for your password.',
            'retired_key' => 'Retired key', 'used' => 'Used', 'retired' => 'Retired', 'delete_key_menu' => 'Delete…',
            'unreadable_forever' => 'Messages still sent to this key will be unreadable forever.', 'your_password' => 'Your Password',
            'type_delete' => 'Type DELETE', 'delete_retired_key' => 'Delete Retired Key', 'show_private_menu' => 'Show Private Key (Backup)…',
            'backup_help' => 'Keep a copy of the private key outside this server so the identity survives a lost database or a migration.',
            'show_private_key' => 'Show Private Key', 'replace_menu' => 'Replace the Key…',
            'replace_help' => 'Customers who saved the current public key can still reach this mailbox afterwards: the current key is retired, not deleted. New customers are pointed to the new key through the profile, the relay lists and the address.',
            'new_key' => 'New Key', 'generate' => 'Generate', 'nsec_placeholder' => 'nsec1… (only when importing)', 'type_replace' => 'Type REPLACE',
            'replace_key' => 'Replace the Key', 'relays' => 'Relays', 'inbox_relays' => 'Inbox Relays',
            'inbox_relays_help' => 'One per line. Where customers deliver their messages and where Tallport listens. Keep this list short (1-3 relays); it is published as your DM relay list (kind 10050).',
            'announce_relays' => 'Announce Relays',
            'announce_relays_help' => 'One per line. Popular relays where the profile and relay lists of this mailbox are published, and where customer profiles are looked up.',
            'public_profile' => 'Public Profile', 'name' => 'Name', 'about' => 'About',
            'nip05_help' => 'Optional NIP-05 address customers can look up instead of the npub. Any domain works: the domain must serve /.well-known/nostr.json.',
            'served_automatically' => 'This installation answers on :domain, so the file is served automatically.', 'host_file' => 'Host this file at :url',
            'host_file_help' => 'Serve it as application/json with the header Access-Control-Allow-Origin: *. Update it when you change the inbox relays or the key.',
            'how_it_works' => 'How It Works',
            'how_listener' => 'The relay listener runs from the cron job (tallport:nostr-listen). Check storage/logs/nostr-listen.log if messages do not arrive.',
            'how_customers' => 'Unknown senders become new customers; link additional public keys on the Nostr tab of a customer profile.',
            'how_replies' => 'Replies are plain text. Attachments are sent as download links.', 'publish_now' => 'Publish Profile Now',
            'publish_title' => 'Publish the profile and relay lists to the relays now',
            'mailbox_greeting' => 'Mailbox Greeting',
            'greeting_footer' => 'Shown before the customer writes, on the channels that can: Website Chat, Telegram and Matrix. Email and Nostr can’t.',
            'greeting_tallport' => 'Built-in Greeting', 'greeting_tallport_help' => '“Hi, how can we help?” in the customer’s language, with their first name when it’s known.',
            'greeting_own' => 'Your Own Greeting', 'greeting_off' => 'No Greeting', 'your_greeting' => 'Your Greeting',
            'greeting_footer_webchat' => 'Shown when a visitor opens the chat.', 'greeting_footer_telegram' => 'Sent when the customer taps Start, and shown in the empty chat.',
            'greeting_footer_matrix' => 'Sent when the bot joins a direct chat.', 'greeting' => 'Greeting', 'mode_mailbox' => 'The Mailbox’s', 'mode_own' => 'Its Own',
            'greeting_off_note' => 'Off for now: the mailbox has no greeting.',
            'no_greeting_channels' => 'None of this mailbox’s channels can greet. Website Chat, Telegram and Matrix can, once they’re set up.',
            'mailbox_auto_reply' => 'Mailbox Auto Reply',
            'auto_reply_footer' => 'Customers get it in their language if it’s here, else Default. Channels set to The Mailbox’s send it.',
            'send_auto_reply' => 'Send an Automatic Reply', 'send_auto_reply_help' => 'Once, after a customer’s first message in a new conversation.',
            'auto_reply_title' => 'Auto Reply', 'auto_reply_off_note' => 'Off for now: the mailbox’s auto reply is off.',
            'no_channels' => 'This mailbox has no channels yet. Set one up under Channels.', 'default_version' => 'Default', 'subject_field' => 'Subject',
            'for_email' => 'For email.', 'message_field' => 'Message', 'markdown_vars' => 'Markdown. Variables are filled in for each customer.',
            'vars_filled' => 'Variables are filled in for each customer.',
            'plain_vars' => 'Plain text. Variables such as {%customer.firstName%} are filled in for each customer.',
            'remove_version' => 'Remove :language…', 'remove_version_title' => 'Remove the :language version?',
            'remove_version_help' => 'Customers writing in it get Default instead.', 'add_language' => 'Add Language',
            'translate_default' => 'Translate from Default', 'translate_into' => 'Translate Default into :languages?',
            'translate_replaces' => 'Their text is replaced with Default’s, translated.', 'translate_confirm' => 'Translate',
            'translated_into' => 'Translated into :languages. Check each before customers get it.', 'write_default_first' => 'Write Default first.',
            // AI (js/app/mailboxai.js).
            'ai_not_set_up' => 'AI isn\'t set up yet.', 'set_up_ai' => 'Set Up AI', 'ai_features' => 'Features', 'summaries' => 'Summaries',
            'summaries_help' => 'A short summary at the top of each conversation.', 'translations' => 'Translations',
            'translations_help' => 'Customer messages in another language, translated for agents.', 'drafts_help' => 'Reply drafts for agents to review and send.',
            'close_when_resolved' => 'Close When Resolved',
            'close_when_resolved_help' => 'A conversation closes when the customer writes that their request is resolved and asks for nothing more.',
            'research_warnings' => 'Research Warnings',
            'research_warnings_help' => 'Warns your team when a conversation reads like research by competitors, reviewers or the press, or asks for details your documentation doesn\'t publish.',
            'ai_agent' => 'Agent',
            'ai_agent_footer' => 'On these channels the AI takes new conversations first. It asks the customer for what your team needs to know, at most three times and without answering, then hands the conversation to your team, with a draft reply if Drafts is on.',
            'not_set_up' => 'Not set up', 'ai_language_help' => 'Summaries and translations use this language, unless an agent has chosen their own.',
            'default_language' => 'Default (:language)', 'glossary' => 'Glossary',
            'glossary_help' => 'One term per line: kept as written, or translated a fixed way (term = translation).', 'translate_chats' => 'Translate Chats',
            'translate_chats_help' => 'Telegram and Nostr chats, both ways: agents read and write in their own language, and see a reply\'s translation before it\'s sent.',
            'translate_emails' => 'Translate Emails',
            'translate_emails_help' => 'Email conversations, both ways: agents read and write in their own language, and see a reply\'s translation before it\'s sent.',
            'mark_translated' => 'Mark Translated Replies', 'mark_translated_help' => 'Replies sent translated end with “Translated automatically”, in the customer\'s language.',
            'customer_context' => 'Customer Context', 'url' => 'URL', 'secret_key' => 'Secret Key', 'signature_header' => 'Signature Header',
            'reply_guidance' => 'Reply Guidance', 'reply_guidance_help' => 'How replies should sound, and what to avoid. Up to 6,000 characters.',
            'context_test_help' => 'Asks the URL about this customer and shows the answer.', 'customer_email' => 'Customer email address',
            'enter_customer_email' => 'Enter a customer\'s email address.', 'test_success' => ':status · :size in :time ms',
            'test_failure' => 'HTTP :status · The URL answered with an error.', 'show_response' => 'Show Response', 'test_result' => 'Test result',
            'context_footer_on' => 'When drafting a reply, the AI asks this URL about the customer, signed with the key, and uses the answer.',
            'context_footer_tasks' => 'The answer can also offer small tasks, which the AI does once the customer agrees.',
            'context_footer_off' => 'Used when drafting replies. Turn on Drafts to use it.',
            // Documentation (js/app/mailboxai.js).
            'docs_unavailable' => 'The selected embedding provider does not support embeddings, so drafts are made without documentation. Summaries and translations are not affected.',
            'docs_help' => 'Drafted replies use the documentation of the conversation\'s mailbox. Pages added by URL are fetched as Markdown (the URL plus .md) and fetched again daily.',
            'docs_github_help' => 'GitHub links are read from the repository. A link to a folder or repository adds each Markdown file in it, and keeps the list up to date.',
            'add_pages' => 'Add Pages', 'urls' => 'URLs', 'urls_help' => 'One URL per line. Pages already added are fetched again.', 'add' => 'Add',
            'github_footer_private' => 'For private repositories: a token that can read them (fine-grained, or classic with the repo scope).',
            'github_footer_owners' => 'Each token is for an owner, the account or organization in the links; a token without an owner is for all others.',
            'remove_token' => 'Remove this token?', 'all_others' => 'All Others', 'owner' => 'Owner', 'github_token' => 'GitHub Access Token', 'doc_pages' => 'Pages',
            'fetch_changes' => 'Fetch and Index Changes', 'index_all' => 'Index All Again',
            'index_all_confirm' => 'Index all documentation again? This makes new embeddings for every page.', 'doc_title' => 'Title', 'chunks' => 'Chunks',
            'doc_indexed' => 'Indexed', 'doc_failed' => 'Failed', 'doc_pending' => 'Pending', 'index' => 'Index', 'disable' => 'Disable', 'enable' => 'Enable',
            'delete_folder_confirm' => 'Delete this folder and its pages from the documentation?', 'delete_page_confirm' => 'Delete this page from the documentation?',
            'doc_page_count' => '1 page|:count pages', 'no_docs' => 'No documentation has been added yet.', 'docs_api' => 'Documentation API',
            'docs_api_footer' => 'Websites and build jobs can push Markdown pages into a mailbox\'s documentation with the mailbox\'s API key.',
            'make_key' => 'Make Key', 'revoke' => 'Revoke', 'last_used' => 'Last Used',
            'new_key_confirm' => 'Make a new API key? Websites using the current key stop working.', 'revoke_confirm' => 'Revoke this API key? Websites using it stop working.',
            'documentation' => 'Documentation',
            'new_saved_reply' => 'New Saved Reply',
            'saved_replies_empty' => 'Saved replies are texts (with files) that agents put in a reply in a click. Variables like the customer\'s name are filled in.',
            'saved_replies_order' => 'Drag to change the order. A saved reply with others under it is a category.', 'drag_order' => 'Drag to change the order',
            'move_up' => 'Move Up', 'move_down' => 'Move Down', 'global' => 'Global', 'global_badge' => 'Available in every mailbox', 'default_reply' => 'Default reply',
            'reply_text' => 'Reply', 'reply_text_help' => 'Variables (Insert variable) are filled in for the conversation.',
            'category' => 'Category', 'category_help' => 'Under another saved reply, which becomes a category.',
            'global_help' => 'Available in every mailbox (with what is under it)', 'default_reply_help' => 'Put in every new reply of this mailbox',
            'dont_translate' => 'Don’t Translate', 'dont_translate_help' => 'Sent as written where replies are translated, for a reply already in several languages',
            'danger_zone' => 'Danger Zone', 'delete_saved_reply' => 'Delete this saved reply?', 'saved_reply_deleted' => 'Saved reply deleted',
        ],
        // Workflows (js/app/workflows.js): all mailboxes' and, with the mailbox's words, a mailbox's.
        'workflows' => [
            'workflows' => 'Workflows', 'all_mailboxes' => 'All Mailboxes', 'new_workflow' => 'New Workflow',
            'global_first' => ':count workflows of all mailboxes run first.',
            'workflows_empty' => 'Workflows act on conversations by themselves: when a new one comes in, someone replies, or a customer has waited too long. Manual workflows run from a conversation\'s menu.',
            'automatic' => 'Automatic', 'manual' => 'Manual', 'incomplete' => 'Incomplete', 'inactive' => 'Inactive',
            'ran_on' => 'Ran on :count conversations', 'workflows_order' => 'Workflows run in this order. Drag to change it.',
            'drag_order' => 'Drag to change the order', 'move_up' => 'Move Up', 'move_down' => 'Move Down', 'workflow_type' => 'Type',
            'automatic_help' => 'Runs by itself on conversations that meet the conditions: when something happens to them, and as time passes (every 5 minutes).',
            'manual_help' => 'Users run it from a conversation\'s menu.', 'workflow_active' => 'Active', 'max_executions' => 'Max Executions',
            'max_executions_help' => 'How often it can run on the same conversation.', 'existing_conversations' => 'Existing Conversations',
            'existing_help' => 'Also run on conversations from before the workflow',
            'existing_warning' => 'On saving, it runs on every existing conversation that meets the conditions. This can\'t be undone.',
            'conditions' => 'Conditions', 'conditions_help' => 'All of the groups must be met; within a group, one of its conditions.',
            'workflow_actions' => 'Actions', 'actions_help' => 'Done in this order.', 'and' => 'and', 'or' => 'or',
            'select_condition' => 'Select a condition', 'select_action' => 'Select an action',
            'minutes' => 'Minutes', 'hours' => 'Hours', 'days' => 'Days', 'add_or' => '+ OR', 'add_and' => '+ AND', 'add_action' => '+ Action',
            'subject' => 'Subject', 'without_signature' => 'Without signature', 'conv_history' => 'Conversation History',
            'use_global_setting' => 'Use global setting', 'history_none' => 'None', 'last_message' => 'Last message', 'full_history' => 'Full history',
            'sender_name' => 'Sender Name', 'sender_assignee' => 'Assignee or Mailbox name (if unassigned)', 'sender_mailbox' => 'Mailbox name',
            'sender_workflow' => 'Workflow-user name', 'danger_zone' => 'Danger Zone', 'delete_workflow' => 'Delete this workflow?',
            'workflow_deleted' => 'Workflow deleted', 'workflow_saved' => 'Workflow saved',
            'workflow_saved_existing' => 'Workflow saved: it runs on existing conversations in the background.',
            'error_occurred' => 'Error occurred', 'insert_variable' => 'Insert Variable', 'switch_markdown' => 'Switch to Markdown',
            'before_markdown' => 'Written before Markdown. Switching converts the text; nothing changes until you save.',
        ],
        // The knowledge base (js/app/kb.js).
        'kb' => [
            'knowledge_base' => 'Knowledge Base', 'all_articles' => 'All Articles', 'edit' => 'Edit', 'kb_search' => 'Search', 'no_articles' => 'No articles found.',
            'kb_empty' => 'Articles for your team: how things work, answers to common questions. Insert them in replies from the editor; the AI drafts replies with them.',
            'no_category' => 'No category', 'all_mailboxes' => 'All Mailboxes', 'updated_by' => 'Updated :date by :person',
            'new_article' => 'New Article', 'article_title' => 'Title', 'category' => 'Category', 'category_pick' => 'Pick one or type a new one.',
            'kb_mailbox' => 'Mailbox', 'article' => 'Article', 'danger_zone' => 'Danger Zone', 'delete_article' => 'Delete this article?',
            'article_saved' => 'Article saved', 'article_deleted' => 'Article deleted', 'error_occurred' => 'Error occurred',
            'switch_markdown' => 'Switch to Markdown', 'before_markdown' => 'Written before Markdown. Switching converts the text; nothing changes until you save.',
        ],
        // Settings › General, Mail Settings, Alerts, Retention, Appearance (js/app/appsettings.js) and AI (aisettings.js), with Notifications' words (new users' defaults).
        'settings' => [
            'general' => 'General', 'company_name' => 'Company Name', 'default_language' => 'Default Language', 'timezone' => 'Timezone',
            'time_format' => 'Time Format', 'time_12' => '12-hour clock (e.g. 2:13pm)', 'time_24' => '24-hour clock (e.g. 14:13)',
            'conversations' => 'Conversations', 'conversation_number' => 'Conversation Number', 'number_id' => 'Equal to conversation ID',
            'number_custom' => 'Custom', 'next_number' => 'Next Conversation #',
            'next_number_help' => 'This number is not visible to customers. It is only used to track conversations within :app_name',
            'user_permissions' => 'User Permissions', 'emails_to_customers' => 'Emails to Customers', 'conv_history' => 'Conversation History',
            'history_none' => 'Do not include previous messages', 'history_last' => 'Include the last message',
            'history_full' => 'Send full conversation history', 'max_message_size' => 'Max. Message Size', 'open_tracking' => 'Open Tracking',
            'customer_photos' => 'Customer Photos', 'none' => 'None', 'without_photo' => 'Without a Photo', 'initials' => 'Initials',
            'customer_photos_help' => 'For customers without a photo of their own. Gravatar receives a hash of their email address; Unavatar receives the address itself.',
            'spread_word' => 'Spread the Word',
            'spread_word_help' => 'Add "Powered by :app_name" footer text to the outgoing emails to invite more developers to the project and make the application better.',
            'emails_to_users' => 'Notification Emails to Users', 'reminder_words' => 'Attachment Reminder', 'words' => 'Words',
            'attachment_reminder_help' => 'When a reply contains one of these (one per line) but has no attachment, Tallport asks before sending. Empty: never.',
            'system_emails' => 'System Emails', 'system_emails_help' => 'These settings are used to send system emails (alerts to admin and invitation emails to users).',
            'system_webmail_help' => 'If you want to send system emails via webmail providers (Gmail, Yahoo, etc), use only SMTP method and make sure that SMTP username is equal to \'Mail From\', otherwise webmail provider won\'t send emails.',
            'mail_from' => 'Mail From', 'send_method' => 'Send Method', 'php_mail' => 'PHP\'s mail() function', 'sendmail' => 'Sendmail', 'smtp' => 'SMTP',
            'sendmail_path' => 'PHP sendmail path:', 'smtp_server' => 'SMTP Server', 'port' => 'Port', 'username' => 'Username', 'password' => 'Password',
            'encryption' => 'Encryption', 'access_key_id' => 'Access Key ID', 'secret_access_key' => 'Secret Access Key', 'region' => 'Region',
            'domain' => 'Domain', 'api_key' => 'API Key', 'server_token' => 'Server Token', 'message_stream' => 'Message Stream',
            'message_stream_help' => 'Optional; the default transactional stream when empty.', 'send_test' => 'Send Test', 'send_test_to' => 'Send Test To',
            'send_test_help' => 'Make sure to save settings before testing.',
            'email_sent' => 'Email passed for delivery. If you don\'t receive a test email, check your mail server logs.',
            'fetching_emails' => 'Fetching Emails', 'fetching_interval' => 'Fetching Interval', 'every_minute' => 'Every minute',
            'every_minutes' => 'Every :number minutes', 'hourly' => 'Hourly', 'noreply_addresses' => 'No-Reply Addresses', 'addresses' => 'Addresses',
            'noreply_help' => 'Agents are warned when writing to these addresses, and auto replies are not sent to them. One per line: a name before the @ (part of it is enough) or a whole address; * matches anything, a dash also matches an underscore or nothing.',
            'always_included' => 'Always included', 'admin_alerts' => 'Email Alerts For Administrators', 'fetching_problems' => 'Fetching Problems',
            'fetching_problems_help' => 'Send alert if application could not fetch emails for a period of time.', 'check_interval' => 'Check Interval (minutes)',
            'logs_monitoring' => 'Logs Monitoring', 'logs_monitoring_help' => 'Send new log records by email.', 'logs_to_monitor' => 'Logs to Monitor',
            'check_frequency' => 'Check Frequency', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly',
            'fetch_threshold' => 'Fetch Errors Threshold',
            'fetch_threshold_help' => 'Suppress transient fetch errors (e.g. brief IMAP connection drops) unless the same error occurs at least this many times within the check frequency window. Set to 1 to disable filtering.',
            'extra_recipients' => 'Extra Recipients', 'extra_recipients_help' => 'Comma separated emails of extra recipients.',
            'default_subscriptions' => 'Default Subscriptions For New Users', 'error_occurred' => 'Error occurred',
            'retention' => 'Retention', 'retention_footer' => 'Deleted conversations stay in backups until those are replaced.',
            'delete_old' => 'Delete Old Conversations and Customers',
            'delete_old_help' => 'Off: only logs are cleaned up. On: every night, what the periods below no longer keep is deleted.',
            'next_run' => 'Next Run', 'if_on' => 'If Switched On Now',
            'retention_preview' => ':expired conversations expire, :deleted are deleted for good, :customers customers are deleted.',
            'conversations_footer' => 'A customer who writes again gets their expired conversations back, and all their conversations are kept longer. A conversation or customer on legal hold is never deleted.',
            'keep_closed' => 'Keep Closed Conversations For',
            'keep_closed_help' => 'After their last message, or the customer\'s last message in any conversation, whichever is later. Active and Pending conversations are kept.',
            'delete_expired' => 'Delete Expired Conversations After', 'delete_expired_help' => 'Expired conversations wait in the Deleted folder, where they can be restored.',
            'max_age' => 'Maximum Age',
            'max_age_help' => 'Conversations whose last message is older expire, even for customers who still write. Off: they are kept as long as the customer stays in touch.',
            'deleted_spam' => 'Deleted and Spam', 'empty_deleted' => 'Empty Deleted Folder After', 'empty_deleted_help' => 'Conversations agents deleted.',
            'delete_spam' => 'Delete Spam After', 'retention_customers' => 'Customers', 'delete_customers' => 'Delete Customers Without Conversations After',
            'delete_customers_help' => 'Counted from their last message. Writing again makes them a customer anew.', 'retention_team_chat' => 'Team Chat',
            'delete_team_chat' => 'Delete Team Chat Messages After', 'delete_team_chat_help' => 'Messages and their files, counted from when they were sent.',
            'retention_logs' => 'Logs', 'logs_footer' => 'Logs are cleaned up even when retention is off.', 'outgoing_emails' => 'Outgoing Emails',
            'outgoing_emails_help' => 'Also used for the Outgoing Telegram log.', 'activity_log' => 'Activity Log', 'save' => 'Save',
            'settings_updated' => 'Settings updated', 'branding' => 'Branding', 'header_logo' => 'Header Logo', 'login_banner' => 'Login Page Banner',
            'favicon' => 'Favicon', 'light' => 'Light', 'dark' => 'Dark', 'image_file' => 'File', 'remove_image' => 'Remove', 'accent' => 'Accent Color',
            'accent_help' => 'People can choose their own in their Preferences.', 'tab_name' => 'Name', 'tab_name_help' => 'In browser tabs.',
            'page_footer' => 'Footer', 'page_footer_help' => 'Instead of the copyright line at the bottom of the pages.', 'custom_css' => 'Custom CSS',
            'email_header' => 'Header', 'email_header_help' => 'Above replies and auto replies.', 'widgets' => 'Widgets', 'powered_by' => 'Powered By',
            'powered_by_help' => 'Show "Powered by" in widgets for customers (such as the knowledge base widget)', 'switch_markdown' => 'Switch to Markdown',
            'before_markdown' => 'Written before Markdown. Switching converts the text; nothing changes until you save.', 'blue' => 'Blue',
            'purple' => 'Purple', 'pink' => 'Pink', 'red' => 'Red', 'orange' => 'Orange', 'yellow' => 'Yellow', 'green' => 'Green', 'graphite' => 'Graphite',
            'ai_own_keys' => 'Use Your Own API Keys',
            'ai_own_keys_help' => 'Your host provides the AI. Use your own API keys instead, for privacy or to pay the provider yourself.',
            'ai_providers' => 'Providers',
            'ai_providers_footer' => 'API keys: leave the masked value unchanged to keep the current key. Some local providers do not require a key.',
            'ai_provider' => 'Provider', 'api_key' => 'API Key', 'ai_base_url' => 'Base URL',
            'ai_base_url_help' => 'Optional. Leave blank to use the selected provider default.', 'ai_fast_mode' => 'Fast Mode',
            'ai_remove_provider' => 'Remove This Provider', 'ai_remove_provider_help' => 'Features using it switch to the first provider.',
            'ai_add_provider' => 'Add Provider', 'add' => 'Add', 'cancel' => 'Cancel', 'remove' => 'Remove', 'ai_models' => 'Models',
            'ai_models_footer' => 'When the primary model fails (unreachable, out of credit, a wrong key or model), the backup is used.',
            'ai_feature' => 'Feature', 'ai_primary' => 'Primary Model', 'ai_backup' => 'Backup Model', 'ai_docs_section' => 'Documentation',
            'ai_no_embeddings' => 'The selected embedding provider does not support embeddings, so drafts are made without documentation. Summaries and translations are not affected.',
            'ai_embedding_provider' => 'Embedding Provider', 'ai_same_provider' => 'Same as AI Provider', 'ai_embedding_api_key' => 'Embedding API Key',
            'ai_embedding_api_key_help' => 'Leave blank when reusing the AI provider key. Leave the masked value unchanged to keep the current key.',
            'ai_embedding_base_url' => 'Embedding Base URL',
            'ai_embedding_base_url_help' => 'Optional. Leave blank to use the selected embedding provider default.', 'ai_embedding_model' => 'Embedding Model',
            'ai_chunk_size' => 'Chunk Size', 'ai_chunk_overlap' => 'Chunk Overlap', 'ai_retrieval_limit' => 'Retrieval Limit', 'ai_language' => 'Language',
            'ai_language_help' => 'Summaries and translations are in this language, unless a mailbox or user has its own.',
            'ai_summary_start' => 'Summary Start', 'ai_summary_start_help' => 'Summarize conversations with more messages than this.',
            'ai_drafts_per_day' => 'Drafts Per Day',
            'ai_drafts_per_day_help' => 'Reply drafts each user can make per day, unless the user has their own limit. 0 turns drafting off.',
            'ai_daily_tokens' => 'Daily Tokens Per Mailbox',
            'ai_daily_tokens_help' => 'Tokens each mailbox may use per day, for all AI features. When they are used up, the AI is unavailable in that mailbox until tomorrow. 0: no limit.',
            'ai_translations_per_hour' => 'Translations Per Customer Per Hour',
            'ai_translations_per_hour_help' => 'Messages of one customer translated per hour, against floods; more are shown untranslated. 0: no limit.',
            'api_section' => 'API', 'api_key_help' => 'The global key may do everything, in every mailbox. Users can make keys that act as themselves in their profile (API Keys).',
            'api_key_header' => 'Send the key in the X-Tallport-API-Key header.', 'cors_hosts' => 'Allowed CORS Hosts',
            'cors_hosts_help' => 'Websites that may call the API from a browser, comma separated; * for any. Leave empty for none.',
            'new_api_key' => 'Generate a New API Key', 'new_api_key_confirm' => 'Integrations using the current API key will stop working. Continue?',
            'new_api_key_done' => 'A new API key has been generated', 'api_keys' => 'API Keys', 'api_user' => 'User', 'api_key_name' => 'Name',
            'api_key_token' => 'Key', 'api_access' => 'Access', 'api_mailboxes' => 'Mailboxes', 'api_last_used' => 'Last used',
            'api_read_write' => 'Read and write', 'api_read_only' => 'Read only', 'api_all' => 'All', 'api_never' => 'Never', 'api_revoke' => 'Revoke',
            'api_revoke_confirm' => 'Revoke this API key?', 'api_revoked' => 'API key revoked', 'api_no_keys' => 'No API keys yet.', 'webhooks' => 'Webhooks',
            'webhooks_footer' => 'Events are sent as a POST with the conversation or customer as JSON (as the API returns it). The X-Tallport-Event header names the event; X-Tallport-Signature is the base64 HMAC-SHA1 of the body with the secret key below. Failed deliveries are tried again for about an hour and a half.',
            'webhook_secret' => 'Secret Key', 'webhook_events_count' => '1 event|:count events', 'add_webhook' => 'Add Webhook',
            'webhook_status' => 'Status', 'webhook_not_used' => 'Not used yet', 'webhook_url' => 'URL', 'webhook_events' => 'Events',
            'webhook_mailboxes' => 'Mailboxes', 'webhook_mailboxes_footer' => 'None: conversations of every mailbox. Customer events are always sent.',
            'webhook_failed' => 'Failed deliveries', 'webhook_date' => 'Date', 'webhook_event' => 'Event', 'webhook_error' => 'Error',
            'webhook_attempts' => 'Attempts', 'webhook_danger' => 'Danger Zone', 'delete_webhook' => 'Delete Webhook',
            'delete_webhook_confirm' => 'Delete this webhook?', 'webhook_delete' => 'Delete', 'webhook_saved' => 'Webhook saved',
            'webhook_deleted' => 'Webhook deleted', 'webhook' => 'Webhook',
            // The sections' titles (SettingsController::getSections()).
            'section_general' => 'General', 'section_emails' => 'Mail Settings', 'section_alerts' => 'Alerts', 'section_ai' => 'AI',
            'section_ai_host' => 'AI Provided by the Host', 'section_api' => 'API & Webhooks', 'section_retention' => 'Retention',
            'section_branding' => 'Appearance',
        ],
    ];

    /**
     * What Settings' search finds a browser-drawn page by (App\Misc\Sidebar::pageKeywords()): its
     * section titles and row names, in English.
     */
    const PAGE_KEYWORDS = [
        'system_updates' => ['Software Update', 'App Version', 'Check for Updates', 'Update Now'],
        'system' => [
            'Needs Attention', 'Info', 'App Version', 'Date & Time', 'Timezone', 'Protocol', 'Database', 'Search Index', 'Retention',
            'Web Server', 'PHP Version', 'Maximum Upload Size', 'Requirements', 'PHP Extensions', 'PHP Functions', 'Folders',
            'Background Tasks', 'Can\'t use cron?', 'Queued Jobs', 'Failed Jobs', 'Maintenance', 'Clear Cache', 'Update Database',
            'Sign Out Everyone', 'Files', 'Check Files',
        ],
        'logs' => ['Outgoing Emails', 'Send Errors', 'Fetch Errors', 'Users', 'System', 'App Logs', 'AI'],
        'modules' => ['Installed Modules', 'Activate', 'Deactivate', 'Update Now'],
        'profile' => [
            'Profile', 'First Name', 'Last Name', 'Email', 'Alternate Emails', 'Job Title', 'Phone Number', 'Photo', 'Change Your Password',
            'Current Password', 'New Password', 'Confirm Password',
        ],
        'preferences' => [
            'General', 'Language', 'Timezone', 'Time Format', 'Keyboard Shortcuts', 'Replies', 'Status After a Reply', 'Reply Editor',
            'When a Conversation Moves', 'Translation', 'No Translation Needed', 'Appearance', 'Accent Color',
        ],
        'notifications' => ['Email', 'Browser', 'There is a new conversation', 'A conversation is assigned to me', 'To one of my conversations'],
        'security' => ['Two-Factor Authentication', 'Passkeys', 'Recovery codes', 'Add a Passkey', 'Turn On Two-Factor Authentication'],
        'api_keys' => ['API Keys', 'New API Key', 'Name', 'Access', 'Mailboxes', 'Create API Key'],
        'mailboxes' => ['Mailboxes', 'New Mailbox', 'Mailbox Settings', 'Open Mailbox', 'Delete Mailbox'],
        'settings_general' => [
            'General', 'Company Name', 'Default Language', 'Timezone', 'Time Format', 'Conversations', 'Conversation Number', 'Next Conversation #',
            'User Permissions', 'Emails to Customers', 'Conversation History', 'Max. Message Size', 'Open Tracking', 'Customer Photos',
            'Without a Photo', 'Spread the Word', 'Notification Emails to Users', 'Attachment Reminder', 'Words',
        ],
        'settings_emails' => [
            'System Emails', 'Mail From', 'Send Method', 'SMTP Server', 'Port', 'Username', 'Password', 'Encryption', 'Send Test',
            'Send Test To', 'Fetching Emails', 'Fetching Interval', 'No-Reply Addresses', 'Addresses',
        ],
        'settings_retention' => [
            'Retention', 'Delete Old Conversations and Customers', 'Conversations', 'Keep Closed Conversations For', 'Delete Expired Conversations After',
            'Maximum Age', 'Deleted and Spam', 'Empty Deleted Folder After', 'Delete Spam After', 'Customers',
            'Delete Customers Without Conversations After', 'Team Chat', 'Delete Team Chat Messages After', 'Logs', 'Outgoing Emails',
            'Notifications', 'Activity Log',
        ],
        'settings_branding' => [
            'Branding', 'Header Logo', 'Login Page Banner', 'Favicon', 'Accent Color', 'Name', 'Footer', 'Custom CSS', 'Emails to Customers',
            'Header', 'Widgets', 'Powered By',
        ],
        'settings_ai' => [
            'Use Your Own API Keys', 'Providers', 'Add Provider', 'API Key', 'Base URL', 'Fast Mode', 'Models', 'Primary Model', 'Backup Model',
            'Documentation', 'Embedding Provider', 'Embedding API Key', 'Embedding Base URL', 'Embedding Model', 'Chunk Size', 'Chunk Overlap',
            'Retrieval Limit', 'Conversations', 'Language', 'Summary Start', 'Drafts Per Day', 'Daily Tokens Per Mailbox',
            'Translations Per Customer Per Hour',
        ],
        'settings_ai_host' => [
            'Providers', 'Add Provider', 'API Key', 'Base URL', 'Fast Mode', 'Models', 'Primary Model', 'Backup Model', 'Documentation',
            'Embedding Provider', 'Embedding API Key', 'Embedding Base URL', 'Embedding Model', 'Daily Tokens Per Mailbox',
        ],
        'settings_api' => [
            'API', 'API Key', 'Allowed CORS Hosts', 'Generate a New API Key', 'API Keys', 'Webhooks', 'Secret Key', 'Add Webhook', 'URL', 'Events',
        ],
        'settings_alerts' => [
            'Email Alerts For Administrators', 'Fetching Problems', 'Check Interval (minutes)', 'Logs Monitoring', 'Logs to Monitor',
            'Check Frequency', 'Fetch Errors Threshold', 'Extra Recipients', 'Default Subscriptions For New Users',
        ],
        'users' => [
            'Create a New User', 'Account', 'First Name', 'Last Name', 'Email', 'Role', 'Disabled', 'AI Drafts Per Day', 'Permissions',
            'Mailboxes', 'User Permissions', 'Password', 'Send an Invite Email', 'Danger Zone',
        ],
    ];

    /**
     * A page's own words (PAGE_LABELS), in the user's language.
     */
    public static function pageLabels($page)
    {
        return array_map(fn ($text) => __($text), self::PAGE_LABELS[$page]);
    }

    /**
     * The window of the page loaded, which the browser draws at once (js/app/shell.js), its page then
     * in it: the kind it is (the app's workspace, Settings' drill-down, or the page alone: embedded
     * with x_embed, or printed), whether it's the inbox (a list and an inspector beside the page)
     * with a conversation open, or a page of a mailbox's settings (their list beside it), its sidebar,
     * and what the page before said happened (toast()). $view_data: the view's mailbox, folder and
     * conversation, and the mailbox a module's page is among the settings of (layouts/app).
     */
    public static function window(User $user, array $view_data = [])
    {
        $bare = !empty(request()->x_embed) || !empty(request()->input('print'));
        $kind = $bare ? 'bare' : (Sidebar::isSettings() ? 'settings' : 'app');
        $conversation = $view_data['conversation'] ?? null;
        $inbox = $kind == 'app' && !empty($view_data['folder']) && !($conversation && $conversation->isDraft());
        $sidebars = [
            'app'      => fn () => self::sidebarData($user, ...Sidebar::current($view_data)),
            'settings' => fn () => self::settingsSidebarData($user),
            'bare'     => fn () => null,
        ];

        return [
            'kind'         => $kind,
            'inbox'        => $inbox,
            'conversation' => $inbox && $conversation,
            'settings'     => $kind == 'app' && (!empty($view_data['settings_mailbox']) || Sidebar::isMailboxSettings()),
            'sidebar'      => $sidebars[$kind](),
            'toast'        => self::toast(),
        ];
    }

    /**
     * A module's page (a view of its own on layouts/app), for the browser to show in its window
     * (js/app/modulepage.js): its title, the mailbox whose settings it's among (mailboxes/sidebar_menu)
     * with its address there, and the row of Settings' sidebar it is.
     */
    public static function modulePage($title, ?Mailbox $mailbox = null)
    {
        $link = $mailbox ? collect(MailboxSettings::moduleLinks($mailbox))->firstWhere('isCurrent', true) : null;
        $route = request()->route();

        return [
            // A section's text, escaped (layouts/app).
            'title'   => $link['label'] ?? html_entity_decode($title, ENT_QUOTES),
            'mailbox' => $mailbox ? ['id' => (string) $mailbox->id, 'name' => (string) $mailbox->name, 'url' => $link['url'] ?? null] : null,
            'current' => $route && $route->getName() == 'settings' ? route('settings', ['section' => $route->parameter('section') ?: 'general']) : null,
        ];
    }

    /**
     * What the page before said happened (a floating flash message in the session), as a toast: text,
     * though some are HTML (a link); null without one.
     */
    protected static function toast()
    {
        foreach (['flash_success_floating' => 'success', 'flash_warning_floating' => 'success', 'flash_error_floating' => 'danger'] as $key => $tone) {
            if (session($key)) {
                return ['message' => html_entity_decode(strip_tags((string) session($key))), 'tone' => $tone];
            }
        }
        $toast = null;
        foreach ((array) session('flashes_floating') as $flash) {
            if (!empty($flash['text']) && (empty($flash['role']) || User::checkRole($flash['role']))) {
                $toast = ['message' => html_entity_decode(strip_tags((string) $flash['text'])), 'tone' => ($flash['type'] ?? '') == 'danger' ? 'danger' : 'success'];
                break;
            }
        }
        // Flashes set in a service provider may not be removed.
        session()->forget('flashes_floating');

        return $toast;
    }

    /**
     * The app's sidebar as the server decides it (App\Misc\Sidebar, with modules' filters), for the
     * browser to draw (js/app/sidebar.js): All Mailboxes' folders and each mailbox's, in order (Spam
     * and Deleted under More; Drafts and Deleted only with something in them), what modules add
     * (their hooks' HTML), the unread counts until the inbox's syncs give them, Team Chat's unread
     * messages and the newest of them, and the row of the page shown (current: its address) in the mailbox open
     * (open: the one the user works in, Sidebar::current()).
     */
    public static function sidebarData(User $user, $mailbox_id = null, $folder_id = null)
    {
        $mailboxes = Sidebar::mailboxes($user);
        $single = count($mailboxes) == 1;
        $data = [
            'all'          => AllMailboxes::isAvailable($user) ? self::sidebarFolders(AllMailboxes::mailbox(), AllMailboxes::folders($user)) : null,
            'mailboxes'    => [],
            'open'         => $mailbox_id ? (string) $mailbox_id : null,
            'current'      => null,
            'teamUnread'   => $mailboxes ? TeamMessage::unreadTotal($user) : null,
            'teamNewest'   => TeamMessage::newestUnreadOfAll($user),
            'counts'       => Sidebar::unreadCounts($user),
            'afterButtons' => self::printed(fn () => \Eventy::action('mailbox.after_sidebar_buttons')),
            'append'       => self::printed(fn () => \Eventy::action('menu.append')),
        ];
        foreach ($mailboxes as [$mailbox, $folders]) {
            $data['mailboxes'][] = [
                'id'             => (string) $mailbox->id,
                'name'           => (string) $mailbox->name,
                'accent'         => $mailbox->accent ?: 'blue',
                'isArchived'     => $mailbox->isArchived(),
                'isMuted'        => (bool) $user->mailboxSettings($mailbox->id)->mute,
                'settingsUrl'    => $user->can('updateSettings', $mailbox) || $user->can('updateEmailSignature', $mailbox) || $user->can('update', $mailbox)
                    ? route('mailboxes.update', ['id' => $mailbox->getSlug()]) : null,
                'beforeName'     => self::printed(fn () => $single ? \Eventy::action('menu.mailbox_single.before_name', $mailbox) : \Eventy::action('menu.mailbox.before_name', $mailbox)),
                'afterName'      => self::printed(fn () => $single ? \Eventy::action('menu.mailbox_single.after_name', $mailbox) : \Eventy::action('menu.mailbox.after_name', $mailbox)),
                'buttons'        => self::printed(fn () => \Eventy::action('mailbox.sidebar.buttons', $mailbox)),
                'folders'        => self::sidebarFolders($mailbox, $folders),
            ];
        }
        $all = $mailbox_id && AllMailboxes::isAllMailboxes($mailbox_id);
        foreach ($all ? [['folders' => $data['all'] ?: []]] : $data['mailboxes'] as $group) {
            foreach ($group['folders'] as $folder) {
                if ($folder_id && $folder['id'] === (string) $folder_id) {
                    $data['current'] = $folder['url'];
                }
            }
        }
        if (!$data['current'] && request()->route() && request()->route()->getName() == 'mailboxes.team_chat') {
            $data['current'] = route('team_chat');
        }

        return $data;
    }

    /**
     * Settings' sidebar (js/app/settingssidebar.js): the user's account and its pages, the app's settings
     * and Manage, each where the user may go; each row with what Settings' search finds it by (search),
     * and where modules add theirs, what they print (html).
     */
    public static function settingsSidebarData(User $user)
    {
        $row = fn ($url, $text, $icon, $search, $extra = []) => ['url' => $url, 'text' => $text, 'icon' => $icon, 'search' => $search] + $extra;
        $own = [
            $row(route('own.profile'), __('Profile'), 'circle-user', Sidebar::pageKeywords('profile')),
            $row(route('own.security'), __('Security'), 'lock', Sidebar::pageKeywords('security')),
            $row(route('own.preferences'), __('Preferences'), 'sliders-horizontal', Sidebar::pageKeywords('preferences')),
            $row(route('own.notifications'), __('Notifications'), 'bell', Sidebar::pageKeywords('notifications')),
            $row(route('own.api_keys'), __('API Keys'), 'key-round', Sidebar::pageKeywords('api_keys')),
        ];
        $groups = [['heading' => null, 'label' => __('Account'), 'rows' => $own]];
        if ($user->isAdmin()) {
            $icons = ['general' => 'settings', 'emails' => 'mail', 'alerts' => 'bell-ring', 'ai' => 'sparkles', 'ai_host' => 'server', 'api' => 'webhook', 'retention' => 'archive', 'branding' => 'palette'];
            $sections = [];
            foreach (app(\App\Http\Controllers\SettingsController::class)->getSections() as $name => $section) {
                $sections[] = $row(route('settings', ['section' => $name]), (string) $section['title'], $icons[$name] ?? 'settings', Sidebar::sectionKeywords($name));
                if ($name === 'general' && $user->can('operate') && !config('app.disable_updating')) {
                    $sections[] = $row(route('system.updates'), __('Software Update'), 'download', Sidebar::pageKeywords('system_updates'));
                }
            }
            $groups[] = ['heading' => __('Settings'), 'rows' => $sections];
        }
        $may_edit_users = $user->isAdmin() || $user->hasPermission(User::PERM_EDIT_USERS);
        if ($may_edit_users || \Eventy::filter('menu.manage.can_view', false)) {
            $manage = [];
            // Admins': creating and deleting mailboxes. A mailbox's settings are in the mailbox (found there).
            if ($user->isAdmin()) {
                $manage[] = $row(route('mailboxes'), __('Mailboxes'), 'inbox', Sidebar::pageKeywords('mailboxes'));
            }
            $manage[] = ['html' => self::printed(fn () => \Eventy::action('menu.manage.after_mailboxes'))];
            if ($may_edit_users) {
                $manage[] = $row(route('users'), __('Users'), 'users', Sidebar::pageKeywords('users'));
            }
            // Modules and Status: the operator's (HOSTING.md); Status says what needs attention, as
            // System Status found it last.
            if ($user->can('operate')) {
                $manage[] = $row(route('modules'), __('Modules'), 'puzzle', Sidebar::pageKeywords('modules'));
                $problems = (int) \Cache::get(\App\Http\Controllers\SystemController::PROBLEM_COUNT_CACHE);
                $manage[] = $row(route('system'), __('Status'), 'server', Sidebar::pageKeywords('system'), $problems ? [
                    'badge' => $problems,
                    'label' => trans_choice('Status, 1 needs attention|Status, :count need attention', $problems),
                ] : []);
            }
            if ($user->isAdmin()) {
                $manage[] = $row(route('logs'), __('Logs'), 'file-text', Sidebar::pageKeywords('logs'));
            }
            $manage[] = ['html' => self::printed(fn () => \Eventy::action('menu.manage.append'))];
            $groups[] = ['heading' => __('Manage'), 'rows' => array_values(array_filter($manage, fn ($item) => !isset($item['html']) || $item['html'] !== ''))];
        }

        return [
            'account' => [
                'url'      => route('own.profile'),
                'name'     => (string) $user->getFullName(),
                'email'    => (string) $user->email,
                'photo'    => $user->photo_url ? $user->getPhotoUrl() : null,
                'initials' => mb_strtoupper(mb_substr((string) $user->first_name, 0, 1).mb_substr((string) $user->last_name, 0, 1)),
                'search'   => __('Account'),
            ],
            'groups'  => $groups,
        ];
    }

    /**
     * The app's footer: Tallport and its licence, or what modules say
     * (footer.text); for admins its version.
     */
    public static function footer(?User $user)
    {
        $footer = \Eventy::filter('footer.text', '') ?: '&copy; 2018-'.date('Y').' '.\Helper::productCreditHtml().' — '.e(__('Free open source help desk & shared mailbox'));
        if ($user && $user->isAdmin()) {
            $footer .= '<br/>'.($user->can('operate') ? '<a href="'.e(route(config('app.disable_updating') ? 'system' : 'system.updates')).'">'.e(config('app.version')).'</a>' : e(config('app.version')));
        }

        return $footer;
    }

    /**
     * A mailbox's folders in the sidebar (or All Mailboxes'): their names, addresses (with modules'
     * folder.url) and icons; under More (Spam, Deleted); shown only with something in them (Drafts,
     * Deleted: total, until the inbox's syncs give theirs).
     */
    protected static function sidebarFolders(Mailbox $mailbox, $folders)
    {
        return collect($folders)->map(fn ($folder) => [
            'id'        => (string) $folder->id,
            'name'      => (string) $folder->getTypeName(),
            'url'       => $folder->url($mailbox->id),
            'icon'      => Sidebar::FOLDER_ICONS[$folder->type] ?? 'folder',
            'more'      => in_array($folder->type, [Folder::TYPE_SPAM, Folder::TYPE_DELETED]),
            'hideEmpty' => in_array($folder->type, [Folder::TYPE_DRAFTS, Folder::TYPE_DELETED]),
            'total'     => (int) $folder->total_count,
        ])->values()->all();
    }

    /**
     * The sidebar's footer: how many notifications are unread (the bell), and the account menu: the
     * user, where they may go (the rest of the app, their account), what modules add.
     */
    protected static function account(User $user)
    {
        $mailboxes = collect(Sidebar::mailboxes($user))->pluck(0);
        $link = fn ($label, $url) => ['label' => $label, 'url' => $url];
        $app = [$link(__('Knowledge Base'), route('kb'))];
        if (\App\Http\Controllers\ReportsController::canAccess($user)) {
            $app[] = $link(__('Reports'), route('reports.conversations'));
        }
        // Builders people work in, not settings: workflows and saved replies (where the user may edit them).
        $workflow_mailbox = $user->isAdmin() ? null : $mailboxes->first(fn ($mailbox) => \App\Workflow::canEdit($user, $mailbox));
        if ($user->isAdmin() || $workflow_mailbox) {
            $app[] = $link(__('Workflows'), $user->isAdmin() ? route('workflows') : route('mailboxes.workflows', ['mailbox_id' => $workflow_mailbox->getSlug()]));
        }
        $reply_mailbox = $mailboxes->first(fn ($mailbox) => \App\SavedReply::canManage($user, $mailbox));
        if ($reply_mailbox) {
            $app[] = $link(__('Saved Replies'), route('mailboxes.saved_replies', ['id' => $reply_mailbox->getSlug()]));
        }
        // Settings: the sidebar then lists them (settingsSidebarData()).
        $app[] = $link(__('Settings'), $user->isAdmin() ? route('settings') : ($user->hasPermission(User::PERM_EDIT_USERS) ? route('users') : route('own.profile'))) + ['class' => 'app-sidebar__settings'];
        $own = [$link(__('Profile'), route('own.profile')), $link(__('Security'), route('own.security')), $link(__('Preferences'), route('own.preferences'))];
        if ($user->can('updateNotifications', $user)) {
            $own[] = $link(__('Notifications'), route('own.notifications'));
        }
        $own[] = $link(__('API Keys'), route('own.api_keys'));

        return [
            'name'          => (string) $user->getFullName(),
            'photo'         => $user->photo_url ? $user->getPhotoUrl() : null,
            'initials'      => mb_strtoupper(mb_substr((string) $user->first_name, 0, 1).mb_substr((string) $user->last_name, 0, 1)),
            'nameAppend'    => self::printed(fn () => \Eventy::action('menu.user.name_append', $user)),
            'app'           => $app,
            'own'           => $own,
            'afterProfile'  => self::printed(fn () => \Eventy::action('menu_right.user.after_profile')),
            'shortcuts'     => (bool) $user->hasKeyboardShortcuts(),
            'notifications' => (int) $user->unreadNotificationsCount(),
            'logout'        => route('logout'),
        ];
    }

    /**
     * What a hook's listeners print (modules' HTML in the sidebar), for the browser to show as it is.
     */
    public static function printed(\Closure $hook)
    {
        ob_start();
        $hook();

        return trim((string) ob_get_clean());
    }

    /**
     * The alerts above the inbox's list ({tone, html, action}): what an admin should know (sending
     * or receiving failing), and what modules add (flash_messages.flashes).
     */
    public static function alerts()
    {
        $alerts = [];
        $flashes = \Eventy::filter('flash_messages.flashes', \Helper::maybeShowSendingProblemsAlert());
        foreach (is_array($flashes) ? $flashes : [] as $flash) {
            $html = !empty($flash['unescaped']) ? safe_raw_html($flash['text']) : e($flash['text']);
            $alerts[] = [
                'tone'   => in_array($flash['type'] ?? '', ['success', 'warning', 'danger']) ? $flash['type'] : 'info',
                'html'   => !empty($flash['title']) ? '<p><strong>'.e($flash['title']).'</strong></p><p>'.$html.'</p>' : (string) $html,
                'action' => !empty($flash['action']) ? ['url' => (string) $flash['action']['url'], 'label' => (string) $flash['action']['label']] : null,
            ];
        }

        return $alerts;
    }
}
