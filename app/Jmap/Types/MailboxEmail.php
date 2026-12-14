<?php

namespace App\Jmap\Types;

use App\Incoming\AfterFetch;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\Misc\EditorVars;
use App\Misc\MailboxSettings as Pages;
use App\Misc\MailProviders;
use App\Misc\Markdown;
use App\Option;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A mailbox's Email, a channel like the others (js/app/mailboxemail.js), by the mailbox's ID: its tabs
 * the user may open and whether it sends and receives (canSend, canReceive); Address (email,
 * aliases, aliasesReply), what its emails to customers say (fromName, fromNameCustom, autoBcc,
 * emailHeader, signature, signatureMarkdown) and its automatic messages; Sending (sendingMethod,
 * smtp*, serviceSettings, webhookUrls, sendingOauth, sendTestTo); Fetching (fetchingProtocol,
 * fetching*, imapFolders, validateCertificate, sentFolder, afterFetch, afterFetchFolder,
 * fetchingOauth); and what the user may change (myRights). What the user may not see is null;
 * passwords and secrets come as asterisks, which saved again keep them. Its other methods test
 * sending and fetching, list the server's IMAP folders, make new webhook URLs and disconnect OAuth.
 * /get comes with what the tabs offer (choices()).
 */
class MailboxEmail extends Type
{
    const ADDRESS = ['email', 'aliases', 'aliasesReply', 'fromName', 'fromNameCustom', 'autoBcc', 'emailHeader'];

    const SIGNATURE = ['signature', 'signatureMarkdown'];

    const SENDING = ['sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings'];

    const FETCHING = [
        'fetchingProtocol', 'fetchingServer', 'fetchingPort', 'fetchingUsername', 'fetchingPassword', 'fetchingEncryption', 'imapFolders',
        'validateCertificate', 'sentFolder', 'afterFetch', 'afterFetchFolder',
    ];

    const PROPERTIES = [
        'id', 'tabs', 'canSend', 'canReceive', 'email', 'aliases', 'aliasesReply', 'fromName', 'fromNameCustom', 'autoBcc', 'emailHeader',
        'signature', 'signatureMarkdown', 'automaticMessages', 'sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword',
        'smtpEncryption', 'serviceSettings', 'webhookUrls', 'sendingOauth', 'sendTestTo', 'fetchingProtocol', 'fetchingServer',
        'fetchingPort', 'fetchingUsername', 'fetchingPassword', 'fetchingEncryption', 'imapFolders', 'validateCertificate', 'sentFolder',
        'afterFetch', 'afterFetchFolder', 'fetchingOauth', 'myRights',
    ];

    /**
     * Each tab's properties (the page asks for its tab's).
     */
    const TAB_PROPERTIES = [
        'address'  => ['email', 'aliases', 'aliasesReply', 'fromName', 'fromNameCustom', 'autoBcc', 'emailHeader', 'signature', 'signatureMarkdown', 'automaticMessages'],
        'sending'  => ['email', 'sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings', 'webhookUrls', 'sendingOauth', 'sendTestTo'],
        'fetching' => [
            'email', 'fetchingProtocol', 'fetchingServer', 'fetchingPort', 'fetchingUsername', 'fetchingPassword', 'fetchingEncryption', 'imapFolders',
            'validateCertificate', 'sentFolder', 'afterFetch', 'afterFetchFolder', 'fetchingOauth',
        ],
    ];

    const TABS = ['mailboxes.email' => 'address', 'mailboxes.connection' => 'sending', 'mailboxes.connection.incoming' => 'fetching'];

    const FROM_NAME = [Mailbox::FROM_NAME_MAILBOX => 'mailbox', Mailbox::FROM_NAME_USER => 'user', Mailbox::FROM_NAME_CUSTOM => 'custom'];

    const SMTP_ENCRYPTION = [Mailbox::OUT_ENCRYPTION_NONE => 'none', Mailbox::OUT_ENCRYPTION_SSL => 'ssl', Mailbox::OUT_ENCRYPTION_TLS => 'tls'];

    const FETCHING_ENCRYPTION = [
        Mailbox::IN_ENCRYPTION_NONE => 'none', Mailbox::IN_ENCRYPTION_SSL => 'ssl', Mailbox::IN_ENCRYPTION_TLS => 'tls', Mailbox::IN_ENCRYPTION_STARTTLS => 'starttls',
    ];

    const OAUTH_PROVIDERS = [\MailHelper::OAUTH_PROVIDER_MICROSOFT => 'microsoft', \MailHelper::OAUTH_PROVIDER_GOOGLE => 'google'];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, false);
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (Mailbox::whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $mailbox) {
            if ($this->visible($mailbox)) {
                $objects[$mailbox->id] = $this->object($mailbox, $properties ?? self::PROPERTIES);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16)) + ['choices' => self::choices()];
    }

    /**
     * What the tabs offer: sending services and their regions, OAuth providers, incoming protocols
     * and the signature's variables (its images: EditorImage/upload).
     */
    public static function choices()
    {
        $protocols = [];
        $names = self::protocols();
        foreach (Mailbox::getInProtocolDisplayNames() as $id => $name) {
            $protocols[] = ['id' => $names[$id], 'name' => $name];
        }

        return [
            'sendmailPath'    => (string) ini_get('sendmail_path'),
            'services'        => array_map(fn ($id) => ['id' => $id, 'name' => MailProviders::NAMES[$id], 'webhookKey' => MailProviders::WEBHOOK_SETTINGS[$id] ?? null], array_values(Mailbox::OUT_METHOD_PROVIDERS)),
            'sesRegions'      => MailProviders::SES_REGIONS,
            'mailgunRegions'  => array_map(fn ($id, $name) => ['id' => $id, 'name' => $name], array_keys(MailProviders::MAILGUN_REGIONS), MailProviders::MAILGUN_REGIONS),
            'oauthProviders'  => [['id' => 'microsoft', 'name' => 'Microsoft Exchange'], ['id' => 'google', 'name' => 'Google Workspace']],
            'protocols'       => $protocols,
            'startTls'        => (bool) config('app.new_fetching_library'),
            'editorVars'      => EditorVars::menu(),
        ];
    }

    public function set(array $arguments)
    {
        if (isset($arguments['update']) && (!is_array($arguments['update']) || ($arguments['update'] && array_is_list($arguments['update'])))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $update = $arguments['update'] ?? [];
        if (count($update) > Session::MAX_OBJECTS_IN_SET) {
            throw new MethodError('requestTooLarge', 'At most '.Session::MAX_OBJECTS_IN_SET.' objects.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];
        foreach (array_keys($arguments['create'] ?? []) as $creation_id) {
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s email comes with the mailbox.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'A mailbox\'s email goes with its address.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                $known = array_merge(self::ADDRESS, self::SIGNATURE, self::SENDING, self::FETCHING);
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), $known)) {
                    throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $patch), $known)));
                }
                if (array_intersect_key($patch, array_flip(array_merge(self::ADDRESS, self::SIGNATURE)))) {
                    $this->saveAddress($mailbox, $patch);
                }
                if (array_intersect_key($patch, array_flip(self::SENDING))) {
                    $this->saveSending($mailbox, array_intersect_key($patch, array_flip(self::SENDING)));
                }
                if (array_intersect_key($patch, array_flip(self::FETCHING))) {
                    $this->saveFetching($mailbox, array_intersect_key($patch, array_flip(self::FETCHING)));
                }
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Sends a test email from the mailbox (mailboxId) to an address (to), remembered for the next
     * test: sent, or why not (message) and the mail server's conversation (log).
     */
    public function testSending(array $arguments)
    {
        $mailbox = $this->connected($arguments);
        $to = trim((string) ($arguments['to'] ?? ''));
        if ($to === '') {
            return $this->tested('sent', false, __('Please specify recipient of the test email'));
        }
        Option::set('send_test_to', $to);

        // Its outgoing port open?
        if ($mailbox->out_method == Mailbox::OUT_METHOD_SMTP) {
            $open = false;
            try {
                $open = \Helper::checkPort($mailbox->out_server, $mailbox->out_port);
            } catch (\Exception $e) {
                if ($e->getCode() == \Helper::EXCEPTION_UNSAFE_URL) {
                    return $this->tested('sent', false, $e->getMessage());
                }
            }
            if (!$open) {
                return $this->tested('sent', false, $this->portClosed($mailbox->out_server, $mailbox->out_port));
            }
        }

        $result = ['status' => 'error'];
        try {
            $result = \MailHelper::sendTestMail($to, $mailbox);
        } catch (\Exception $e) {
            $result['msg'] = $e->getMessage();
        }
        if ($result['status'] == 'error') {
            return $this->tested('sent', false, ($result['msg'] ?? '') ?: __('Error occurred sending email. Please check your mail server logs for more details.'), $result['log'] ?? '');
        }

        return $this->tested('sent', true, '', $result['log'] ?? '');
    }

    /**
     * Connects to the mailbox's mail server (mailboxId) as fetching does: connected, or why not
     * (message) and what happened (log). Modules test their own ways (mailbox.fetch_test).
     */
    public function testFetching(array $arguments)
    {
        $mailbox = $this->connected($arguments);
        $response = \Eventy::filter('mailbox.fetch_test', ['status' => 'error', 'msg' => ''], $mailbox);
        if (($response['tested'] ?? false) === true) {
            // How it went, never a silent success.
            $ok = ($response['status'] ?? '') == 'success';
            $message = $ok ? ($response['msg_success'] ?? '') : (($response['msg'] ?? '') ?: __('Error occurred connecting to the server'));

            return $this->tested('connected', $ok, (string) $message, $response['log'] ?? '');
        }
        if ($response['msg']) {
            return $this->tested('connected', false, $response['msg']);
        }

        $open = false;
        try {
            $open = \Helper::checkPort($mailbox->in_server, $mailbox->in_port);
        } catch (\Exception $e) {
            if ($e->getCode() == \Helper::EXCEPTION_UNSAFE_URL) {
                return $this->tested('connected', false, $e->getMessage());
            }
        }
        if (!$open) {
            return $this->tested('connected', false, $this->portClosed($mailbox->in_server, $mailbox->in_port));
        }

        $result = \MailHelper::fetchTest($mailbox);
        if ($result['result'] != 'success') {
            return $this->tested('connected', false, ($result['msg'] ?? '') ?: __('Error occurred connecting to the server'), $result['log'] ?? '');
        }

        return $this->tested('connected', true, '', $result['log'] ?? '');
    }

    /**
     * The folders on the mailbox's mail server (mailboxId), for its IMAP Folders: connected and its
     * folders, or why there are none (message).
     */
    public function imapFolders(array $arguments)
    {
        $mailbox = $this->connected($arguments);
        $folders = [];
        try {
            $client = \MailHelper::getMailboxClient($mailbox);
            $client->connect();
            $folders = array_values(array_unique($this->folderNames($client->getFolders())));
        } catch (\Exception $e) {
            return ['accountId' => Session::ACCOUNT_ID, 'connected' => false, 'folders' => [], 'message' => $e->getMessage()];
        }

        return ['accountId' => Session::ACCOUNT_ID, 'connected' => true, 'folders' => $folders, 'message' => $folders ? '' : __('Connected, but no IMAP folders found')];
    }

    /**
     * A new secret in the mailbox's webhook URLs (mailboxId): the sending services' webhooks need
     * the new ones (webhookUrls).
     */
    public function newWebhookUrls(array $arguments)
    {
        $mailbox = $this->connected($arguments);
        $mailbox->regenerateOutWebhookToken();
        $mailbox->save();

        return ['accountId' => Session::ACCOUNT_ID, 'webhookUrls' => $this->webhookUrls($mailbox)];
    }

    /**
     * Disconnects the mailbox's OAuth (mailboxId) on its Sending or Fetching tab (from): signing out
     * of Microsoft happens there (logoutUrl, back to the tab after), Google's needs nothing.
     */
    public function disconnect(array $arguments)
    {
        $mailbox = $this->connected($arguments);
        $from = $arguments['from'] ?? null;
        if (!in_array($from, ['sending', 'fetching'], true)) {
            throw new MethodError('invalidArguments', 'from is sending or fetching.');
        }
        $provider = $mailbox->oauthGetParam('provider');
        $mailbox->removeMetaParam('oauth', true);
        $back = route($from == 'sending' ? 'mailboxes.connection' : 'mailboxes.connection.incoming', ['id' => $mailbox->getSlug()]);

        return [
            'accountId' => Session::ACCOUNT_ID,
            'logoutUrl' => $provider == \MailHelper::OAUTH_PROVIDER_MICROSOFT
                ? 'https://login.microsoftonline.com/common/oauth2/v2.0/logout?post_logout_redirect_uri='.urlencode($back) : null,
        ];
    }

    /**
     * Whether the user opens the mailbox's Email: its Address tab (sending and fetching are
     * admins').
     */
    protected function visible(Mailbox $mailbox)
    {
        return (bool) Pages::emailTabs($mailbox, $this->user);
    }

    /**
     * The mailbox a test or connection method is for (mailboxId): admins'.
     */
    protected function connected(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->user->can('admin', $mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }

        return $mailbox;
    }

    protected function tested($name, $ok, $message, $log = '')
    {
        return ['accountId' => Session::ACCOUNT_ID, $name => $ok, 'message' => $message, 'log' => (string) $log];
    }

    protected function portClosed($host, $port)
    {
        return __(':host is not available on :port port. Make sure that :host address is correct and that outgoing port :port on YOUR server is open.', ['host' => $host, 'port' => $port]);
    }

    /**
     * Folders' full names, their children's too.
     */
    protected function folderNames($folders, $child = false)
    {
        $names = [];
        foreach ($folders as $folder) {
            if (!empty($folder->name) && !$child) {
                $names[] = $folder->name;
            }
            if (!empty($folder->children)) {
                $names = array_merge($names, $this->folderNames($folder->children, true));
            }
            if (!empty($folder->full_name)) {
                $names[] = $folder->full_name;
            }
        }

        return $names;
    }

    /**
     * Incoming protocols by their names (a module's without one by its number), the mail server's
     * delivery too.
     */
    public static function protocols()
    {
        $names = Mailbox::getInProtocols();
        $protocols = [];
        foreach (array_keys(Mailbox::getInProtocolDisplayNames()) as $id) {
            $protocols[$id] = $id == Mailbox::IN_PROTOCOL_MAIL_SERVER ? 'mailServer' : (is_string($names[$id] ?? null) ? $names[$id] : (string) $id);
        }

        return $protocols;
    }

    protected function webhookUrls(Mailbox $mailbox)
    {
        $urls = [];
        foreach (Mailbox::OUT_METHOD_PROVIDERS as $provider) {
            $urls[$provider] = $mailbox->getOutWebhookUrl($provider);
        }

        return $urls;
    }

    /**
     * The sending methods by their names: PHP's mail(), sendmail, SMTP, then the sending services'.
     */
    protected static function methods()
    {
        return [Mailbox::OUT_METHOD_PHP_MAIL => 'phpMail', Mailbox::OUT_METHOD_SENDMAIL => 'sendmail', Mailbox::OUT_METHOD_SMTP => 'smtp'] + Mailbox::OUT_METHOD_PROVIDERS;
    }

    /**
     * Its OAuth on a tab ('in' or 'out'): the provider it's connected with there, and the
     * addresses that connect it when it may be (the client ID and secret as username and
     * password, nothing connected yet).
     */
    protected function oauth(Mailbox $mailbox, $in_out)
    {
        $enabled = $in_out == 'in' ? $mailbox->inOauthEnabled() : $mailbox->outOauthEnabled();
        $username = $in_out == 'in' ? $mailbox->in_username : $mailbox->out_username;
        $password = $in_out == 'in' ? $mailbox->in_password : $mailbox->out_password;
        $connectable = !$mailbox->oauthEnabled() && $username && $password && ($in_out == 'in' ? $mailbox->isInUsernameOauth() : $mailbox->isOutUsernameOauth());
        $urls = [];
        foreach (self::OAUTH_PROVIDERS as $code => $name) {
            $urls[$name] = route('mailboxes.oauth', ['id' => $mailbox->id, 'provider' => $code, 'in_out' => $in_out]);
        }

        return [
            'provider'    => $enabled ? (self::OAUTH_PROVIDERS[$mailbox->oauthGetParam('provider')] ?? null) : null,
            'connectUrls' => $connectable ? $urls : null,
        ];
    }

    /**
     * The mailbox's Email, only the properties asked for.
     */
    protected function object(Mailbox $mailbox, array $properties)
    {
        $settings = $this->user->can('updateSettings', $mailbox);
        $signature = $this->user->can('updateEmailSignature', $mailbox);
        $connection = $this->user->can('admin', $mailbox);
        $markdown = Markdown::isMarkdown($mailbox->signature_markdown, $mailbox->signature);
        $out_encryption = $mailbox->out_encryption;
        // TLS until its settings are first saved.
        if ($out_encryption == Mailbox::OUT_ENCRYPTION_NONE && !$mailbox->outSettingsSaved()) {
            $out_encryption = Mailbox::OUT_ENCRYPTION_TLS;
        }
        $in_encryption = $mailbox->in_encryption;
        if ($in_encryption == Mailbox::IN_ENCRYPTION_NONE && !$mailbox->inSettingsSaved()) {
            $in_encryption = Mailbox::IN_ENCRYPTION_TLS;
        }
        $if = fn ($allowed, $value) => fn () => $allowed ? $value() : null;
        $values = [
            'id'                  => fn () => (string) $mailbox->id,
            'tabs'                => fn () => $this->tabs($mailbox),
            'canSend'             => fn () => $mailbox->isOutActive(),
            'canReceive'          => fn () => $mailbox->isInActive(),
            'email'               => fn () => $mailbox->hasEmail() ? $mailbox->email : null,
            'aliases'             => $if($settings, fn () => (string) $mailbox->aliases),
            'aliasesReply'        => $if($settings, fn () => (bool) $mailbox->aliases_reply),
            'fromName'            => $if($settings, fn () => self::FROM_NAME[(int) $mailbox->from_name] ?? 'mailbox'),
            'fromNameCustom'      => $if($settings, fn () => (string) $mailbox->from_name_custom),
            'autoBcc'             => $if($settings, fn () => (string) $mailbox->auto_bcc),
            'emailHeader'         => $if($settings, fn () => (string) $mailbox->before_reply),
            'signature'           => $if($signature, fn () => (string) $mailbox->signature),
            'signatureMarkdown'   => $if($signature, fn () => $markdown ? (string) $mailbox->signature_markdown : null),
            'automaticMessages'   => $if($mailbox->hasEmail() && $this->user->can('updateAutoReply', $mailbox), fn () => Pages::automaticMessages($mailbox, 'email')),
            'sendingMethod'       => $if($connection, fn () => self::methods()[(int) $mailbox->out_method] ?? 'phpMail'),
            'smtpServer'          => $if($connection, fn () => (string) $mailbox->out_server),
            'smtpPort'            => $if($connection, fn () => $mailbox->out_port ? (int) $mailbox->out_port : null),
            'smtpUsername'        => $if($connection, fn () => (string) $mailbox->out_username),
            'smtpPassword'        => $if($connection, fn () => (string) $mailbox->outPasswordSafe()),
            'smtpEncryption'      => $if($connection, fn () => self::SMTP_ENCRYPTION[(int) $out_encryption] ?? 'tls'),
            'serviceSettings'     => $if($connection, fn () => $this->serviceSettings($mailbox)),
            'webhookUrls'         => $if($connection, fn () => $this->webhookUrls($mailbox)),
            'sendingOauth'        => $if($connection, fn () => $this->oauth($mailbox, 'out')),
            'sendTestTo'          => $if($connection, fn () => (string) Option::get('send_test_to', $mailbox->email)),
            'fetchingProtocol'    => $if($connection, fn () => self::protocols()[(int) $mailbox->in_protocol] ?? 'imap'),
            'fetchingServer'      => $if($connection, fn () => (string) $mailbox->in_server),
            'fetchingPort'        => $if($connection, fn () => $mailbox->in_port ? (int) $mailbox->in_port : null),
            'fetchingUsername'    => $if($connection, fn () => (string) $mailbox->in_username),
            'fetchingPassword'    => $if($connection, fn () => (string) $mailbox->inPasswordSafe()),
            'fetchingEncryption'  => $if($connection, fn () => self::FETCHING_ENCRYPTION[(int) $in_encryption] ?? 'tls'),
            'imapFolders'         => $if($connection, fn () => array_values($mailbox->getInImapFolders())),
            'validateCertificate' => $if($connection, fn () => (bool) $mailbox->in_validate_cert),
            'sentFolder'          => $if($connection, fn () => (string) $mailbox->imap_sent_folder),
            'afterFetch'          => $if($connection, fn () => AfterFetch::settings($mailbox)['action']),
            'afterFetchFolder'    => $if($connection, fn () => (string) AfterFetch::settings($mailbox)['folder']),
            'fetchingOauth'       => $if($connection, fn () => $this->oauth($mailbox, 'in')),
            'myRights'            => fn () => [
                'mayChangeAddress'    => $this->user->isAdmin(),
                'mayChangeSettings'   => $settings,
                'mayChangeSignature'  => $signature,
                'mayChangeConnection' => $connection,
            ],
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * The tabs the user opens, the ones that need setting up saying so.
     */
    protected function tabs(Mailbox $mailbox)
    {
        $attention = ['sending' => !$mailbox->isOutActive(), 'fetching' => !$mailbox->isInActive()];
        $tabs = [];
        foreach (Pages::emailTabs($mailbox, $this->user) as $route => $label) {
            $id = self::TABS[$route];
            $tabs[] = ['id' => $id, 'label' => $label, 'url' => route($route, ['id' => $mailbox->getSlug()]), 'needsAttention' => $attention[$id] ?? false];
        }

        return $tabs;
    }

    /**
     * The sending services' settings (App\Misc\MailProviders), secrets as asterisks.
     */
    protected function serviceSettings(Mailbox $mailbox)
    {
        $stored = MailProviders::mailboxSettings($mailbox);
        $settings = [];
        foreach ($this->serviceNames() as $name) {
            $value = (string) ($stored[$name] ?? '');
            $settings[$name] = in_array($name, MailProviders::secretNames()) ? \Helper::safePassword($value) : $value;
        }
        $settings['ses_region'] = $settings['ses_region'] ?: 'us-east-1';
        $settings['mailgun_region'] = $settings['mailgun_region'] ?: 'us';

        return $settings;
    }

    protected function serviceNames()
    {
        return array_merge(array_merge(...array_map('array_keys', array_values(MailProviders::SETTINGS))), array_values(MailProviders::WEBHOOK_SETTINGS));
    }

    /**
     * Its address, what its emails to customers say, and its signature (in Markdown, else rich text).
     */
    protected function saveAddress(Mailbox $mailbox, array $patch)
    {
        $address = array_intersect_key($patch, array_flip(self::ADDRESS));
        $signature = array_intersect_key($patch, array_flip(self::SIGNATURE));
        if (($address && !$this->user->can('updateSettings', $mailbox)) || ($signature && !$this->user->can('updateEmailSignature', $mailbox))
            || (array_key_exists('email', $address) && !$this->user->isAdmin())
        ) {
            throw new SetError('forbidden');
        }
        $validator = Validator::make($patch, [
            // Optional: without it, the mailbox doesn't do email (Mailbox::hasEmail()).
            'email'             => 'sometimes|nullable|string|email|max:128|unique:mailboxes,email,'.$mailbox->id,
            'aliases'           => 'sometimes|nullable|string',
            'aliasesReply'      => 'sometimes|boolean:strict',
            'fromName'          => ['sometimes', 'required', Rule::in(self::FROM_NAME)],
            'fromNameCustom'    => 'sometimes|nullable|string|max:128',
            'autoBcc'           => 'sometimes|nullable|string|max:255',
            'emailHeader'       => 'sometimes|nullable|string|max:255',
            'signature'         => 'sometimes|nullable|string',
            'signatureMarkdown' => 'sometimes|nullable|string',
        ], [], [
            'email' => __('Email Address'), 'aliases' => __('Aliases'), 'fromName' => __('From Name'), 'fromNameCustom' => __('Custom From Name'),
            'autoBcc' => __('Auto Bcc'), 'emailHeader' => __('Email Header'), 'signature' => __('Email Signature'), 'signatureMarkdown' => __('Email Signature'),
        ]);
        $validator->after(function ($validator) use ($patch) {
            if (!empty($patch['email']) && is_string($patch['email']) && Mailbox::userEmailExists($patch['email'])) {
                $validator->errors()->add('email', __('There is a user with such email. Users and mailboxes can not have the same email addresses.'));
            }
        });
        if ($validator->fails()) {
            throw $this->invalid($validator->errors()->toArray());
        }

        $columns = ['email' => 'email', 'aliases' => 'aliases', 'aliasesReply' => 'aliases_reply', 'fromNameCustom' => 'from_name_custom', 'autoBcc' => 'auto_bcc', 'emailHeader' => 'before_reply'];
        foreach ($columns as $property => $column) {
            if (array_key_exists($property, $patch)) {
                $mailbox->$column = is_bool($patch[$property]) ? $patch[$property] : (string) $patch[$property];
            }
        }
        if (array_key_exists('fromName', $patch)) {
            $mailbox->from_name = array_search($patch['fromName'], self::FROM_NAME);
        }
        if (array_key_exists('signatureMarkdown', $patch) && $patch['signatureMarkdown'] !== null) {
            [$mailbox->signature, $mailbox->signature_markdown] = Markdown::fromInput(['signature_markdown' => $patch['signatureMarkdown']], 'signature');
        } elseif (array_key_exists('signature', $patch)) {
            [$mailbox->signature, $mailbox->signature_markdown] = [(string) $patch['signature'], null];
        }
        // Purified: it goes to customers by email.
        $mailbox->signature = Mailbox::sanitizeSignature($mailbox->signature);
        $mailbox->save();
    }

    /**
     * How it sends: the method, SMTP's settings (required for SMTP) and the sending services'
     * (the chosen one's required). Workers restart when it changes, or they'd keep the old
     * settings.
     */
    protected function saveSending(Mailbox $mailbox, array $patch)
    {
        if (!$this->user->can('admin', $mailbox)) {
            throw new SetError('forbidden');
        }
        $methods = self::methods();
        $validator = Validator::make($patch, [
            'sendingMethod'   => ['sometimes', 'required', Rule::in($methods)],
            'smtpServer'      => 'sometimes|nullable|string|max:255',
            'smtpPort'        => 'sometimes|nullable|integer|min:1|max:65535',
            'smtpUsername'    => 'sometimes|nullable|string|max:255',
            'smtpPassword'    => 'sometimes|nullable|string|max:255',
            'smtpEncryption'  => ['sometimes', 'required', Rule::in(self::SMTP_ENCRYPTION)],
            'serviceSettings' => 'sometimes|array',
        ], [], $this->sendingNames());
        if ($validator->fails()) {
            throw $this->invalid($validator->errors()->toArray());
        }

        // As it would be: what's checked is the whole, what changed and what didn't.
        $method = array_key_exists('sendingMethod', $patch) ? array_search($patch['sendingMethod'], $methods) : (int) $mailbox->out_method;
        $smtp = [
            'smtpServer'     => array_key_exists('smtpServer', $patch) ? trim((string) $patch['smtpServer']) : (string) $mailbox->out_server,
            'smtpPort'       => array_key_exists('smtpPort', $patch) ? $patch['smtpPort'] : $mailbox->out_port,
            'smtpEncryption' => $patch['smtpEncryption'] ?? (self::SMTP_ENCRYPTION[(int) $mailbox->out_encryption] ?? null),
        ];
        if ($method == Mailbox::OUT_METHOD_SMTP) {
            $validator = Validator::make($smtp, [
                'smtpServer'     => 'required|string|max:255|safehost',
                'smtpPort'       => 'required|integer',
                'smtpEncryption' => 'required',
            ], [], $this->sendingNames());
            if ($validator->fails()) {
                throw $this->invalid($validator->errors()->toArray());
            }
        }
        $services = null;
        if (array_key_exists('serviceSettings', $patch)) {
            $services = array_intersect_key(array_map(fn ($value) => is_scalar($value) ? (string) $value : '', $patch['serviceSettings']), array_flip($this->serviceNames()));
        }
        $provider = Mailbox::OUT_METHOD_PROVIDERS[$method] ?? null;
        if ($provider) {
            $merged = array_merge(MailProviders::mailboxSettings($mailbox), $services ?? []);
            foreach (MailProviders::secretNames() as $name) {
                if (\Helper::isSafePassword($services[$name] ?? '')) {
                    $merged[$name] = MailProviders::mailboxSettings($mailbox)[$name] ?? '';
                }
            }
            $merged['ses_region'] = ($merged['ses_region'] ?? '') ?: 'us-east-1';
            $merged['mailgun_region'] = ($merged['mailgun_region'] ?? '') ?: 'us';
            $validator = Validator::make($merged, MailProviders::rules($provider, ''), [], $this->serviceLabels());
            if ($validator->fails()) {
                $messages = [];
                foreach ($validator->errors()->toArray() as $name => $errors) {
                    $messages['serviceSettings/'.$name] = $errors[0];
                }
                throw new SetError('invalidProperties', '', ['serviceSettings'], $messages);
            }
        }

        if ($services !== null) {
            MailProviders::saveMailboxSettings($mailbox, $services);
        }
        $mailbox->out_method = $method;
        if (array_key_exists('smtpServer', $patch)) {
            $mailbox->out_server = $smtp['smtpServer'];
        }
        if (array_key_exists('smtpPort', $patch)) {
            $mailbox->out_port = $patch['smtpPort'];
        }
        if (array_key_exists('smtpUsername', $patch)) {
            $mailbox->out_username = (string) $patch['smtpUsername'];
        }
        // Asterisks: as it is.
        if (array_key_exists('smtpPassword', $patch) && !preg_match('/^\*+$/', (string) $patch['smtpPassword'])) {
            $mailbox->out_password = (string) $patch['smtpPassword'];
        }
        if (array_key_exists('smtpEncryption', $patch)) {
            $mailbox->out_encryption = array_search($patch['smtpEncryption'], self::SMTP_ENCRYPTION);
        }
        $changed = $mailbox->isDirty();
        $mailbox->save();
        if ($changed) {
            \Helper::queueWorkerRestart();
        }
    }

    /**
     * How it receives: fetched (the server's settings required), or delivered by the mail server.
     */
    protected function saveFetching(Mailbox $mailbox, array $patch)
    {
        if (!$this->user->can('admin', $mailbox)) {
            throw new SetError('forbidden');
        }
        $protocols = self::protocols();
        $names = [
            'fetchingProtocol' => __('Protocol'), 'fetchingServer' => __('Server'), 'fetchingPort' => __('Port'), 'fetchingUsername' => __('Username'),
            'fetchingPassword' => __('Password'), 'fetchingEncryption' => __('Encryption'), 'imapFolders' => __('IMAP Folders'),
            'sentFolder' => __('IMAP Folder To Save Outgoing Replies'), 'afterFetch' => __('After Fetching'), 'afterFetchFolder' => __('IMAP Folder'),
        ];
        $validator = Validator::make($patch, [
            'fetchingProtocol'    => ['sometimes', 'required', Rule::in($protocols)],
            'fetchingServer'      => 'sometimes|nullable|string|max:255',
            'fetchingPort'        => 'sometimes|nullable|integer|min:1|max:65535',
            'fetchingUsername'    => 'sometimes|nullable|string|max:100',
            'fetchingPassword'    => 'sometimes|nullable|string|max:255',
            'fetchingEncryption'  => ['sometimes', 'required', Rule::in(self::FETCHING_ENCRYPTION)],
            'imapFolders'         => 'sometimes|array|list',
            'imapFolders.*'       => 'string|max:255',
            'validateCertificate' => 'sometimes|boolean:strict',
            'sentFolder'          => 'sometimes|nullable|string|max:50',
            'afterFetch'          => ['sometimes', 'required', Rule::in([AfterFetch::LEAVE, AfterFetch::MOVE, AfterFetch::REMOVE])],
            'afterFetchFolder'    => 'sometimes|nullable|string|max:255',
        ], [], $names);
        if ($validator->fails()) {
            throw $this->invalid($validator->errors()->toArray(), fn ($field) => explode('.', $field)[0]);
        }

        // As it would be.
        $protocol = array_key_exists('fetchingProtocol', $patch) ? array_search($patch['fetchingProtocol'], $protocols) : (int) $mailbox->in_protocol;
        $folders = array_key_exists('imapFolders', $patch)
            ? array_values(array_unique(array_filter(array_map('trim', $patch['imapFolders']), 'strlen'))) : json_decode((string) $mailbox->in_imap_folders, true);
        $after = AfterFetch::settings($mailbox);
        $after_action = $patch['afterFetch'] ?? $after['action'];
        $after_folder = trim((string) (array_key_exists('afterFetchFolder', $patch) ? $patch['afterFetchFolder'] : $after['folder']));
        $password = array_key_exists('fetchingPassword', $patch) && !preg_match('/^\*+$/', (string) $patch['fetchingPassword'])
            ? (string) $patch['fetchingPassword'] : (string) $mailbox->in_password;
        $whole = [
            'fetchingServer'   => array_key_exists('fetchingServer', $patch) ? trim((string) $patch['fetchingServer']) : (string) $mailbox->in_server,
            'fetchingPort'     => array_key_exists('fetchingPort', $patch) ? $patch['fetchingPort'] : $mailbox->in_port,
            'fetchingUsername' => array_key_exists('fetchingUsername', $patch) ? (string) $patch['fetchingUsername'] : (string) $mailbox->in_username,
            'fetchingPassword' => $password,
        ];
        // Delivered by the mail server: no server to fetch from.
        $validator = Validator::make($whole, $protocol == Mailbox::IN_PROTOCOL_MAIL_SERVER ? [] : [
            'fetchingServer'   => 'required|string|max:255|safehost',
            'fetchingPort'     => 'required|integer',
            'fetchingUsername' => 'required|string|max:100',
            'fetchingPassword' => 'required|string|max:255',
        ], [], $names);
        // Moving fetched emails into a folder that is fetched would fetch them again.
        $validator->after(function ($validator) use ($after_action, $after_folder, $folders) {
            if ($after_action == AfterFetch::MOVE) {
                if ($after_folder === '') {
                    $validator->errors()->add('afterFetchFolder', __('Enter the IMAP folder to move fetched emails to.'));
                } elseif (in_array($after_folder, $folders ?: ['INBOX'])) {
                    $validator->errors()->add('afterFetchFolder', __('Choose a folder that is not fetched.'));
                }
            }
        });
        if ($validator->fails()) {
            throw $this->invalid($validator->errors()->toArray());
        }

        AfterFetch::save($mailbox, $after_action, $after_folder);
        $mailbox->in_protocol = $protocol;
        if (array_key_exists('fetchingServer', $patch)) {
            $mailbox->in_server = $whole['fetchingServer'];
        }
        if (array_key_exists('fetchingPort', $patch)) {
            $mailbox->in_port = $patch['fetchingPort'];
        }
        if (array_key_exists('fetchingUsername', $patch)) {
            $mailbox->in_username = $whole['fetchingUsername'];
        }
        if (array_key_exists('fetchingPassword', $patch) && !preg_match('/^\*+$/', (string) $patch['fetchingPassword'])) {
            $mailbox->in_password = $password;
        }
        if (array_key_exists('fetchingEncryption', $patch)) {
            $mailbox->in_encryption = array_search($patch['fetchingEncryption'], self::FETCHING_ENCRYPTION);
        }
        if (array_key_exists('imapFolders', $patch)) {
            $mailbox->setInImapFolders($folders);
        }
        if (array_key_exists('validateCertificate', $patch)) {
            $mailbox->in_validate_cert = $patch['validateCertificate'];
        }
        if (array_key_exists('sentFolder', $patch)) {
            $mailbox->imap_sent_folder = trim((string) $patch['sentFolder']);
        }
        $mailbox->save();
    }

    protected function sendingNames()
    {
        return [
            'sendingMethod' => __('Method'), 'smtpServer' => __('SMTP Server'), 'smtpPort' => __('Port'), 'smtpUsername' => __('Username'),
            'smtpPassword' => __('Password'), 'smtpEncryption' => __('Encryption'),
        ];
    }

    protected function serviceLabels()
    {
        return [
            'ses_key' => __('Access Key ID'), 'ses_secret' => __('Secret Access Key'), 'ses_region' => __('Region'), 'mailgun_domain' => __('Domain'),
            'mailgun_secret' => __('API Key'), 'mailgun_region' => __('Region'), 'postmark_token' => __('Server Token'), 'postmark_stream' => __('Message Stream'),
            'resend_key' => __('API Key'),
        ];
    }

    /**
     * A refusal with why, by property, in the user's language.
     */
    protected function invalid(array $errors, ?callable $property = null)
    {
        $messages = [];
        foreach ($errors as $field => $field_errors) {
            $messages[$property ? $property($field) : $field] ??= $field_errors[0];
        }

        return new SetError('invalidProperties', '', array_keys($messages), $messages);
    }
}
