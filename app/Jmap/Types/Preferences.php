<?php

namespace App\Jmap\Types;

use App\Ai\Settings;
use App\Conversation;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Misc\Branding;
use App\Subscription;
use App\User;
use Illuminate\Support\Facades\Validator;

/**
 * The signed-in user's own settings, one object ("singleton"), as Preferences and Notifications
 * show them (js/app/preferences.js): language, timezone and time format, keyboard shortcuts, how
 * replies go, the languages not translated, the accent, and when they're notified by email and in
 * the browser. Nobody sets another person's. Preferences/get also gives the choices.
 */
class Preferences extends Type
{
    const PROPERTIES = [
        'id', 'language', 'timezone', 'timeFormat', 'keyboardShortcuts', 'replyStatus', 'replyEditor', 'stayInConversation',
        'untranslatedLanguages', 'accent', 'notifications',
    ];

    const ID = 'singleton';

    const TIME_FORMATS = [User::TIME_FORMAT_12 => 12, User::TIME_FORMAT_24 => 24];

    const REPLY_STATUSES = [Conversation::STATUS_ACTIVE => 'active', Conversation::STATUS_PENDING => 'pending', Conversation::STATUS_CLOSED => 'closed'];

    const MEDIUMS = [Subscription::MEDIUM_EMAIL => 'email', Subscription::MEDIUM_BROWSER => 'browser'];

    /**
     * What one is notified of, in the table's groups: in general, a customer's reply, a colleague's.
     */
    const EVENTS = [
        'general' => [
            Subscription::EVENT_NEW_CONVERSATION, Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_CONVERSATION_ASSIGNED,
            Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED,
        ],
        'customerReplied' => [
            Subscription::EVENT_CUSTOMER_REPLIED_TO_UNASSIGNED, Subscription::EVENT_CUSTOMER_REPLIED_TO_MY, Subscription::EVENT_CUSTOMER_REPLIED_TO_ASSIGNED,
        ],
        'userReplied' => [
            Subscription::EVENT_USER_REPLIED_TO_UNASSIGNED, Subscription::EVENT_USER_REPLIED_TO_MY, Subscription::EVENT_USER_REPLIED_TO_ASSIGNED,
        ],
    ];

    public function get(array $arguments)
    {
        $ids = $this->ids($arguments, true);
        $properties = $this->properties($arguments);
        $object = $this->object();
        $response = $this->found([self::ID => $object], $ids, $properties, substr(sha1(json_encode($object)), 0, 16));
        $response['choices'] = $this->choices();

        return $response;
    }

    public function set(array $arguments)
    {
        $update = $arguments['update'] ?? [];
        if (!is_array($update) || ($update && array_is_list($update))) {
            throw new MethodError('invalidArguments', 'update is an object.');
        }
        $response = ['accountId' => Session::ACCOUNT_ID, 'created' => null, 'updated' => null, 'destroyed' => null, 'notCreated' => null, 'notUpdated' => null, 'notDestroyed' => null];
        // There is one, always.
        foreach (array_keys($arguments['create'] ?? []) as $creation_id) {
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'There is one, always.'))->toArray();
        }
        foreach ((array) ($arguments['destroy'] ?? []) as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'There is one, always.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            try {
                if ((string) $id !== self::ID) {
                    throw new SetError('notFound');
                }
                $this->update(is_array($patch) ? $patch : []);
                $response['updated'][self::ID] = null;
            } catch (SetError $e) {
                $response['notUpdated'][(string) $id] = $e->toArray();
            }
        }

        return $response;
    }

    protected function object()
    {
        $user = $this->user;
        $notifications = array_fill_keys(self::MEDIUMS, []);
        foreach ($user->subscriptions()->whereIn('medium', array_keys(self::MEDIUMS))->orderBy('event')->get(['medium', 'event']) as $subscription) {
            $notifications[self::MEDIUMS[$subscription->medium]][] = (int) $subscription->event;
        }

        return [
            'id'                    => self::ID,
            'language'              => $user->getLocale(),
            'timezone'              => (string) $user->timezone,
            'timeFormat'            => $user->time_format == User::TIME_FORMAT_12 ? 12 : 24,
            'keyboardShortcuts'     => $user->hasKeyboardShortcuts(),
            'replyStatus'           => self::REPLY_STATUSES[$user->replyStatus()] ?? 'pending',
            'replyEditor'           => $user->markdown_replies ? 'markdown' : 'rich',
            'stayInConversation'    => (bool) $user->stay_in_conversation,
            'untranslatedLanguages' => array_values((array) $user->languages),
            // null: the installation's (Settings › Appearance).
            'accent'                => in_array($user->accent, \FruitUI\Fruit::ACCENTS, true) ? $user->accent : null,
            'notifications'         => $notifications,
        ];
    }

    /**
     * What each setting can be, named in the user's language: [value, name].
     */
    protected function choices()
    {
        $pairs = fn (array $names) => array_map(fn ($value, $name) => [(string) $value, $name], array_keys($names), $names);

        return [
            'languages'             => array_map(fn ($locale) => [$locale, \Helper::getLocaleData($locale)['name'] ?? $locale], config('app.locales')),
            // A value starting with --SEPARATOR is a line between groups.
            'timezones'             => $pairs(require resource_path('data/timezones.php')),
            'replyStatuses'         => array_map(fn ($status, $value) => [$value, Conversation::statusCodeToName($status)], array_keys(self::REPLY_STATUSES), self::REPLY_STATUSES),
            'untranslatedLanguages' => array_map(fn ($code) => [$code, Settings::optionName($code)], array_keys(Settings::displayNames())),
            'accents'               => \FruitUI\Fruit::ACCENTS,
            'installationAccent'    => Branding::accent(),
            'events'                => self::EVENTS,
        ];
    }

    protected function update(array $patch)
    {
        if (!$patch || ($unknown = array_diff(array_keys($patch), array_slice(self::PROPERTIES, 1)))) {
            throw new SetError('invalidProperties', 'Unknown properties.', array_values($unknown ?? []));
        }
        $validator = Validator::make($patch, array_intersect_key([
            'language'                => ['required', 'string', \Illuminate\Validation\Rule::in(config('app.locales'))],
            'timezone'                => ['required', 'string', \Illuminate\Validation\Rule::in(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC))],
            'timeFormat'              => ['required', 'integer', \Illuminate\Validation\Rule::in([12, 24])],
            'keyboardShortcuts'       => 'required|boolean:strict',
            'replyStatus'             => ['required', 'string', \Illuminate\Validation\Rule::in(self::REPLY_STATUSES)],
            'replyEditor'             => ['required', 'string', \Illuminate\Validation\Rule::in(['rich', 'markdown'])],
            'stayInConversation'      => 'required|boolean:strict',
            'untranslatedLanguages'   => 'present|array|list',
            'untranslatedLanguages.*' => ['string', \Illuminate\Validation\Rule::in(array_keys(Settings::LANGUAGES))],
            'accent'                  => ['nullable', 'string', \Illuminate\Validation\Rule::in(\FruitUI\Fruit::ACCENTS)],
            'notifications'           => 'required|array',
        ], $patch + ['untranslatedLanguages.*' => null]));
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->toArray() as $key => $errors) {
                $messages[explode('.', $key)[0]] ??= $errors[0];
            }
            throw new SetError('invalidProperties', implode(' ', $messages), array_keys($messages), $messages);
        }
        $notifications = isset($patch['notifications']) ? $this->notifications($patch['notifications']) : null;

        $user = $this->user;
        foreach ($patch as $property => $value) {
            switch ($property) {
                case 'language':
                    $user->locale = $value;
                    // Used right away (Localize middleware); the page reloads in it.
                    session()->put('user_locale', $value);
                    \Helper::setLocale($value);
                    break;
                case 'timezone':
                    $user->timezone = $value;
                    break;
                case 'timeFormat':
                    $user->time_format = array_search($value, self::TIME_FORMATS);
                    break;
                case 'keyboardShortcuts':
                    $user->keyboard_shortcuts = $value;
                    break;
                case 'replyStatus':
                    $user->reply_status = array_search($value, self::REPLY_STATUSES);
                    break;
                case 'replyEditor':
                    $user->markdown_replies = $value == 'markdown';
                    break;
                case 'stayInConversation':
                    $user->stay_in_conversation = $value;
                    break;
                case 'untranslatedLanguages':
                    $user->languages = array_values(array_unique($value)) ?: null;
                    break;
                case 'accent':
                    $user->accent = $value;
                    break;
            }
        }
        $user->save();

        // Each medium given replaces what it had; the others (modules') stay.
        foreach ($notifications ?? [] as $medium => $events) {
            Subscription::where('user_id', $user->id)->where('medium', $medium)->delete();
            Subscription::insert(array_map(fn ($event) => ['user_id' => $user->id, 'medium' => $medium, 'event' => $event], $events));
        }
    }

    /**
     * The notifications given ({email: [event], browser: [event]}), by medium; known events only.
     */
    protected function notifications(array $given)
    {
        $events = array_merge(...array_values(self::EVENTS));
        $notifications = [];
        foreach ($given as $name => $chosen) {
            $medium = array_search($name, self::MEDIUMS, true);
            if ($medium === false || !is_array($chosen) || !array_is_list($chosen) || array_diff($chosen, $events) || array_filter($chosen, fn ($event) => !is_int($event))) {
                throw new SetError('invalidProperties', 'notifications is {email: [event], browser: [event]}, of the events in choices.', ['notifications']);
            }
            $notifications[$medium] = array_values(array_unique($chosen));
        }

        return $notifications;
    }
}
