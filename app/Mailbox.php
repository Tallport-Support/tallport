<?php

namespace App;

use App\Email;
use App\Thread;
use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Watson\Rememberable\Rememberable;

class Mailbox extends Model
{
    use Rememberable;
    // This is obligatory.
    public $rememberCacheDriver = 'array';

    /**
     * State.
     */
    const STATE_ACTIVE = 1;
    const STATE_ARCHIVED = 2;

    /**
     * From Name: name that will appear in the From field when a customer views your email.
     */
    const FROM_NAME_MAILBOX = 1;
    const FROM_NAME_USER = 2;
    const FROM_NAME_CUSTOM = 3;

    /**
     * Default Assignee.
     */
    const TICKET_ASSIGNEE_ANYONE = 1;
    const TICKET_ASSIGNEE_REPLYING_UNASSIGNED = 2;
    const TICKET_ASSIGNEE_REPLYING = 3;
    const TICKET_ASSIGNEE_KEEP_CURRENT = 0;

    /**
     * Outgoing method. Must be listed in getMailDriverName.
     */
    const OUT_METHOD_PHP_MAIL = 1;
    const OUT_METHOD_SENDMAIL = 2;
    const OUT_METHOD_SMTP = 3;
    // Sending services' APIs (App\Misc\MailProviders).
    const OUT_METHOD_SES = 4;
    const OUT_METHOD_MAILGUN = 5;
    const OUT_METHOD_POSTMARK = 6;
    const OUT_METHOD_RESEND = 7;

    /**
     * Outgoing methods that are a sending service's API: method => provider.
     */
    const OUT_METHOD_PROVIDERS = [
        self::OUT_METHOD_SES      => \App\Misc\MailProviders::SES,
        self::OUT_METHOD_MAILGUN  => \App\Misc\MailProviders::MAILGUN,
        self::OUT_METHOD_POSTMARK => \App\Misc\MailProviders::POSTMARK,
        self::OUT_METHOD_RESEND   => \App\Misc\MailProviders::RESEND,
    ];

    /**
     * Outgoing encryption.
     */
    const OUT_ENCRYPTION_NONE = 1;
    const OUT_ENCRYPTION_SSL = 2;
    const OUT_ENCRYPTION_TLS = 3;
    // StartTLS is already included in TLS:
    // allow_self_signed = true
    // verify_peer = false

    public static $out_encryptions = [
        self::OUT_ENCRYPTION_NONE => '',
        self::OUT_ENCRYPTION_SSL  => 'ssl',
        self::OUT_ENCRYPTION_TLS  => 'tls',
    ];

    /**
     * Incoming protocol.
     */
    const IN_PROTOCOL_IMAP = 1;
    const IN_PROTOCOL_POP3 = 2;

    /**
     * Not fetched: the mail server delivers the mailbox's email (tallport:receive).
     * Not one of $in_protocols, which are fetched.
     */
    const IN_PROTOCOL_MAIL_SERVER = 10;

    public static $in_protocols = [
        self::IN_PROTOCOL_IMAP => 'imap',
        self::IN_PROTOCOL_POP3 => 'pop3',
    ];

    /**
     * Incoming encryption.
     */
    const IN_ENCRYPTION_NONE = 1;
    const IN_ENCRYPTION_SSL = 2;
    const IN_ENCRYPTION_TLS = 3;
    // For Webklex/laravel-imap this option is the same as 'none'.
    // For Webklex/php-imap it works:
    // https://github.com/Webklex/php-imap/pull/180
    const IN_ENCRYPTION_STARTTLS = 4;

    public static $in_encryptions = [
        self::IN_ENCRYPTION_NONE => '',
        self::IN_ENCRYPTION_SSL  => 'ssl',
        self::IN_ENCRYPTION_TLS  => 'tls',
        self::IN_ENCRYPTION_STARTTLS  => 'starttls',
    ];

    /**
     * Access permissions.
     */
    const ACCESS_PERM_EDIT         = 'edit';
    const ACCESS_PERM_PERMISSIONS  = 'perm';
    const ACCESS_PERM_AUTO_REPLIES = 'auto';
    const ACCESS_PERM_SIGNATURE    = 'sig';
    const ACCESS_PERM_ASSIGNED     = 'asg';

    public static $access_permissions = [
        self::ACCESS_PERM_EDIT,
        self::ACCESS_PERM_PERMISSIONS,
        self::ACCESS_PERM_AUTO_REPLIES,
        self::ACCESS_PERM_SIGNATURE,
    ];

    public static $access_routes = [
        self::ACCESS_PERM_EDIT => 'mailboxes.update',
        self::ACCESS_PERM_PERMISSIONS => 'mailboxes.permissions',
        self::ACCESS_PERM_AUTO_REPLIES => 'mailboxes.auto_reply',
        self::ACCESS_PERM_SIGNATURE => 'mailboxes.email',
    ];

    /**
     * Default signature set when mailbox created.
     */
    /**
     * A new mailbox's signature, in Markdown, and as HTML (App\Misc\Markdown).
     */
    const DEFAULT_SIGNATURE_MARKDOWN = "--\n{%mailbox.name%}";
    const DEFAULT_SIGNATURE = "<p>--<br />\n{%mailbox.name%}</p>";

    /**
     * Its image (savePhoto()): in this folder of the local disk, square, large enough for chat
     * apps' profiles.
     */
    const PHOTO_DIRECTORY = 'mailboxes';
    const PHOTO_SIZE = 256;

    /**
     * Undo Send's choices, in seconds (undoSeconds()); 0: sent at once.
     */
    const UNDO_CHOICES = [0, 5, 10, 15, 30];

    /**
     * Default values.
     */
    protected $attributes = [
        'signature'          => self::DEFAULT_SIGNATURE,
        'signature_markdown' => self::DEFAULT_SIGNATURE_MARKDOWN,
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    /**
     * Attributes fillable using fill() method.
     *
     * @var [type]
     */
    protected $fillable = ['name', 'email', 'aliases', 'aliases_reply', 'auto_bcc', 'from_name', 'from_name_custom', 'ticket_assignee', 'before_reply', 'signature', 'out_method', 'out_server', 'out_username', 'out_password', 'out_port', 'out_encryption', 'in_server', 'in_port', 'in_username', 'in_password', 'in_protocol', 'in_encryption', 'in_validate_cert', 'auto_reply_enabled', 'auto_reply_subject', 'auto_reply_message', 'imap_sent_folder', 'accent'];

    protected static function boot()
    {
        parent::boot();

        // self::created(function (Mailbox $model) {
        //     $model->slug = strtolower(substr(md5(Hash::make($model->id)), 0, 16));
        // });
    }

    /**
     * Automatically encrypt password on save.
     */
    public function setInPasswordAttribute($value)
    {
        if ($value != '') {
            $this->attributes['in_password'] = encrypt($value);
        } else {
            $this->attributes['in_password'] = '';
        }
    }

    /**
     * Automatically decrypt password on read.
     */
    public function getInPasswordAttribute($value)
    {
        if (!$value) {
            return '';
        }

        try {
            return decrypt($value);
        } catch (\Exception $e) {
            // do nothing if decrypt wasn't succefull
            return '';
        }
    }

    /**
     * Automatically encrypt password on save.
     */
    public function setOutPasswordAttribute($value)
    {
        if ($value != '') {
            $this->attributes['out_password'] = encrypt($value);
        } else {
            $this->attributes['out_password'] = '';
        }
    }
    
    /**
     * Automatically decrypt password on read.
     */
    public function getOutPasswordAttribute($value)
    {
        if (!$value) {
            return '';
        }

        try {
            return decrypt($value);
        } catch (\Exception $e) {
            // do nothing if decrypt wasn't succefull
            return '';
        }
    }

    /**
     * Get mailbox state: stored in meta for now.
     */
    public function getStateAttribute()
    {
        return $this->getMeta('st', self::STATE_ACTIVE);
    }

    public function setStateAttribute($value)
    {
        $value = (int)$value;
        if (!in_array($value, [self::STATE_ACTIVE, self::STATE_ARCHIVED])) {
            $value = self::STATE_ACTIVE;
        }
        $this->setMeta('st', $value);
    }

    /**
     * Get users having access to the mailbox.
     */
    public function users()
    {
        return $this->belongsToMany('App\User');
    }

    public function usersWithSettings()
    {
        return $this->belongsToMany('App\User')->as('settings')
            ->withPivot('hide')
            ->withPivot('mute')
            ->withPivot('access');
    }

    /**
     * Get users having access to the mailbox.
     */
    public function users_cached()
    {
        return $this->users()->rememberForever();
    }

    /**
     * Get mailbox conversations.
     */
    public function conversations()
    {
        return $this->hasMany('App\Conversation');
    }

    /**
     * Get mailbox folders.
     */
    public function folders()
    {
        return $this->hasMany('App\Folder');
    }

    /**
     * Create personal folders for users.
     *
     * @param mixed $users
     */
    public function syncPersonalFolders($users = null)
    {
        if (!empty($users) && is_array($users)) {
            $user_ids = $users;
        } else {
            $user_ids = $this->users()->pluck('users.id')->toArray();
        }

        // Add admins
        $admin_user_ids = User::where('role', User::ROLE_ADMIN)->pluck('id')->toArray();
        $user_ids = array_merge($user_ids, $admin_user_ids);

        self::createUsersFolders($user_ids, $this->id, Folder::$personal_types);
    }

    /**
     * Created folders of specific type for passed users.
     */
    public static function createUsersFolders($user_ids, $mailbox_id, $folder_types)
    {
        $cur_users = Folder::select('user_id')
            ->where('mailbox_id', $mailbox_id)
            ->whereIn('user_id', $user_ids)
            ->groupBy('user_id')
            ->pluck('user_id')
            ->toArray();

        foreach ($user_ids as $user_id) {
            if (in_array($user_id, $cur_users)) {
                continue;
            }
            foreach ($folder_types as $type) {
                Folder::create([
                    'mailbox_id' => $mailbox_id,
                    'user_id' => $user_id,
                    'type' => $type,
                ]);
            }
        }
    }

    public function createPublicFolders()
    {
        foreach (Folder::$public_types as $type) {
            $folder = new Folder();
            $folder->mailbox_id = $this->id;
            $folder->type = $type;
            $folder->save();
        }
    }

    public function createAdminPersonalFolders()
    {
        $user_ids = User::where('role', User::ROLE_ADMIN)->pluck('id')->toArray();
        self::createUsersFolders($user_ids, $this->id, Folder::$personal_types);
    }

    public static function createAdminPersonalFoldersAllMailboxes($user_ids = null)
    {
        if (empty($user_ids)) {
            $user_ids = User::where('role', User::ROLE_ADMIN)->pluck('id')->toArray();
        }
        $mailbox_ids = self::pluck('id');
        foreach ($mailbox_ids as $mailbox_id) {
            self::createUsersFolders($user_ids, $mailbox_id, Folder::$personal_types);
        }
    }

    /**
     * Get folders for the dashboard.
     */
    public function getMainFolders()
    {
        $main_folders = \Eventy::filter('mailbox.main_folders', [], $this);
        if ($main_folders) {
            return $main_folders;
        }
        
        return $this->folders()
            ->where(function ($query) {
                $query->whereIn('type', [Folder::TYPE_UNASSIGNED, Folder::TYPE_ASSIGNED, Folder::TYPE_DRAFTS])
                    ->orWhere(function ($query2) {
                        $query2->where(['type' => Folder::TYPE_MINE]);
                        $query2->where(['user_id' => auth()->user()->id]);
                    })
                    ->orWhere(function ($query3) {
                        $query3->where(['type' => Folder::TYPE_STARRED]);
                        $query3->where(['user_id' => auth()->user()->id]);
                    });
            })
            ->orderBy('type')
            ->get();
    }

    /**
     * Get folders available for the current user.
     */
    public function getAssesibleFolders()
    {
        $folders = $this->folders()
            ->where(function ($query) {
                $query->whereIn('type', \Eventy::filter('mailbox.folders.public_types', Folder::$public_types))
                    ->orWhere(function ($query2) {
                        $query2->whereIn('type', Folder::$personal_types);
                        $query2->where(['user_id' => auth()->user()->id]);
                    });
            })
            ->orderBy('type')
            ->get();

        return \Eventy::filter('mailbox.folders', $folders, $this);
    }

    /**
     * Update total and active counters for folders.
     */
    public function updateFoldersCounters($folder_type = null)
    {
        if (!$folder_type) {
            $folders = $this->folders;
        } else {
            $folders = $this->folders()->where('folders.type', $folder_type)->get();
        }

        foreach ($folders as $folder) {
            $folder->updateCounters();
        }
    }

    public function isActive()
    {
        return $this->state == self::STATE_ACTIVE;
    }

    public function isArchived()
    {
        return $this->state == self::STATE_ARCHIVED;
    }

    /**
     * Is mailbox available for using.
     *
     * @return bool
     */
    public function isConnected()
    {
        return $this->isInActive() && $this->isOutActive();
    }

    /**
     * Is receiving emails configured for the mailbox.
     *
     * @return bool
     */
    public function isInActive()
    {
        if (!$this->hasEmail()) {
            return false;
        }
        $in_active = \Eventy::filter('mailbox.in_active', null, $this);

        if (is_bool($in_active)) {
            return $in_active;
        }

        if ($this->isDeliveredByMailServer()) {
            return true;
        }

        if ($this->in_protocol && $this->in_server && $this->in_port && $this->in_username && $this->in_password) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * A new mailbox's color: the first of FruitUI's accents no other mailbox has, in turn
     * once all are taken.
     */
    public static function nextAccent()
    {
        $accents = \FruitUI\Fruit::ACCENTS;
        $used = self::pluck('accent')->filter()->all();
        foreach ($accents as $accent) {
            if (!in_array($accent, $used)) {
                return $accent;
            }
        }

        return $accents[self::count() % count($accents)];
    }

    /**
     * Whether any active mailbox is fetched (IMAP, POP3 or a module's way): if
     * none, fetching isn't monitored (System Status, tallport:fetch-monitor).
     */
    public static function anyFetched()
    {
        return self::get()->contains(function ($mailbox) {
            return $mailbox->isActive() && $mailbox->isInActive() && !$mailbox->isDeliveredByMailServer();
        });
    }

    /**
     * The mail server delivers the mailbox's email; nothing to fetch.
     */
    public function isDeliveredByMailServer()
    {
        return $this->in_protocol == self::IN_PROTOCOL_MAIL_SERVER;
    }

    /**
     * Is sending emails configured for the mailbox.
     *
     * @return bool
     */
    public function isOutActive()
    {
        if (!$this->hasEmail()) {
            return false;
        }
        if ($this->getOutProvider()) {
            return \App\Misc\MailProviders::isConfigured($this->getOutProvider(), \App\Misc\MailProviders::mailboxSettings($this));
        }
        if ($this->out_method != self::OUT_METHOD_PHP_MAIL && $this->out_method != self::OUT_METHOD_SENDMAIL
            && (!$this->out_server /*|| !$this->out_username || !$this->out_password*/)
        ) {
            return false;
        } else {
            return true;
        }
    }

    /**
     * Get users who have access to the mailbox.
     */
    public function usersHavingAccess($cache = false, $fields = 'users.*', $sort = true)
    {
        $admins = User::where('role', User::ROLE_ADMIN)->select($fields)->remember(\Helper::cacheTime($cache))->get();

        $users = $this->users()->select($fields)->remember(\Helper::cacheTime($cache))->get()->merge($admins)->unique();

        // Exclude deleted users (better to do it in PHP).
        foreach ($users as $i => $user) {
            if (!$user->isActive()) {
                $users->forget($i);
            }
        }

        // Sort by full name
        if ($sort) {
            $users = User::sortUsers($users);
        }

        $users = \Eventy::filter('mailbox.users_having_access', $users, $this, $cache, $fields, $sort);

        return $users;
    }

    public function usersAssignable($cache = true, $exclude_hidden = true)
    {
        // Exclude hidden admins.
        $mailbox_id = $this->id;
        $admins = User::select(['users.*', 'mailbox_user.hide'])
            ->leftJoin('mailbox_user', function ($join) use ($mailbox_id) {
                $join->on('mailbox_user.user_id', '=', 'users.id');
                $join->where('mailbox_user.mailbox_id', $mailbox_id);
            })
            ->where('role', User::ROLE_ADMIN)
            ->remember(\Helper::cacheTime($cache))
            ->get();

        $users = $this->users()->select(['users.*', 'mailbox_user.hide'])
            ->remember(\Helper::cacheTime($cache))
            ->get()
            ->merge($admins)
            ->unique();

        if ($exclude_hidden) {
            foreach ($users as $i => $user) {
                if (!empty($user->hide)) {
                    $users->forget($i);
                }
            }
        }

        // Exclude deleted users (better to do it in PHP).
        foreach ($users as $i => $user) {
            if (!$user->isActive()) {
                $users->forget($i);
            }
        }

        // Sort by full name
        $users = User::sortUsers($users);

        $users = \Eventy::filter('mailbox.users_assignable', $users, $this, $cache);

        return $users;
    }

    /**
     * Get users IDs who have access to the mailbox.
     */
    public function userIdsHavingAccess()
    {
        return $this->usersHavingAccess(false, ['users.id', 'users.status'])->pluck('id')->toArray();

        /*$user_ids = $this->users()->pluck('users.id');
        $admin_ids = User::where('role', User::ROLE_ADMIN)->pluck('id');

        return $user_ids->merge($admin_ids)->unique()->toArray();*/
    }

    /**
     * Check if user has access to the mailbox.
     *
     * @return bool
     */
    public function userHasAccess($user_id, $user = null)
    {
        if (!$user) {
            if ($user_id instanceof \App\User) {
                $user = $user_id;
            } else {
                $user = User::find($user_id);
            }
        }
        if (!$user) {
            return false;
        }
        if (!$user->isAdmin() && !$this->isActive()) {
            return false;
        }
        $filter = \Eventy::filter('mailbox.user_has_access', -1, $this, $user);
        if ($filter !== -1) {
            return (bool)$filter;
        } elseif ($user && $user->isAdmin()) {
            return true;
        } else {
            return (bool) $this->users()->where('users.id', $user_id)->count();
        }
    }

    /**
     * Get From array for the Mail function.
     *
     * @param App\User $from_user
     * @param App\Conversation $conversation
     *
     * @return array
     */
    public function getMailFrom($from_user = null, $conversation = null, $thread = null)
    {
        // Mailbox name by default
        $name = $this->name;

        if ($this->from_name == self::FROM_NAME_CUSTOM && $this->from_name_custom) {
            $data = [
                'mailbox' => $this,
                'mailbox_from_name' => '', // To avoid recursion.
                'conversation' => $conversation,
                'user' => $from_user ?: auth()->user(),
            ];
            $name = \MailHelper::replaceMailVars($this->from_name_custom, $data, false, true);
        } elseif ($this->from_name == self::FROM_NAME_USER && $from_user) {
            $name = $from_user->getFullName();
        }

        return [
            // Without an address (no email of its own): the app's.
            'address' => \Eventy::filter('mailbox.get_mail_from_address', $this->hasEmail() ? $this->email : \MailHelper::getSystemMailFrom(), $from_user, $conversation, $thread, $this),
            'name' => \Eventy::filter('mailbox.get_mail_from_name', $name, $from_user, $conversation, $thread, $this)
        ];
    }

    /**
     * Get corresponding Laravel mail driver name.
     */
    public function getMailDriverName()
    {
        switch ($this->out_method) {
            case self::OUT_METHOD_PHP_MAIL:
                return 'mail';

            case self::OUT_METHOD_SENDMAIL:
                return 'sendmail';

            case self::OUT_METHOD_SMTP:
                return 'smtp';

            default:
                return $this->getOutProvider() ?: 'mail';
        }
    }

    /**
     * The sending service whose API the mailbox sends through
     * (App\Misc\MailProviders), or null.
     */
    public function getOutProvider()
    {
        return self::OUT_METHOD_PROVIDERS[(int) $this->out_method] ?? null;
    }

    /**
     * The secret in the URLs of the mailbox's delivery webhooks
     * (App\Http\Controllers\MailWebhooksController): the random one made
     * by regenerateOutWebhookToken(), or else one derived from the app key.
     */
    public function getOutWebhookToken()
    {
        $token = $this->getMeta('out_webhook_token');
        if ($token) {
            return (string) \Helper::decrypt($token);
        }

        return substr(hash_hmac('sha256', 'mail_webhook'.$this->id, (string) config('app.key')), 0, 32);
    }

    /**
     * A new random webhook secret: the URLs given to sending services before stop working.
     */
    public function regenerateOutWebhookToken()
    {
        $this->setMeta('out_webhook_token', \Helper::encrypt(bin2hex(random_bytes(16))));
    }

    /**
     * Where a sending service sends the mailbox's delivery events (bounces, complaints).
     */
    public function getOutWebhookUrl($provider)
    {
        return route('mail.webhook', ['provider' => $provider, 'mailbox_id' => $this->id, 'token' => $this->getOutWebhookToken()]);
    }

    /**
     * Get domain part of the mailbox email.
     *
     * @return string
     */
    public function getEmailDomain()
    {
        // Without an address (its agents' notifications still go out): the app's own.
        return explode('@', $this->hasEmail() ? $this->email : \MailHelper::getSystemMailFrom())[1] ?? \Helper::getDomain();
    }

    /**
     * Get outgoing email encryption protocol.
     *
     * @return string
     */
    public function getOutEncryptionName()
    {
        return self::$out_encryptions[$this->out_encryption];
    }

    /**
     * Get incoming email encryption protocol.
     *
     * @return string
     */
    public function getInEncryptionName()
    {
        return self::$in_encryptions[$this->in_encryption];
    }

    /**
     * Get incoming protocol name.
     *
     * @return string
     */
    public function getInProtocolName()
    {
        return $this->getInProtocols()[$this->in_protocol] ?? '';
    }

    /**
     * Get incoming protocol display name for the UI.
     *
     * @return array
     */
    public static function getInProtocolDisplayNames()
    {
        $display_names = self::$in_protocols;

        $display_names[self::IN_PROTOCOL_IMAP] = 'IMAP';
        $display_names[self::IN_PROTOCOL_POP3] = 'POP3';
        $display_names[self::IN_PROTOCOL_MAIL_SERVER] = __('Mail Server (Direct Delivery)');

        return \Eventy::filter('mailbox.in_protocols.display_names', $display_names);
    }

    /**
     * Get available incoming protocols.
     *
     * @return array
     */
    public static function getInProtocols()
    {
        return \Eventy::filter('mailbox.in_protocols', self::$in_protocols);
    }

    /**
     * Determines if Fetching settings for the mailbox have been saved by admin.
     */
    public function inSettingsSaved()
    {
        return ($this->attributes['in_password'] !== null);
    }

    /**
     * Determines if Sending settings for the mailbox have been saved by admin.
     */
    public function outSettingsSaved()
    {
        return ($this->attributes['out_password'] !== null);
    }

    /**
     * Get pivot table parameters for the user.
     */
    public function getUserSettings($user_id)
    {
        $mailbox_user = $this->usersWithSettings()->where('users.id', $user_id)->first();
        if ($mailbox_user) {
            return $mailbox_user->settings;
        } else {
            // Admin may have no record in mailbox_user table
            return self::getDummySettings();
        }
    }

    /**
     * Create dummy object with default parameters.
     * 
     * @return [type] [description]
     */
    public static function getDummySettings()
    {
        $settings = new \StdClass();
        $settings->hide = false;
        $settings->mute = false;
        $settings->access = [];

        return $settings;
    }

    public function fetchUserSettings($user_id)
    {
        $settings = $this->getUserSettings($user_id);

        $this->hide = $settings->hide;
        $this->mute = $settings->mute;
        $this->access = $settings->access;
    }

    /**
     * Get main email and aliases.
     *
     * @return array
     */
    public function getEmails()
    {
        $emails = $this->hasEmail() ? [$this->email] : [];

        if ($this->aliases) {
            $aliases = explode(',', $this->aliases);
            foreach ($aliases as $alias) {
                $alias = trim($alias);
                $alias = preg_replace("#\(.*#", '', $alias);

                $alias = Email::sanitizeEmail($alias);
                if ($alias) {
                    $emails[] = $alias;
                }
            }
        }

        return $emails;
    }

    /**
     * Get mailbox aliases as an associative array.
     */
    public function getAliases($include_mailbox_email = true, $check_aliases_reply = false)
    {
        if ($check_aliases_reply && !$this->aliases_reply) {
            return [];
        }

        if ($include_mailbox_email && $this->hasEmail()) {
            $emails = [$this->email => $this->name];
        } else {
            $emails = [];
        }

        if ($this->aliases) {
            $aliases = explode(',', $this->aliases);
            foreach ($aliases as $alias) {
                $name = '';
                $alias = trim($alias);
                preg_match("#[^\(]+\((.*)\)#", $alias, $m);
                if (!empty($m[1])) {
                    $name = $m[1];
                    $alias = preg_replace("#\(.*#", '', $alias);
                }

                $alias = Email::sanitizeEmail($alias);
                if ($alias) {
                    $emails[$alias] = $name;
                }
            }
        }

        return $emails;
    }

    /**
     * Remove mailbox email and aliases from the list of emails.
     *
     * @param array   $list
     * @param Mailbox $mailbox
     *
     * @return array
     */
    public function removeMailboxEmailsFromList($list)
    {
        if (!is_array($list)) {
            return [];
        }
        $mailbox_emails = $this->getEmails();
        foreach ($list as $i => $email) {
            if (in_array($email, $mailbox_emails)) {
                unset($list[$i]);
            }
        }

        return $list;
    }

    /**
     * Get mailbox URL.
     *
     * @return [type] [description]
     */
    public function url()
    {
        return \Eventy::filter('mailbox.url', route('mailboxes.view', ['id' => $this->getSlug()]), $this);
    }

    /**
     * Fill the model with an array of attributes.
     *
     * @param array $attributes [description]
     *
     * @return [type] [description]
     */
    public function fill(array $attributes)
    {
        $this->fillable(array_merge($this->getFillable(), \Eventy::filter('mailbox.fillable_fields', [])));

        return parent::fill($attributes);
    }

    /**
     * Set phones as JSON.
     *
     * @param array $phones_array
     */
    public function setInImapFolders(array $in_imap_folders)
    {
        $this->in_imap_folders = json_encode($in_imap_folders);
    }

    /**
     * Get list of imap folders.
     */
    public function getInImapFolders()
    {
        $in_imap_folders = \Helper::jsonToArray($this->in_imap_folders);
        if (count($in_imap_folders)) {
            return $in_imap_folders;
        } else {
            return ["INBOX"];
        }
    }

    public function outPasswordSafe()
    {
        return \Helper::safePassword($this->out_password);
    }

    public function inPasswordSafe()
    {
        return \Helper::safePassword($this->in_password);
    }

    public function getReplySeparator()
    {
        return $this->before_reply ?: \MailHelper::REPLY_SEPARATOR_TEXT;
    }

    public static function findOrFailWithSettings($id, $user_id)
    {
        return Mailbox::select(['mailboxes.*', 'mailbox_user.hide', 'mailbox_user.mute', 'mailbox_user.access'])
                        ->where('mailboxes.id', $id)
                        ->leftJoin('mailbox_user', function ($join) use ($user_id) {
                            $join->on('mailbox_user.mailbox_id', '=', 'mailboxes.id');
                            $join->where('mailbox_user.user_id', $user_id);
                        })->firstOrFail();
    }

    /*public static function getUserSettings($mailbox_id, $user_id)
    {
        return MailboxUser::where('mailbox_id', $mailbox_id)
                            ->where('user_id', $user_id)
                            ->first();
    }*/

    public static function getAccessPermissionName($perm)
    {
        $access_permissions = [
            self::ACCESS_PERM_EDIT => __('Edit Mailbox'),
            self::ACCESS_PERM_PERMISSIONS => __('Permissions'),
            self::ACCESS_PERM_AUTO_REPLIES => __('Auto Replies'),
            self::ACCESS_PERM_SIGNATURE => __('Email Signature'),
        ];
        $access_permissions = \Eventy::filter('mailbox.access_permissions_list', $access_permissions);

        return $access_permissions[$perm] ?? '';
    }

    public static function getAccessPermissionRoute($perm)
    {
        $route = self::$access_routes[$perm] ?? '';
        $route = \Eventy::filter('mailbox.access_permissions_route', $route, $perm);

        return $route;
    }

    /**
     * The short name in its addresses (/mailbox/support/drafts, App\Misc\Addresses).
     */
    public function getSlug()
    {
        return $this->slug ?: (string) $this->id;
    }

    /**
     * A short name from a mailbox name: lowercase words with dashes, not one the app's own
     * /mailbox/... addresses use (settings, new…), and not another mailbox's.
     */
    public static function makeSlug($name, $except_id = null)
    {
        $base = \Str::slug((string) $name) ?: 'mailbox';
        // Not a number (those are IDs), nor a word of another /mailbox/ address.
        $reserved = [];
        foreach (\Route::getRoutes() as $route) {
            if (preg_match('#^mailbox/([a-z0-9-]+)(/|$)#', $route->uri(), $match)) {
                $reserved[] = $match[1];
            }
        }
        if (ctype_digit($base) || in_array($base, $reserved, true)) {
            $base .= '-mailbox';
        }
        $slug = $base;
        for ($i = 2; self::where('slug', $slug)->when($except_id, fn ($query) => $query->where('id', '!=', $except_id))->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    public function getMeta($key, $default = null)
    {
        if (isset($this->meta[$key])) {
            return $this->meta[$key];
        } else {
            return $default;
        }
    }

    public function setMeta($key, $value)
    {
        $meta = $this->meta;
        $meta[$key] = $value;
        $this->meta = $meta;
    }

    public function setMetaParam($param, $value, $save = false)
    {
        // Encrypt some values.
        if ($param == 'oauth' && is_array($value)) {
            if (!empty($value['a_token'])) {
                $value['a_token'] = \Helper::encrypt($value['a_token']);
            }
            if (!empty($value['r_token'])) {
                $value['r_token'] = \Helper::encrypt($value['r_token']);
            }
        }
        $meta = $this->meta;
        $meta[$param] = $value;
        $this->meta = $meta;

        if ($save) {
            $this->save();
        }
    }

    public function removeMetaParam($param, $save = false)
    {
        $meta = $this->meta;
        if (isset($meta[$param])) {
            unset($meta[$param]);
        }
        $this->meta = $meta;

        if ($save) {
            $this->save();
        }
    }

    /**
     * Check if there is a user with specified email.
     */
    public static function userEmailExists($email)
    {
        $email = Email::sanitizeEmail($email);
        $user = User::where('email', $email)->first();

        if ($user) {
            return true;
        } else {
            return false;
        }
    }

    public function oauthEnabled()
    {
        return !empty($this->meta['oauth']['provider']);
    }

    public function oauthGetParam($param)
    {
        $value = $this->meta['oauth'][$param] ?? '';

        // Decrypt some values.
        if (in_array($param, ['a_token', 'r_token'])) {
            $value = \Helper::decrypt($value);
        }

        return $value;
    }

    public function inOauthEnabled()
    {
        return $this->oauthEnabled() 
            && $this->in_username !== null 
            && $this->isInUsernameOauth();
    }

    public function outOauthEnabled()
    {
        return $this->oauthEnabled() 
            && $this->out_username !== null
            && $this->isOutUsernameOauth()
            && $this->out_server !== null 
            && $this->isOutServerOauth();
    }

    // For oAuth Username may have the following format:
    // test@example.org:123-456-789
    public function getInOauthUsername()
    {
        $username = preg_replace("#:.*#", '', $this->in_username ?? '');
        
        if (strstr($username, '@')) {
            return $username;
        } else {
            return $this->email;
        }
    }

    public function getInOauthClientId()
    {
        return preg_replace("#.*:#", '', $this->in_username ?? '');
    }

    public function getOutOauthUsername()
    {
        $username = preg_replace("#:.*#", '', $this->out_username ?? '');

        if (strstr($username, '@')) {
            return $username;
        } else {
            return $this->email;
        }
    }

    public function getOutOauthClientId()
    {
        return preg_replace("#.*:#", '', $this->out_username ?? '');
    }

    public function isInUsernameOauth()
    {
        return (!strstr($this->in_username, '@') || preg_match("#.*@.*:.*#", $this->in_username));
    }

    public function isOutUsernameOauth()
    {
        return (!strstr($this->out_username, '@') || preg_match("#.*@.*:.*#", $this->out_username));
    }

    public function isOauthProvider($provider)
    {
        return ($this->oauthGetParam('provider') == $provider);
    }

    public function isOutServerOauth()
    {
        return in_array(trim($this->out_server), [\MailHelper::OAUTH_MICROSOFT_SMTP, \MailHelper::OAUTH_GOOGLE_SMTP]);
    }

    public function setEmailAttribute($value)
    {
        // None: the mailbox doesn't do email (hasEmail()).
        $this->attributes['email'] = $value ? Email::sanitizeEmail($value) : null;
    }

    /**
     * Whether the mailbox does email, a channel like the others: it has an address.
     */
    public function hasEmail()
    {
        return (string) $this->email !== '';
    }

    public function deleteMailbox()
    {
        // Remove threads and conversations.
        $conversation_ids = $this->conversations()->pluck('id')->toArray();
        
        // for ($i=0; $i < ceil(count($conversation_ids) / \Helper::IN_LIMIT); $i++) { 
        //     $slice_ids = array_slice($conversation_ids, $i*\Helper::IN_LIMIT, \Helper::IN_LIMIT);
        //     Thread::whereIn('conversation_id', $slice_ids)->delete();
        // }
        // $this->conversations()->delete();
        Conversation::deleteConversationsForever($conversation_ids);

        $this->users()->sync([]);
        $this->folders()->delete();
        TeamMessage::deleteForMailbox($this->id);
        $this->removePhoto();
        // Maybe remove notifications on events in this mailbox?

        $this->delete();
    }

    /**
     * How long a reply (or note) can be taken back after it's sent, in seconds: it goes to the
     * customer then, the same on every channel. 0: at once, without Undo. The mailbox's choice
     * (General's Undo Send), else Conversation::UNDO_TIMOUT.
     */
    public function undoSeconds()
    {
        $seconds = $this->getMeta('undo_seconds');

        return in_array($seconds, self::UNDO_CHOICES, true) ? $seconds : Conversation::UNDO_TIMOUT;
    }

    /**
     * Its image's address, or '' without one.
     */
    public function getPhotoUrl()
    {
        return $this->photo_url ? Storage::disk('local')->url(self::PHOTO_DIRECTORY.'/'.$this->photo_url) : '';
    }

    /**
     * An uploaded image as its own (not saved yet): cropped to a square, resized and stored as
     * JPEG under a new name, so its address can be cached for good. False if it can't be read.
     */
    public function savePhoto($uploaded_file)
    {
        $image = \App\Misc\Helper::resizeImage($uploaded_file->getRealPath() ?: $uploaded_file->getPathname(), $uploaded_file->getMimeType(), self::PHOTO_SIZE, self::PHOTO_SIZE);
        if (!$image) {
            return false;
        }
        ob_start();
        imagejpeg($image, null, 90);
        $file_name = \Str::random(32).'.jpg';
        Storage::disk('local')->put(self::PHOTO_DIRECTORY.'/'.$file_name, ob_get_clean());

        $this->removePhoto();
        $this->photo_url = $file_name;

        return true;
    }

    /**
     * Without its image (not saved yet).
     */
    public function removePhoto()
    {
        if ($this->photo_url) {
            Storage::disk('local')->delete(self::PHOTO_DIRECTORY.'/'.$this->photo_url);
        }
        $this->photo_url = null;
    }

    // Purify signature HTML to avoid sending unsafe HTML to customers by email.
    public static function sanitizeSignature($signature)
    {
        if ($signature === null || $signature === '') {
            return '';
        }

        $signature = \Helper::purifyHtml($signature);
        // Decode URL encoded variables back.
        // https://github.com/freescout-help-desk/freescout/issues/5565
        $signature = strtr($signature, [
            '%7B%25' => '{%',
            '%25%7D' => '%}',
        ]);

        return $signature;
    }

    public static function excludeArchived($mailboxes)
    {
        if (is_array($mailboxes)) {
            // Array.
            $found = false;
            foreach ($mailboxes as $i => $mailbox) {
                if ($mailbox->isArchived()) {
                    $found = true;
                    unset($mailboxes[$i]);
                }
            }
            if ($found) {
                $mailboxes = array_values($mailboxes);
            }
        } else {
            // Collection.
            $mailboxes = $mailboxes->reject(function ($mailbox) {
                return $mailbox->isArchived();
            })->values();
        }

        return $mailboxes;
    }
}
