<?php

namespace App\Http\Controllers;

use App\Conversation;
use App\Folder;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Http\Request;
use Validator;

class MailboxesController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Mailboxes list.
     */
    public function mailboxes()
    {
        // Admins'; everyone else reaches a mailbox's settings from its menu in the sidebar.
        if (!auth()->user()->isAdmin()) {
            \Helper::denyAccess();
        }

        return view('mailboxes/mailboxes');
    }

    /**
     * New mailbox.
     */
    public function create()
    {
        $this->authorize('create', 'App\Mailbox');

        // New Mailbox is a dialog of Settings › Mailboxes.
        return redirect()->route('mailboxes', ['new' => 1]);
    }

    /**
     * An older address of a mailbox's settings page (routes/web.php): its address in the mailbox.
     */
    public function settingsMoved(Request $request)
    {
        $parameters = $request->route()->parameters();
        $to = $parameters['to'];
        unset($parameters['to']);
        $key = isset($parameters['mailbox_id']) ? 'mailbox_id' : 'id';
        // An ID, or a short name (2.53's and 2.55's addresses).
        $mailbox = \App\Misc\Addresses::findMailbox($parameters[$key]);
        if ($mailbox) {
            $parameters[$key] = $mailbox->getSlug();
        }
        $query = $request->getQueryString();

        return redirect()->to(route($to, $parameters).($query ? '?'.$query : ''), 301);
    }

    /**
     * A mailbox's General settings; where its settings start (/settings), which in a narrow window
     * is the list of its pages (mailboxes/sidebar_menu).
     */
    public function update($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $user = auth()->user();

        // Redirect to the accessible page.
        if (!$user->can('updateSettings', $mailbox)) {
            $accessible_route = '';

            $mailbox_settings = $user->mailboxSettings($mailbox->id);
            
            if (!is_array($mailbox_settings->access)) {
                $access_permissions = json_decode($mailbox_settings->access ?? '');
            } else {
                $access_permissions = $mailbox_settings->access;
            }

            if ($access_permissions && is_array($access_permissions)) {
                foreach ($access_permissions as $perm) {
                    $accessible_route = Mailbox::getAccessPermissionRoute($perm);
                    if ($accessible_route) {
                        break;
                    }
                }
            }
            if (!$accessible_route) {
                $accessible_route = \Eventy::filter('mailbox.accessible_settings_route', '', auth()->user(), $mailbox);
            }
            if ($accessible_route) {
                return redirect()->route($accessible_route, ['id' => $mailbox->id]);
            } else {
                \Helper::denyAccess();
            }
        }

        return view('mailboxes/update', ['mailbox' => $mailbox]);
    }

    /**
     * A mailbox's Email, a channel like the others, its Address tab: its address and aliases, and
     * what its emails to customers say (From name, header, signature), drawn in the browser with its
     * other tabs, Sending and Fetching (js/app/mailboxemail.js, MailboxEmail/get and /set).
     */
    public function email($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $user = auth()->user();
        if (!$user->can('updateSettings', $mailbox) && !$user->can('updateEmailSignature', $mailbox)) {
            \Helper::denyAccess();
        }

        return view('mailboxes/email', ['mailbox' => $mailbox]);
    }

    /**
     * A mailbox's AI Assistant: its features, language and glossary, chat translation and
     * customer context (the installation's providers and limits are in Settings › AI Assistant).
     */
    public function ai($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        if (!auth()->user()->isAdmin()) {
            \Helper::denyAccess();
        }

        return view('mailboxes/ai', [
            'mailbox'    => $mailbox,
            'configured' => \App\Ai\Settings::isConfigured(),
            'context'    => \App\Ai\CustomerContext::settings($mailbox),
        ]);
    }

    public function aiSave($id, Request $request)
    {
        $mailbox = Mailbox::findOrFail($id);
        if (!auth()->user()->isAdmin()) {
            \Helper::denyAccess();
        }
        // Not set up: the page's controls are off, nothing to save.
        if (!\App\Ai\Settings::isConfigured()) {
            return redirect()->route('mailboxes.ai', ['id' => $id]);
        }
        $validator = Validator::make($request->all(), [
            'glossary'                 => 'nullable|string|max:3000',
            'customer_context_url'     => 'nullable|url:http,https|max:2048',
            'customer_context_guidance' => 'nullable|string|max:6000',
        ]);
        if ($validator->fails()) {
            return $this->savedResponse(redirect()->route('mailboxes.ai', ['id' => $id])->withErrors($validator)->withInput(), $validator);
        }

        // One mailbox's entry in an option keyed by mailbox (removed when empty).
        $set = function ($name, $value) use ($mailbox) {
            $all = (array) \Option::get($name, []);
            if ($value === null || $value === '' || $value === []) {
                unset($all[$mailbox->id]);
            } else {
                $all[$mailbox->id] = $value;
            }
            \Option::set($name, $all);
        };
        $features = (array) $request->input('features', []);
        $set('aiassistant.mailbox_features_off', array_values(array_filter(\App\Ai\Settings::FEATURES, fn ($feature) => empty($features[$feature]))));
        $set('aiassistant.mailbox_agent_channels', array_values(array_intersect(\App\Ai\ChatAgent::CHANNELS, (array) $request->input('agent_channels', []))));
        $language = (string) $request->input('language', '');
        $set('aiassistant.mailbox_language', \App\Ai\Settings::isLanguage($language) ? $language : '');
        $set('aiassistant.translation_glossary', trim((string) $request->input('glossary', '')));
        $set('aiassistant.mailbox_chat_translation', $request->boolean('chat_translation') ? 1 : '');
        $set('aiassistant.mailbox_email_translation', $request->boolean('email_translation') ? 1 : '');
        // Off controls aren't sent: what they hold is kept while their switch is off.
        if ($request->boolean('chat_translation') || $request->boolean('email_translation')) {
            $set('aiassistant.mailbox_translation_note', $request->boolean('translation_note') ? 1 : '');
        }
        if (!empty($features['drafts'])) {
            $set('aiassistant.customer_context_url', trim((string) $request->input('customer_context_url', '')));
            $secret = (string) $request->input('customer_context_secret_key', '');
            if (!preg_match('/^\*+$/', $secret)) {
                $set('aiassistant.customer_context_secret_key', $secret === '' ? '' : encrypt($secret));
            }
            $header = (string) $request->input('customer_context_signature_header', '');
            $set('aiassistant.customer_context_signature_header', in_array($header, \App\Ai\CustomerContext::HEADERS) ? $header : '');
            $set('aiassistant.customer_context_guidance', trim((string) $request->input('customer_context_guidance', '')));
        }
        \Option::$cache = [];

        if (!$request->ajax()) {
            \Session::flash('flash_success_floating', __('Settings updated'));
        }

        return $this->savedResponse(redirect()->route('mailboxes.ai', ['id' => $id]));
    }

    /**
     * A mailbox's Permissions (drawn in the browser, saved with MailboxSettings/set).
     */
    public function permissions($id)
    {
        $mailbox = Mailbox::findOrFail($id);

        $this->authorize('updatePermissions', $mailbox);

        return view('mailboxes/permissions', ['mailbox' => $mailbox]);
    }

    /**
     * A mailbox's Email, its Sending tab (see email()).
     */
    public function connectionOutgoing($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('admin', $mailbox);

        // Its email's other tabs come with an address (Mailbox::hasEmail()).
        if (!$mailbox->hasEmail()) {
            return redirect()->route('mailboxes.email', ['id' => $mailbox->getSlug()]);
        }

        return view('mailboxes/email', ['mailbox' => $mailbox]);
    }

    /**
     * A mailbox's Email, its Fetching tab (see email()).
     */
    public function connectionIncoming($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('admin', $mailbox);

        // Its email's other tabs come with an address (Mailbox::hasEmail()).
        if (!$mailbox->hasEmail()) {
            return redirect()->route('mailboxes.email', ['id' => $mailbox->getSlug()]);
        }

        return view('mailboxes/email', ['mailbox' => $mailbox]);
    }

    /**
     * View mailbox.
     */
    /**
     * The mailbox's team chat: a room for the users who work in it (js/app/teamchat.js).
     */
    /**
     * Team Chat: the room the user opened last (App\TeamMessage::roomFor()).
     */
    public function teamChatOpen()
    {
        $mailbox = \App\TeamMessage::roomFor(auth()->user());
        if (!$mailbox) {
            \Helper::denyAccess();
        }

        return redirect()->route('mailboxes.team_chat', ['id' => $mailbox->id]);
    }

    /**
     * A mailbox's team chat; Team Chat opens it next time.
     */
    public function teamChat($id)
    {
        $mailbox = Mailbox::findOrFail($id);
        $this->authorize('viewCached', $mailbox);
        $user = auth()->user();
        if ($user->team_chat_mailbox_id != $mailbox->id) {
            User::where('id', $user->id)->update(['team_chat_mailbox_id' => $mailbox->id]);
            $user->team_chat_mailbox_id = $mailbox->id;
        }

        return view('mailboxes/team_chat', ['mailbox' => $mailbox]);
    }

    /**
     * A mailbox's folder, and a conversation beside its list (App\Misc\Addresses):
     * /mailbox/support/drafts[/1042[/58231]]. Older addresses (IDs, a name it had) work too; the page then shows its own (data-page-url).
     */
    public function view(Request $request, $id, $folder_id = null, $number = null, $thread_id = null)
    {
        $user = auth()->user();

        // A folder of All Mailboxes (back from a conversation opened there).
        if ($folder_id !== null && ctype_digit(ltrim((string) $folder_id, '-')) && in_array(-(int) $folder_id, \App\Misc\AllMailboxes::TYPES) && \App\Misc\AllMailboxes::isAvailable($user)) {
            return redirect()->route('mailboxes.all', ['folder_id' => $folder_id]);
        }

        $found = \App\Misc\Addresses::findMailbox($id);
        if (!$found) {
            abort(404);
        }
        $mailbox = Mailbox::findOrFailWithSettings($found->id, $user->id);
        $this->authorize('viewCached', $mailbox);

        $folders = $mailbox->getAssesibleFolders();

        $folder = null;
        if ($folder_id !== null) {
            $folder = \App\Misc\Addresses::findFolder($mailbox, $folder_id, $user);
            // A folder that isn't (a mistyped word): not another folder instead.
            if (!$folder) {
                abort(404);
            }
        }
        // A conversation beside the folder's list, perhaps at a message.
        if ($number && $folder) {
            $conversation = \App\Misc\Addresses::findConversation($mailbox, $number);
            if (!$conversation) {
                abort(404);
            }
            // Not in that folder (any more): its own folder's address, as the link to share goes.
            if (!(clone Conversation::getQueryByFolder($folder, $user->id))->where('conversations.id', $conversation->id)->exists()) {
                return redirect()->to(\App\Misc\Addresses::forConversation($conversation, \App\Misc\Sidebar::conversationFolder($conversation, $user), $thread_id));
            }
            \App\Misc\Sidebar::select($folder);
            $request->attributes->set('address_folder', $folder);
            $request->attributes->set('address_thread', $thread_id ? (int) $thread_id : null);

            return app(ConversationsController::class)->view($request, $conversation->id);
        }
        // By default we display Unassigned folder
        if (empty($folder)) {
            $folder = $folders->filter(function ($item) {
                return $item->type == Folder::TYPE_UNASSIGNED;
            })->first();
        }

        $this->authorize('view', $folder);
        \App\Misc\Sidebar::select($folder);

        $query_conversations = Conversation::getQueryByFolder($folder, $user->id);
        $conversations = $folder->queryAddOrderBy($query_conversations)->paginate(
            Conversation::DEFAULT_LIST_SIZE, ['*'], 'page', $request->get('page')
        );
        if ($open = ConversationsController::openFolder($request, $folder, $query_conversations, $conversations)) {
            return $open;
        }

        return view('mailboxes/view', [
            'mailbox'       => $mailbox,
            'folders'       => $folders,
            'folder'        => $folder,
            'conversations' => $conversations,
            'sidebar_counts' => \App\Misc\Sidebar::unreadCounts($user),
        ]);
    }

    /**
     * Users ajax controller.
     */
    public function ajax(Request $request)
    {
        $response = [
            'status' => 'error',
            'msg'    => '', // this is error message
        ];

        $user = auth()->user();

        switch ($request->action) {

            // Mute notifications
            case 'mute':
                if (!$user) {
                    \Helper::denyAccess();
                }

                $mailbox = Mailbox::find($request->mailbox_id);

                if (!$mailbox) {
                    $response['msg'] = __('Mailbox not found');
                } elseif (!$user->can('view', $mailbox)) {
                    $response['msg'] = __('Not enough permissions');
                }

                if (!$response['msg']) {

                    $mailbox_user = $user->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
                    if (!$mailbox_user && $user->isAdmin()) {
                        // Admin may not be connected to the mailbox yet
                        $user->mailboxes()->attach($mailbox->id);
                        $mailbox_user = $user->mailboxesWithSettings()->where('mailbox_id', $mailbox->id)->first();
                    }
                    $mailbox_user->settings->mute = (bool)$request->mute;
                    $mailbox_user->settings->save();

                    $response['status'] = 'success';
                }
                break;

            default:
                $response['msg'] = 'Unknown action';
                break;
        }

        if ($response['status'] == 'error' && empty($response['msg'])) {
            $response['msg'] = 'Unknown error occurred';
        }

        return \Response::json($response);
    }

    public function oauth(Request $request)
    {
        $mailbox_id = $request->id ?? '';
        $provider = $request->provider ?? '';
        $in_out = $request->in_out ?? 'in';
        
        $state_data = [];
        if (!empty($request->state)) {
            $state_data = json_decode($request->state, true);
            if (!empty($state_data['mailbox_id'])) {
                $mailbox_id = $state_data['mailbox_id'];
            }
            if (!empty($state_data['provider'])) {
                $provider = $state_data['provider'];
            }
            if (!empty($state_data['in_out'])) {
                $in_out = $state_data['in_out'];
            }
        }

        // MS Exchange.
        if (!empty($request->error) && $request->error == 'invalid_request' && !empty($request->error_description)) {
            return htmlspecialchars($request->error_description);
        }

        if (empty($provider)) {
            return 'Invalid oAuth Provider';
        }

        $mailbox = Mailbox::findOrFail($mailbox_id);
        $this->authorize('admin', $mailbox);

        if (empty($mailbox)) {
            return __('Mailbox not found').': '.$mailbox_id;
        }
        if ($in_out == 'in') {
            $username = $mailbox->getInOauthClientId();
            $password = $mailbox->in_password;
        } else {
            $username = $mailbox->getOutOauthClientId();
            $password = $mailbox->out_password;
        }
        if (empty($username)) {
            return 'Enter oAuth Client ID as Username and save mailbox settings';
        }
        if (empty($password)) {
            return 'Enter oAuth Client Secret as Password and save mailbox settings';
        }

        $session_data = [];
        if (\Session::get('mailbox_oauth_'.$provider.'_'.$mailbox_id)) {
            $session_data = \Session::get('mailbox_oauth_'.$provider.'_'.$mailbox_id);
        }

        if (empty($request->code)) {
            // Start.
            $state = [
                'provider' => $provider,
                'mailbox_id' => $mailbox_id,
                'in_out' => $in_out,
                'state' => crc32($username.$password),
            ];
            $url = \MailHelper::oauthGetAuthorizationUrl($provider, [
                'state' => json_encode($state),
                'client_id' => $username,
            ]);
            if ($url) {
                \Session::put('mailbox_oauth_'.$provider.'_'.$mailbox_id, $state);
                //     [
                //     'provider' => $request->provider,
                //     'mailbox_id' => $request->mailbox_id,
                //     'state' => $provider->getState(),
                // ]);
                return redirect()->away($url);
            } else {
                return 'Could not generate authorization URL: check Client ID (Username) and Client Secret (Password)';
            }

        // Check given state against previously stored one to mitigate CSRF attack
        } elseif (empty($request->state) || ($state_data['state'] ?? '') !== ($session_data['state'] ?? '')) {
            
            \Session::forget('mailbox_oauth_'.$provider.'_'.$mailbox_id);
            return 'Invalid oAuth state';

        } else {
            // state is set.
            // Try to get an access token (using the authorization code grant)
            $token_data = \MailHelper::oauthGetAccessToken($provider, [
                'client_id' => $username,
                'client_secret' => $password,
                'code' => $request->code,
            ]);

            if (!empty($token_data['a_token'])) {
                // Set username and password for the oppozite in_out.
                if ($in_out == 'in') {
                    if (empty($mailbox->out_server) 
                        || ($mailbox->isOutServerOauth()
                            && (!$mailbox->out_username || $mailbox->out_username == $username))
                    ) {
                        $mailbox->out_username = $username;
                        $mailbox->out_password = $password;
                    }
                    //$mailbox->out_method = Mailbox::OUT_METHOD_SMTP;
                } else {
                    $mailbox->in_username = $username;
                    $mailbox->in_password = $password;
                }
                $mailbox->setMetaParam('oauth', $token_data, true);
            } elseif (!empty($token_data['error'])) {
                return __('Error occurred').': '.htmlspecialchars($token_data['error']);
            }

            if ($in_out == 'in') {
                $route = 'mailboxes.connection.incoming';
            } else {
                $route = 'mailboxes.connection';
            }
            return redirect()->route($route, ['id' => $mailbox_id]);
        }
    }
}
