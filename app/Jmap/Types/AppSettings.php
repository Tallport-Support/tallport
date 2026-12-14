<?php

namespace App\Jmap\Types;

use App\ActivityLog;
use App\Conversation;
use App\Http\Controllers\AttachmentsController;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Jmap\Blobs;
use App\Misc\Branding;
use App\Misc\CustomerPhotos;
use App\Misc\DatabaseSettings;
use App\Misc\MailProviders;
use App\Misc\Markdown;
use App\Misc\Noreply;
use App\Option;
use App\Retention\Retention;
use App\Subscription;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The installation's settings, one object ("singleton"), for admins, as Settings › General, Mail
 * Settings, Alerts, Retention and Appearance show them (js/app/appsettings.js). General: the
 * company's name, the default language, timezone and time format, conversation numbers, what users
 * may do, what emails to customers and users include, and the attachment reminder's words. Mail
 * Settings: how system emails are sent and how often mailboxes are fetched (the operator's,
 * HOSTING.md: null for others), and the no-reply addresses. Alerts: what admins are told of by
 * email, and new users' notifications. Retention: how long things are kept (App\Retention\Retention).
 * Appearance: the images (…Url; replaced with an uploaded one as …BlobId, removed with null), the
 * accent, the name in browser tabs, the pages' footer, the emails' header and footer (in Markdown as
 * …Markdown; null: rich text, written before Markdown), custom CSS, and "Powered by" in widgets (the
 * operator's). A setting the environment (.env) sets is locked (locked: its note) and isn't
 * changed. Passwords and secrets come as asterisks, which saved again keep them. get also gives
 * the choices, and with section a page's properties (SECTIONS); testSending sends a test email with the system's mail; previewRetention counts
 * what a retention run would do with periods not saved yet.
 */
class AppSettings extends Type
{
    const ID = 'singleton';

    const GENERAL = [
        'companyName', 'language', 'timezone', 'timeFormat', 'customNumber', 'nextNumber', 'userPermissions', 'customerHistory',
        'maxMessageSize', 'openTracking', 'customerPhotos', 'customerPhotoDefault', 'poweredBy', 'userHistory', 'attachmentReminder',
    ];

    /**
     * The system's mail and fetching: the operator's.
     */
    const MAIL = [
        'mailFrom', 'sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings',
        'fetchSchedule', 'sendTestTo',
    ];

    const ALERTS = [
        'alertFetch', 'alertFetchPeriod', 'alertLogs', 'alertLogNames', 'alertLogsPeriod', 'fetchErrorsThreshold', 'alertRecipients',
        'defaultNotifications',
    ];

    const RETENTION = [
        'retentionEnabled', 'retentionKeepMonths', 'retentionGraceDays', 'retentionMaxAgeYears', 'retentionTrashDays', 'retentionSpamDays',
        'retentionCustomerMonths', 'retentionTeamChatMonths', 'retentionSendLogMonths', 'retentionNotificationMonths', 'retentionActivityLogDays',
    ];

    const BRANDING = [
        'logoUrl', 'logoDarkUrl', 'bannerUrl', 'bannerDarkUrl', 'faviconUrl', 'accent', 'title', 'footer', 'footerMarkdown', 'css', 'emailHeader',
        'emailHeaderMarkdown', 'emailFooter', 'emailFooterMarkdown', 'emailCss', 'widgetPoweredBy',
    ];

    const PROPERTIES = [
        'id', 'companyName', 'language', 'timezone', 'timeFormat', 'customNumber', 'nextNumber', 'userPermissions', 'customerHistory',
        'maxMessageSize', 'openTracking', 'customerPhotos', 'customerPhotoDefault', 'poweredBy', 'userHistory', 'attachmentReminder',
        'mailFrom', 'sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings',
        'fetchSchedule', 'sendTestTo', 'noreplyAddresses', 'alertFetch', 'alertFetchPeriod', 'alertLogs', 'alertLogNames',
        'alertLogsPeriod', 'fetchErrorsThreshold', 'alertRecipients', 'defaultNotifications', ...self::RETENTION, ...self::BRANDING, 'locked',
    ];

    /**
     * The operator's (HOSTING.md): null for other admins, who can't change them.
     */
    const OPERATOR = [...self::MAIL, 'widgetPoweredBy'];

    /**
     * Each page's properties: get with section (a page's name) gives them, and whether each is locked.
     */
    const SECTIONS = [
        'general'   => self::GENERAL,
        'emails'    => [...self::MAIL, 'noreplyAddresses'],
        'alerts'    => self::ALERTS,
        'retention' => self::RETENTION,
        'branding'  => self::BRANDING,
    ];

    /**
     * Appearance's images (…Url, set as …BlobId) and texts (and …Markdown), by option.
     */
    const IMAGES = ['logo' => 'branding.logo', 'logoDark' => 'branding.logo_dark', 'banner' => 'branding.banner', 'bannerDark' => 'branding.banner_dark', 'favicon' => 'branding.favicon'];

    const TEXTS = ['footer' => 'branding.footer', 'emailHeader' => 'branding.email_header', 'emailFooter' => 'branding.email_footer'];

    const IMAGE_TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/svg+xml' => 'svg', 'image/vnd.microsoft.icon' => 'ico',
        'image/x-icon' => 'ico',
    ];

    /**
     * The option each setting is kept in (those in DatabaseSettings::SETTINGS are config too).
     */
    const OPTIONS = [
        'companyName' => 'company_name', 'language' => 'locale', 'timezone' => 'timezone', 'timeFormat' => 'time_format',
        'customNumber' => 'custom_number', 'nextNumber' => 'next_ticket', 'userPermissions' => 'user_permissions',
        'customerHistory' => 'email_conv_history', 'maxMessageSize' => 'max_message_size', 'openTracking' => 'open_tracking',
        'customerPhotos' => CustomerPhotos::OPTION, 'customerPhotoDefault' => CustomerPhotos::DEFAULT_OPTION, 'poweredBy' => 'email_branding',
        'userHistory' => 'email_user_history', 'attachmentReminder' => AttachmentsController::REMINDER_OPTION, 'mailFrom' => 'mail_from',
        'sendingMethod' => 'mail_driver', 'smtpServer' => 'mail_host', 'smtpPort' => 'mail_port', 'smtpUsername' => 'mail_username',
        'smtpPassword' => 'mail_password', 'smtpEncryption' => 'mail_encryption', 'fetchSchedule' => 'fetch_schedule',
        'noreplyAddresses' => Noreply::OPTION, 'alertFetch' => 'alert_fetch', 'alertFetchPeriod' => 'alert_fetch_period',
        'alertLogs' => 'alert_logs', 'alertLogNames' => 'alert_logs_names', 'alertLogsPeriod' => 'alert_logs_period',
        'fetchErrorsThreshold' => 'alert_logs_fetch_min_occurrences', 'alertRecipients' => 'alert_recipients',
        'defaultNotifications' => 'subscription_defaults', 'retentionEnabled' => 'retention_enabled', 'retentionKeepMonths' => 'retention_keep_months',
        'retentionGraceDays' => 'retention_grace_days', 'retentionMaxAgeYears' => 'retention_max_age_years', 'retentionTrashDays' => 'retention_trash_days',
        'retentionSpamDays' => 'retention_spam_days', 'retentionCustomerMonths' => 'retention_customer_months',
        'retentionTeamChatMonths' => 'retention_team_chat_months', 'retentionSendLogMonths' => 'retention_send_log_months',
        'retentionNotificationMonths' => 'retention_notification_months', 'retentionActivityLogDays' => 'retention_activity_log_days',
        'accent' => 'branding.accent', 'title' => 'branding.title', 'css' => 'branding.css', 'emailCss' => 'branding.email_css',
        'widgetPoweredBy' => 'branding.widget_powered_by',
    ];

    const HISTORIES = ['none', 'last', 'full'];

    const PERIODS = ['hour', 'day', 'week', 'month'];

    const FETCH_SCHEDULES = [1, 2, 3, 5, 10, 15, 30, 60];

    const ENCRYPTIONS = ['none' => \MailHelper::MAIL_ENCRYPTION_NONE, 'ssl' => \MailHelper::MAIL_ENCRYPTION_SSL, 'tls' => \MailHelper::MAIL_ENCRYPTION_TLS];

    public function get(array $arguments)
    {
        $this->mayChange();
        $ids = $this->ids($arguments, true);
        $properties = $this->properties(self::section($arguments, self::SECTIONS, ['locked']));
        $object = $this->object();
        $response = $this->found([self::ID => $object], $ids, $properties, substr(sha1(json_encode($object)), 0, 16));
        $response['choices'] = $this->choices();

        return $response;
    }

    public function set(array $arguments)
    {
        $this->mayChange();
        if (isset($arguments['create']) || isset($arguments['destroy'])) {
            throw new MethodError('invalidArguments', 'The settings are only updated.');
        }
        $update = $arguments['update'] ?? [];
        if (!is_array($update)) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $old_state = substr(sha1(json_encode($this->object())), 0, 16);
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $old_state, 'updated' => null, 'notUpdated' => null];
        foreach ($update as $id => $patch) {
            if ($id !== self::ID) {
                $response['notUpdated'][(string) $id] = (new SetError('notFound'))->toArray();
                continue;
            }
            try {
                $this->save($patch);
                $response['updated'][self::ID] = null;
            } catch (SetError $e) {
                $response['notUpdated'][self::ID] = $e->toArray();
            }
        }
        $response['newState'] = substr(sha1(json_encode($this->object())), 0, 16);

        return $response;
    }

    /**
     * Sends a test email to "to" with the system's mail, as saved: {sent, message, log}.
     */
    public function testSending(array $arguments)
    {
        $this->mayChange();
        if (!$this->user->can('operate')) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $to = $arguments['to'] ?? null;
        if (!is_string($to) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new MethodError('invalidArguments', __('Please specify recipient of the test email'));
        }
        Option::set('send_test_to', $to);
        try {
            $result = \MailHelper::sendTestMail($to);
        } catch (\Exception $e) {
            $result = ['status' => 'error', 'msg' => $e->getMessage(), 'log' => ''];
        }
        $sent = ($result['status'] ?? '') == 'success';

        return [
            'sent'    => $sent,
            'message' => $sent ? null : (($result['msg'] ?? '') ?: __('Error occurred sending email. Please check your mail server logs for more details.')),
            'log'     => (string) ($result['log'] ?? ''),
        ];
    }

    /**
     * What a retention run would do now with these periods ({settings: {retentionKeepMonths: 12, …}}),
     * saved or not: {expired, deleted, customers}, and whether it's on (enabled, as saved).
     */
    public function previewRetention(array $arguments)
    {
        $this->mayChange();
        $overrides = [];
        foreach ((array) ($arguments['settings'] ?? []) as $property => $value) {
            $option = self::OPTIONS[$property] ?? null;
            if ($option && isset(Retention::CHOICES[$option]) && is_int($value) && in_array($value, Retention::CHOICES[$option], true)) {
                $overrides[$option] = $value;
            }
        }
        Retention::$overrides = $overrides;
        try {
            $preview = Retention::run(true);
        } finally {
            Retention::$overrides = [];
        }

        return [
            'expired'   => $preview['expired'],
            'deleted'   => $preview['deleted'] + $preview['trash'] + $preview['spam'],
            'customers' => $preview['customers'],
            'enabled'   => Retention::isEnabled(),
        ];
    }

    protected function mayChange()
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
    }

    protected function object()
    {
        $operator = $this->user->can('operate');
        $if = fn ($value) => $operator ? $value() : null;
        $max_number = (int) Conversation::max('number') + 1;
        $subscriptions = (array) Subscription::getDefaultSubscriptions();
        $locked = [];
        foreach (self::OPTIONS as $property => $option) {
            if (DatabaseSettings::lockedByEnv($option) && ($operator || !in_array($property, self::OPERATOR))) {
                $locked[$property] = DatabaseSettings::lockedNote($option);
            }
        }

        return [
            'id'                   => self::ID,
            'companyName'          => (string) Option::get('company_name', config('app.name')),
            'language'             => (string) \Helper::getRealAppLocale(),
            'timezone'             => (string) config('app.timezone'),
            'timeFormat'           => Preferences::TIME_FORMATS[(int) Option::get('time_format', User::TIME_FORMAT_24)] ?? 24,
            'customNumber'         => (bool) config('app.custom_number'),
            'nextNumber'           => max((int) Option::get('next_ticket'), $max_number),
            'userPermissions'      => array_values(array_map('intval', (array) User::getGlobalUserPermissions())),
            'customerHistory'      => (string) config('app.email_conv_history'),
            'maxMessageSize'       => (int) config('app.max_message_size'),
            'openTracking'         => (bool) Option::get('open_tracking'),
            'customerPhotos'       => CustomerPhotos::service() ?: CustomerPhotos::NONE,
            'customerPhotoDefault' => (string) Option::get(CustomerPhotos::DEFAULT_OPTION, ''),
            'poweredBy'            => (bool) Option::get('email_branding'),
            'userHistory'          => (string) config('app.email_user_history'),
            'attachmentReminder'   => (string) Option::get(AttachmentsController::REMINDER_OPTION, AttachmentsController::REMINDER_DEFAULT),
            'mailFrom'             => $if(fn () => \App\Misc\Mail::getSystemMailFrom()),
            'sendingMethod'        => $if(fn () => $this->method(Option::get('mail_driver', config('mail.driver')))),
            'smtpServer'           => $if(fn () => (string) Option::get('mail_host', config('mail.host'))),
            'smtpPort'             => $if(fn () => ($port = Option::get('mail_port', config('mail.port'))) ? (int) $port : null),
            'smtpUsername'         => $if(fn () => (string) Option::get('mail_username', config('mail.username'))),
            'smtpPassword'         => $if(fn () => \Helper::safePassword(\Helper::decrypt(Option::get('mail_password', config('mail.password'))))),
            'smtpEncryption'       => $if(fn () => array_search((string) Option::get('mail_encryption', config('mail.encryption')), self::ENCRYPTIONS, true) ?: 'none'),
            'serviceSettings'      => $if(fn () => $this->serviceSettings()),
            'fetchSchedule'        => $if(fn () => (int) config('app.fetch_schedule')),
            'sendTestTo'           => $if(fn () => (string) Option::get('send_test_to', '')),
            'noreplyAddresses'     => implode("\n", Noreply::customPatterns()),
            'alertFetch'           => (bool) Option::get('alert_fetch'),
            'alertFetchPeriod'     => (int) Option::get('alert_fetch_period'),
            'alertLogs'            => (bool) config('app.alert_logs'),
            'alertLogNames'        => array_values(array_map('strval', (array) Option::get('alert_logs_names', []))),
            'alertLogsPeriod'      => (string) config('app.alert_logs_period'),
            'fetchErrorsThreshold' => (int) Option::get('alert_logs_fetch_min_occurrences', \App\Console\Commands\LogsMonitor::FETCH_ERRORS_MIN_OCCURRENCES_DEFAULT),
            'alertRecipients'      => (string) Option::get('alert_recipients', ''),
            'defaultNotifications' => [
                'email'   => array_values(array_map('intval', (array) ($subscriptions[Subscription::MEDIUM_EMAIL] ?? []))),
                'browser' => array_values(array_map('intval', (array) ($subscriptions[Subscription::MEDIUM_BROWSER] ?? []))),
            ],
        ] + $this->retention() + $this->branding() + [
            'widgetPoweredBy' => $if(fn () => (bool) Option::get('branding.widget_powered_by', true)),
            'locked'          => (object) $locked,
        ];
    }

    /**
     * Retention's settings: on or off, and each period.
     */
    protected function retention()
    {
        $values = [];
        foreach (array_keys(Retention::OPTIONS) as $option) {
            $values[Str::camel($option)] = Retention::get($option);
        }

        return $values;
    }

    /**
     * Appearance's settings, but the operator's: the images' URLs (null: Tallport's), and the texts
     * as written.
     */
    protected function branding()
    {
        $values = [];
        foreach (self::IMAGES as $name => $option) {
            $values[$name.'Url'] = Branding::imageUrl($option) ?: null;
        }
        $values['accent'] = Branding::accent();
        $values['title'] = (string) Branding::get('branding.title');
        foreach (self::TEXTS as $name => $option) {
            $html = (string) Branding::get($option);
            $markdown = (string) Branding::get($option.'_markdown');
            $values[$name] = $html;
            $values[$name.'Markdown'] = Markdown::isMarkdown($markdown ?: null, $html) ? $markdown : null;
        }
        $values['css'] = (string) Branding::get('branding.css');
        $values['emailCss'] = (string) Branding::get('branding.email_css');

        return $values;
    }

    /**
     * What the settings can be.
     */
    protected function choices()
    {
        $pairs = fn (array $names) => array_map(fn ($value, $name) => [(string) $value, (string) $name], array_keys($names), $names);
        $operator = $this->user->can('operate');

        return [
            'languages'       => array_map(fn ($locale) => [$locale, \Helper::getLocaleData($locale)['name'] ?? $locale], config('app.locales')),
            // A value starting with --SEPARATOR is a line between groups.
            'timezones'       => $pairs(require resource_path('data/timezones.php')),
            'permissions'     => array_map(fn ($permission) => [(int) $permission, User::getUserPermissionName($permission)], User::getUserPermissionsList()),
            'photoServices'   => $pairs(CustomerPhotos::SERVICES),
            'photoDefaults'   => $pairs(CustomerPhotos::DEFAULTS),
            'logs'            => array_map(fn ($log) => [(string) $log, ActivityLog::getLogTitle($log)], $this->logs()),
            'events'          => Preferences::EVENTS,
            'appName'         => (string) config('app.name'),
            'noreplyDefaults' => Noreply::DEFAULT_PATTERNS,
            'services'        => $operator ? array_map(fn ($id) => ['id' => $id, 'name' => MailProviders::NAMES[$id]], array_keys(MailProviders::SETTINGS)) : [],
            'sesRegions'      => $operator ? MailProviders::SES_REGIONS : [],
            'mailgunRegions'  => $operator ? array_map(fn ($id, $name) => ['id' => $id, 'name' => $name], array_keys(MailProviders::MAILGUN_REGIONS), MailProviders::MAILGUN_REGIONS) : [],
            'sendmailPath'    => $operator ? (string) ini_get('sendmail_path') : '',
            // Each period's choices as people say them (0: off).
            'retentionPeriods' => array_map(
                fn ($option) => array_map(fn ($value) => [$value, $value ? Retention::period($option, $value) : __('Off')], Retention::CHOICES[$option]),
                array_combine(array_map(fn ($option) => Str::camel($option), array_keys(Retention::CHOICES)), array_keys(Retention::CHOICES))
            ),
            'accents'         => \FruitUI\Fruit::ACCENTS,
            'imageTypes'      => array_map(fn ($option) => Branding::IMAGES[$option], self::IMAGES),
            'logoMark'        => asset('img/logo-brand.svg'),
            'favicon'         => asset('favicon.ico'),
        ];
    }

    /**
     * Logs that can be monitored (not the app's or outgoing emails').
     */
    protected function logs()
    {
        return array_values(array_filter(ActivityLog::getAvailableLogs(), fn ($log) => $log != ActivityLog::NAME_APP_LOGS && $log != ActivityLog::NAME_OUT_EMAILS));
    }

    /**
     * The system's send method as the page names it: phpMail for PHP's mail().
     */
    protected function method($driver)
    {
        $driver = (string) $driver;

        return $driver == 'mail' || $driver === '' ? 'phpMail' : $driver;
    }

    /**
     * The sending services' settings for system emails (App\Misc\MailProviders), secrets as asterisks.
     */
    protected function serviceSettings()
    {
        $settings = [];
        foreach (MailProviders::systemSettings() as $name => $value) {
            $settings[$name] = in_array($name, MailProviders::secretNames()) ? \Helper::safePassword((string) $value) : (string) $value;
        }
        $settings['ses_region'] = $settings['ses_region'] ?: 'us-east-1';
        $settings['mailgun_region'] = $settings['mailgun_region'] ?: 'us';

        return $settings;
    }

    /**
     * Saves a change ($patch): refused, says why (by property). Settings the environment sets and
     * the operator's (for others) aren't changed.
     */
    protected function save($patch)
    {
        $images = array_keys(self::IMAGES);
        $settable = array_merge(
            array_diff(self::PROPERTIES, ['id', 'locked', 'sendTestTo', ...array_map(fn ($name) => $name.'Url', $images)]),
            array_map(fn ($name) => $name.'BlobId', $images)
        );
        if (!is_array($patch) || ($patch && array_is_list($patch)) || array_diff(array_keys($patch), $settable)) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $patch), $settable)));
        }
        if (!$this->user->can('operate') && array_intersect(array_keys($patch), self::OPERATOR)) {
            throw new SetError('forbidden', __('Not enough permissions'), array_values(array_intersect(array_keys($patch), self::OPERATOR)));
        }
        foreach (array_keys($patch) as $property) {
            if (DatabaseSettings::lockedByEnv(self::OPTIONS[$property] ?? '')) {
                $note = DatabaseSettings::lockedNote(self::OPTIONS[$property]);
                throw new SetError('invalidProperties', $note, [$property], [$property => $note]);
            }
        }
        // Logs monitoring runs at a frequency: hourly, the first, when there's none yet.
        if (($patch['alertLogs'] ?? null) === true && !array_key_exists('alertLogsPeriod', $patch) && !config('app.alert_logs_period')
            && !DatabaseSettings::lockedByEnv('alert_logs_period')) {
            $patch['alertLogsPeriod'] = self::PERIODS[0];
        }
        $this->validate($patch);

        $restart_workers = false;
        $saved_texts = [];
        foreach ($patch as $property => $value) {
            if (str_ends_with($property, 'BlobId')) {
                $this->saveImage(substr($property, 0, -6), $value);
                continue;
            }
            // A text with its Markdown: saved once.
            $text = preg_replace('/Markdown$/', '', $property);
            if (isset(self::TEXTS[$text])) {
                if (!isset($saved_texts[$text])) {
                    $this->saveText($text, $patch);
                    $saved_texts[$text] = true;
                }
                continue;
            }
            $option = self::OPTIONS[$property] ?? null;
            $value = $this->stored($property, $value);
            if ($property == 'serviceSettings') {
                foreach (MailProviders::SETTINGS as $settings) {
                    foreach ($settings as $name => $secret) {
                        if (!array_key_exists($name, $value) || ($secret && \Helper::isSafePassword($value[$name]))) {
                            continue;
                        }
                        Option::set('mail_'.$name, $secret && $value[$name] !== '' ? encrypt($value[$name]) : $value[$name]);
                    }
                }
            } elseif ($property == 'smtpPassword') {
                if (!\Helper::isSafePassword($value)) {
                    Option::set($option, $value === '' ? '' : encrypt($value));
                }
            } elseif (isset(DatabaseSettings::SETTINGS[$option])) {
                // As before in .env: config holds it too (the next request reads it again).
                $value = DatabaseSettings::optionValue($option, $value);
                if (Option::get($option, null, true, false) !== $value) {
                    Option::set($option, $value);
                    foreach (DatabaseSettings::SETTINGS[$option]['config'] as $key) {
                        config([$key => DatabaseSettings::configValue($option, $value)]);
                    }
                    $restart_workers = true;
                }
            } else {
                Option::set($option, $value);
            }
        }
        // Queue workers read the settings when they start.
        if ($restart_workers) {
            \Helper::queueWorkerRestart();
        }
    }

    /**
     * Appearance's text, in Markdown (…Markdown) or rich text (written before Markdown): its HTML, made
     * safe, and its Markdown (none for rich text).
     */
    protected function saveText($name, array $patch)
    {
        $option = self::TEXTS[$name];
        $markdown = $patch[$name.'Markdown'] ?? null;
        [$html, $markdown] = $markdown !== null ? Markdown::fromInput(['text_markdown' => $markdown], 'text') : [(string) ($patch[$name] ?? ''), null];
        Option::set($option, \Helper::stripDangerousTags($html));
        $markdown === null ? Option::remove($option.'_markdown') : Option::set($option.'_markdown', $markdown);
    }

    /**
     * An uploaded image (Blobs) as Appearance's, or none (null): Tallport's shows.
     */
    protected function saveImage($name, $blob_id)
    {
        $option = self::IMAGES[$name];
        if ($blob_id === null) {
            Option::set($option, Branding::saveImage($option, null, true));

            return;
        }
        $contents = (string) Blobs::get($this->user, $blob_id);
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $path = tempnam(sys_get_temp_dir(), 'branding');
        try {
            file_put_contents($path, $contents);
            Option::set($option, Branding::saveImage($option, new UploadedFile($path, 'image.'.self::IMAGE_TYPES[$type], $type, null, true), false));
        } finally {
            @unlink($path);
        }
        Blobs::delete($this->user, $blob_id);
    }

    /**
     * A setting's value as it's kept.
     */
    protected function stored($property, $value)
    {
        switch ($property) {
            case 'timeFormat':
                return array_search((int) $value, Preferences::TIME_FORMATS, true);
            case 'customNumber':
            case 'alertLogs':
                return $value ? 'true' : 'false';
            case 'userPermissions':
                return array_values(array_map('strval', array_unique($value)));
            case 'sendingMethod':
                return $value == 'phpMail' ? 'mail' : $value;
            case 'smtpEncryption':
                return self::ENCRYPTIONS[$value];
            case 'smtpPort':
                return $value === null ? '' : (string) $value;
            case 'serviceSettings':
                return array_map(fn ($one) => is_scalar($one) ? trim((string) $one) : '', array_intersect_key($value, array_flip(array_merge(...array_map('array_keys', array_values(MailProviders::SETTINGS))))));
            case 'defaultNotifications':
                // A medium left out stays as it is.
                $current = (array) Subscription::getDefaultSubscriptions();
                $events = fn ($name, $medium) => array_values(array_unique(array_key_exists($name, $value) ? $value[$name] : (array) ($current[$medium] ?? [])));

                return [
                    Subscription::MEDIUM_EMAIL   => $events('email', Subscription::MEDIUM_EMAIL),
                    Subscription::MEDIUM_BROWSER => $events('browser', Subscription::MEDIUM_BROWSER),
                ];
            case 'alertLogNames':
                return array_values(array_unique($value));
            case 'css':
            case 'emailCss':
                return Branding::sanitizeCss($value);
            case 'openTracking':
            case 'poweredBy':
            case 'alertFetch':
            case 'retentionEnabled':
            case 'widgetPoweredBy':
                return (bool) $value;
            case 'companyName':
            case 'title':
            case 'alertRecipients':
            case 'mailFrom':
            case 'smtpServer':
            case 'smtpUsername':
                return trim((string) $value);
            default:
                return is_int($value) ? (string) $value : ($value ?? '');
        }
    }

    /**
     * Refused (SetError) when a value isn't one the setting can have, said at the property.
     */
    protected function validate(array $patch)
    {
        $events = array_merge(...array_values(Preferences::EVENTS));
        $rules = [
            'companyName'            => 'string|required|max:60',
            'language'               => 'string|in:'.implode(',', config('app.locales')),
            'timezone'               => 'string|timezone:all',
            'timeFormat'             => 'integer|in:12,24',
            'customNumber'           => 'boolean:strict',
            'nextNumber'             => 'integer|min:1|max:2147483647',
            'userPermissions'        => 'array|list',
            'userPermissions.*'      => 'integer|in:'.implode(',', User::getUserPermissionsList()),
            'customerHistory'        => 'string|in:'.implode(',', self::HISTORIES),
            'userHistory'            => 'string|in:'.implode(',', self::HISTORIES),
            'maxMessageSize'         => 'integer|min:1|max:1024',
            'openTracking'           => 'boolean:strict',
            'customerPhotos'         => 'string|in:'.implode(',', array_merge([CustomerPhotos::NONE], array_keys(CustomerPhotos::SERVICES))),
            'customerPhotoDefault'   => 'nullable|string|in:'.implode(',', array_keys(CustomerPhotos::DEFAULTS)),
            'poweredBy'              => 'boolean:strict',
            'attachmentReminder'     => 'nullable|string|max:2000',
            'mailFrom'               => 'string|required|email',
            'sendingMethod'          => 'string|in:phpMail,sendmail,smtp,'.implode(',', array_keys(MailProviders::SETTINGS)),
            'smtpServer'             => 'nullable|string|max:255|safehost',
            'smtpPort'               => 'nullable|integer|min:1|max:65535',
            'smtpUsername'           => 'nullable|string|max:100',
            'smtpPassword'           => 'nullable|string|max:255',
            'smtpEncryption'         => 'string|in:'.implode(',', array_keys(self::ENCRYPTIONS)),
            'serviceSettings'        => 'array',
            'fetchSchedule'          => 'integer|in:'.implode(',', self::FETCH_SCHEDULES),
            'noreplyAddresses'       => 'nullable|string|max:5000',
            'alertFetch'             => 'boolean:strict',
            'alertFetchPeriod'       => 'integer|min:5|max:10080',
            'alertLogs'              => 'boolean:strict',
            'alertLogNames'          => 'array|list',
            'alertLogNames.*'        => 'string|in:'.implode(',', $this->logs()),
            'alertLogsPeriod'        => 'string|in:'.implode(',', self::PERIODS),
            'fetchErrorsThreshold'   => 'integer|min:1|max:1000',
            'alertRecipients'        => 'nullable|string|max:1000',
            'defaultNotifications'   => 'array',
            'defaultNotifications.*' => 'array|list',
            'defaultNotifications.*.*' => 'integer|in:'.implode(',', $events),
            'retentionEnabled'       => 'boolean:strict',
            'accent'                 => 'string|in:'.implode(',', \FruitUI\Fruit::ACCENTS),
            'title'                  => 'nullable|string|max:100',
            'css'                    => 'nullable|string|max:65535',
            'emailCss'               => 'nullable|string|max:65535',
            'widgetPoweredBy'        => 'boolean:strict',
        ];
        foreach (Retention::CHOICES as $option => $choices) {
            $rules[Str::camel($option)] = 'integer|in:'.implode(',', $choices);
        }
        foreach (array_keys(self::TEXTS) as $name) {
            $rules[$name] = 'nullable|string|max:65535';
            $rules[$name.'Markdown'] = 'nullable|string|max:65535';
        }
        foreach (array_keys(self::IMAGES) as $name) {
            $rules[$name.'BlobId'] = 'nullable|string';
        }
        $property = fn ($name) => explode('.', $name)[0];
        // The rules of what's given; a message says "The value …", shown at its field.
        $given = array_filter($rules, fn ($name) => array_key_exists($property($name), $patch), ARRAY_FILTER_USE_KEY);
        $validator = Validator::make($patch, $given, [], array_fill_keys(array_keys($rules), __('value')));
        $messages = [];
        foreach ($validator->errors()->messages() as $name => $errors) {
            $messages[$property($name)] ??= $errors[0];
        }
        // An image of a type it can be.
        foreach (self::IMAGES as $name => $option) {
            $blob_id = $patch[$name.'BlobId'] ?? null;
            if (is_string($blob_id) && !isset($messages[$name.'BlobId'])) {
                $contents = Blobs::get($this->user, $blob_id);
                $type = $contents === null ? null : (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
                if (!in_array(self::IMAGE_TYPES[$type] ?? null, Branding::IMAGES[$option], true)) {
                    $messages[$name.'BlobId'] = $contents === null ? __('Error occurred') : __('Unsupported file type');
                }
            }
        }
        if (isset($patch['defaultNotifications']) && is_array($patch['defaultNotifications']) && array_diff(array_keys($patch['defaultNotifications']), ['email', 'browser'])) {
            $messages['defaultNotifications'] ??= 'defaultNotifications is {email, browser}.';
        }
        if (!isset($messages['alertRecipients']) && trim((string) ($patch['alertRecipients'] ?? '')) !== '') {
            foreach (array_filter(array_map('trim', explode(',', $patch['alertRecipients']))) as $address) {
                if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    $messages['alertRecipients'] = $address.': '.__('validation.email', ['attribute' => __('value')]);
                    break;
                }
            }
        }
        // SMTP needs its server and port; a sending service its settings (as they'd be saved).
        $method = $patch['sendingMethod'] ?? null;
        if (!$messages && $method !== null && $this->user->can('operate')) {
            $current = $this->object();
            if ($method == 'smtp') {
                foreach (['smtpServer', 'smtpPort'] as $property) {
                    $value = array_key_exists($property, $patch) ? $patch[$property] : $current[$property];
                    if ($value === null || trim((string) $value) === '') {
                        $messages[$property] = __('validation.required', ['attribute' => __('value')]);
                    }
                }
            } elseif (isset(MailProviders::SETTINGS[$method])) {
                $merged = array_merge(MailProviders::systemSettings(), array_filter(
                    array_map(fn ($one) => is_scalar($one) ? (string) $one : '', (array) ($patch['serviceSettings'] ?? [])),
                    fn ($one) => !\Helper::isSafePassword($one)
                ));
                $merged['ses_region'] = ($merged['ses_region'] ?? '') ?: 'us-east-1';
                $merged['mailgun_region'] = ($merged['mailgun_region'] ?? '') ?: 'us';
                $services = Validator::make($merged, MailProviders::rules($method, ''), [], array_fill_keys(array_keys($merged), __('value')));
                foreach ($services->errors()->toArray() as $name => $errors) {
                    $messages['serviceSettings/'.$name] = $errors[0];
                }
            }
        }
        if ($messages) {
            $properties = array_values(array_unique(array_map(fn ($name) => explode('/', $name)[0], array_keys($messages))));
            throw new SetError('invalidProperties', reset($messages), $properties, $messages);
        }
    }
}
