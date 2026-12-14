<?php

namespace App\Jmap\Types;

use App\Ai\Settings as Ai;
use App\AutoReply\ChannelMessages;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use App\MailboxAutoReply;
use App\Misc\EditorVars;
use App\Misc\Markdown;
use Illuminate\Support\Facades\Validator;

/**
 * A mailbox's automatic messages for all its channels (App\AutoReply\ChannelMessages,
 * js/app/mailboxmessages.js), by the mailbox's ID, for those who may change its auto reply: its
 * greeting (Built-in, its own or none) and its auto reply (on or off), each in languages, with
 * each channel's choice (the mailbox's, its own or none). Texts are by language, "default" first:
 * a chat's plain text, an email's subject and message (HTML, and its Markdown when written in
 * it). set saves a page's as a whole (greeting or autoReply), saying which version of which
 * group it refused (messages: "greeting/<group>/<language>", "/subject" for a subject; the group
 * "mailbox" or a channel's key); translate turns a default into other languages for the page.
 * /get comes with what the pages offer (choices()).
 */
class AutomaticMessages extends Type
{
    const PROPERTIES = ['id', 'greeting', 'autoReply', 'canTranslate'];

    const FORMATS = ['html', 'markdown', 'text'];

    /**
     * Length of a chat's text (greeting or auto reply), in characters.
     */
    const MAX_TEXT = 1000;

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
     * What the Greeting and Auto Reply pages offer: the languages a version can be in (by their
     * names in the user's language) and the editor's variables (no user's: no one writes them).
     */
    public static function choices()
    {
        $languages = [];
        foreach (Ai::displayNames() as $code => $name) {
            $languages[] = ['code' => $code, 'name' => $name, 'option' => Ai::optionName($code)];
        }

        return ['languages' => $languages, 'editorVars' => EditorVars::menu(['user.'])];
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
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s automatic messages come with the mailbox.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'Turn them off instead.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), ['greeting', 'autoReply'])) {
                    throw new SetError('invalidProperties', 'Only greeting and autoReply.', array_values(array_diff(array_keys((array) $patch), ['greeting', 'autoReply'])));
                }
                $settings = ChannelMessages::settings($mailbox);
                $greeting = isset($patch['greeting']) ? $this->greetingChange($mailbox, $patch['greeting'], $settings) : null;
                $auto_reply = isset($patch['autoReply']) ? $this->autoReplyChange($mailbox, $patch['autoReply'], $settings) : null;
                if ($greeting) {
                    $settings = $greeting;
                }
                if ($auto_reply) {
                    $settings = $this->saveAutoReply($mailbox, $auto_reply, $settings);
                }
                ChannelMessages::saveSettings($mailbox, $settings);
                if ($greeting) {
                    // The bot's description in its empty chat.
                    \App\Telegram\Telegram::syncDescriptionLater($mailbox);
                }
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Translate from Default (mailboxId, message, subject for an email's, format: html, markdown
     * or text, languages): the default in each language, for the page to fill in; or why not (error).
     */
    public function translate(array $arguments)
    {
        $id = $arguments['mailboxId'] ?? null;
        $mailbox = is_string($id) && ctype_digit($id) ? Mailbox::find($id) : null;
        if (!$mailbox) {
            throw new MethodError('invalidArguments', __('Mailbox not found'));
        }
        if (!$this->visible($mailbox)) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
        $validator = Validator::make($arguments, [
            'message'     => 'required|string|max:20000',
            'subject'     => 'nullable|string|max:255',
            'format'      => 'required|in:'.implode(',', self::FORMATS),
            'languages'   => 'required|array|list|max:10',
            'languages.*' => 'in:'.implode(',', array_keys(Ai::LANGUAGES)),
        ]);
        if ($validator->fails()) {
            throw new MethodError('invalidArguments', $validator->errors()->first());
        }
        if (!self::canTranslate($mailbox)) {
            return ['translations' => null, 'error' => __('The AI Assistant isn’t available for this mailbox.')];
        }
        $subject = isset($arguments['subject']) && $arguments['subject'] !== '' ? $arguments['subject'] : null;
        $translations = [];
        foreach (array_unique($arguments['languages']) as $language) {
            try {
                $answer = (new \App\Ai\Agents\MessageTranslator($language, $arguments['format'], $subject !== null))
                    ->recordFor(\App\Ai\Usage::FEATURE_TRANSLATION, null, $mailbox->id, $this->user->id)
                    ->prompt(implode("\n\n", array_filter([
                        \App\Ai\Agents\TallportAgent::glossary($mailbox),
                        $subject !== null ? \App\Ai\Agents\TallportAgent::data('subject', $subject) : '',
                        \App\Ai\Agents\TallportAgent::data('message', $arguments['message']),
                    ])));
            } catch (\Throwable $e) {
                \Helper::logException($e, '[Automatic Messages] Not translated (mailbox '.$mailbox->id.'):');

                return ['translations' => null, 'error' => __('The translation failed. Try again later.')];
            }
            $translations[$language] = ['message' => \App\Ai\Agents\MessageTranslator::lineBreaks((string) $answer['message'], $arguments['message'])]
                + ($subject !== null ? ['subject' => \App\Ai\Agents\MessageTranslator::lineBreaks((string) ($answer['subject'] ?? ''), $subject)] : []);
        }

        return ['translations' => $translations, 'error' => null];
    }

    /**
     * Whether Translate from Default is offered: the AI Assistant translates for the mailbox.
     */
    public static function canTranslate(Mailbox $mailbox)
    {
        return Ai::isConfigured() && Ai::enabled('translations', $mailbox) && Ai::withinBudget($mailbox);
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->can('updateAutoReply', $mailbox);
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $values = [
            'id'           => fn () => (string) $mailbox->id,
            'greeting'     => fn () => $this->greeting($mailbox),
            'autoReply'    => fn () => $this->autoReply($mailbox),
            'canTranslate' => fn () => self::canTranslate($mailbox),
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * The greeting: the mailbox's (mode: tallport, own or off) and each channel's that can greet.
     */
    protected function greeting(Mailbox $mailbox)
    {
        $settings = ChannelMessages::settings($mailbox);
        $channels = [];
        foreach (ChannelMessages::forMailbox($mailbox, true) as $key => $channel) {
            $own = $settings['channels'][$key][ChannelMessages::GREETING] ?? ['mode' => ChannelMessages::MAILBOX, 'texts' => []];
            $channels[] = ['key' => (string) $key, 'label' => (string) $channel['label'], 'mode' => $own['mode'], 'texts' => $this->texts($own['texts'], false)];
        }

        return ['mode' => $settings['greeting']['mode'], 'texts' => $this->texts($settings['greeting']['texts'], false), 'channels' => $channels];
    }

    /**
     * The auto reply: the mailbox's (on or off; with subjects when it has email) and each channel's.
     */
    protected function autoReply(Mailbox $mailbox)
    {
        $settings = ChannelMessages::settings($mailbox);
        $texts = ['' => ['subject' => $mailbox->auto_reply_subject ?: 'Re: {%subject%}', 'message' => $mailbox->auto_reply_message, 'message_markdown' => $mailbox->auto_reply_message_markdown]];
        foreach (\App\AutoReply\AutoReplies::versions($mailbox) as $language => $version) {
            $texts[$language] = ['subject' => $version->subject, 'message' => $version->message, 'message_markdown' => $version->message_markdown];
        }
        $channels = [];
        foreach (ChannelMessages::forMailbox($mailbox) as $key => $channel) {
            $own = $settings['channels'][$key][ChannelMessages::AUTO_REPLY] ?? ['mode' => ChannelMessages::MAILBOX, 'texts' => []];
            $channels[] = ['key' => (string) $key, 'label' => (string) $channel['label'], 'isEmail' => $key == 'email', 'mode' => $own['mode'], 'texts' => $this->texts($own['texts'], $key == 'email')];
        }

        return ['isEnabled' => (bool) $mailbox->auto_reply_enabled, 'hasSubject' => $mailbox->hasEmail(), 'texts' => $this->texts($texts, true), 'channels' => $channels];
    }

    /**
     * Saved texts as the page has them, "default" first: plain text, or an email's subject and
     * message (and its Markdown, isMarkdown when it's edited in Markdown).
     */
    protected function texts(array $texts, $email)
    {
        $result = ['default' => $email ? ['subject' => '', 'message' => '', 'messageMarkdown' => null, 'isMarkdown' => true] : ''];
        foreach ($texts as $language => $text) {
            if ($email) {
                $text = (array) $text + ['subject' => '', 'message' => '', 'message_markdown' => null];
                $text = ['subject' => (string) $text['subject'], 'message' => (string) $text['message'], 'messageMarkdown' => $text['message_markdown'],
                    'isMarkdown' => Markdown::isMarkdown($text['message_markdown'], $text['message'])];
            }
            $result[$language === '' ? 'default' : (string) $language] = $email ? $text : (string) $text;
        }

        return $result;
    }

    /**
     * The greeting as changed (mode, texts, channels by key: mode and texts), checked as a whole:
     * the settings to save.
     */
    protected function greetingChange(Mailbox $mailbox, $change, array $settings)
    {
        $channels = array_keys(ChannelMessages::forMailbox($mailbox, true));
        $groups = $this->groups($change, 'greeting', $channels, [ChannelMessages::TALLPORT, ChannelMessages::OWN, ChannelMessages::OFF]);
        $rules = [];
        foreach ($groups as $group => $values) {
            $current = $group == 'mailbox' ? $settings['greeting'] : ($settings['channels'][$group][ChannelMessages::GREETING] ?? ['mode' => ChannelMessages::MAILBOX, 'texts' => []]);
            $groups[$group] = ['mode' => $values['mode'] ?? $current['mode'], 'texts' => $this->postedTexts($values['texts'] ?? null, 'greeting', false) ?? $current['texts']];
            if ($groups[$group]['mode'] == ChannelMessages::OWN) {
                $this->textRules($groups[$group]['texts'], $group, false, false, $rules);
            }
        }
        $this->check('greeting', $groups, $rules);

        if (isset($groups['mailbox'])) {
            $settings['greeting'] = $groups['mailbox'];
        }
        foreach (array_diff_key($groups, ['mailbox' => true]) as $key => $values) {
            $settings['channels'][$key][ChannelMessages::GREETING] = $values;
        }

        return $settings;
    }

    /**
     * The auto reply as changed (isEnabled, texts, channels by key: mode and texts), checked as a
     * whole: while it's off, the mailbox's versions aren't changed and nothing is required.
     */
    protected function autoReplyChange(Mailbox $mailbox, $change, array $settings)
    {
        if (!is_array($change) || array_is_list($change) || array_diff(array_keys($change), ['isEnabled', 'texts', 'channels'])
            || (array_key_exists('isEnabled', $change) && !is_bool($change['isEnabled']))) {
            throw new SetError('invalidProperties', 'autoReply: isEnabled (a boolean), texts and channels.', ['autoReply']);
        }
        $enabled = $change['isEnabled'] ?? (bool) $mailbox->auto_reply_enabled;
        $channels = array_keys(ChannelMessages::forMailbox($mailbox));
        $groups = $this->groups(array_diff_key($change, ['isEnabled' => true]), 'autoReply', $channels, null);
        $rules = [];
        foreach ($groups as $group => $values) {
            if ($group == 'mailbox') {
                // While it's off, its versions stay as they are.
                $groups[$group] = ['texts' => $enabled ? $this->postedTexts($values['texts'] ?? null, 'autoReply', true) : null];
                if ($groups[$group]['texts'] !== null) {
                    $this->textRules($groups[$group]['texts'], $group, true, $mailbox->hasEmail(), $rules);
                }
                continue;
            }
            $current = $settings['channels'][$group][ChannelMessages::AUTO_REPLY] ?? ['mode' => ChannelMessages::MAILBOX, 'texts' => []];
            $groups[$group] = ['mode' => $values['mode'] ?? $current['mode'], 'texts' => $this->postedTexts($values['texts'] ?? null, 'autoReply', $group == 'email') ?? $current['texts']];
            if ($enabled && $groups[$group]['mode'] == ChannelMessages::OWN) {
                $this->textRules($groups[$group]['texts'], $group, $group == 'email', true, $rules);
            }
        }
        $this->check('autoReply', $groups, $rules);

        return ['enabled' => $enabled, 'groups' => $groups];
    }

    /**
     * Saves the auto reply: the mailbox's (its columns, and its versions in other languages) and
     * the channels' choices; the settings to save.
     */
    protected function saveAutoReply(Mailbox $mailbox, array $change, array $settings)
    {
        $mailbox->auto_reply_enabled = $change['enabled'];
        $texts = $change['groups']['mailbox']['texts'] ?? null;
        if ($texts !== null) {
            // Without email, the page has no subjects: they stay as they are (a new version takes Default's).
            $default = $texts[''] ?? ['subject' => null, 'message' => '', 'message_markdown' => null];
            $mailbox->auto_reply_subject = mb_substr($default['subject'] ?? ($mailbox->auto_reply_subject ?: 'Re: {%subject%}'), 0, 128);
            $mailbox->auto_reply_message = $default['message'];
            $mailbox->auto_reply_message_markdown = $default['message_markdown'];
        }
        $mailbox->save();
        if ($texts !== null) {
            $versions = array_diff_key($texts, ['' => true]);
            MailboxAutoReply::where('mailbox_id', $mailbox->id)->whereNotIn('language', array_keys($versions) ?: [''])->delete();
            foreach ($versions as $language => $text) {
                $version = MailboxAutoReply::firstOrNew(['mailbox_id' => $mailbox->id, 'language' => $language]);
                // Used once it has a text.
                $version->enabled = trim(str_replace('&nbsp;', ' ', strip_tags($text['message'], '<img>'))) !== '';
                $version->subject = $text['subject'] ?? ($version->exists ? $version->subject : $mailbox->auto_reply_subject);
                $version->message = $text['message'];
                $version->message_markdown = $text['message_markdown'];
                $version->save();
            }
        }
        foreach (array_diff_key($change['groups'], ['mailbox' => true]) as $key => $values) {
            $settings['channels'][$key][ChannelMessages::AUTO_REPLY] = $values;
        }

        return $settings;
    }

    /**
     * A page's groups as changed: the mailbox's (its mode, one of $modes; null: it has none, only
     * texts) and the channels' given (those the mailbox has; mode mailbox, own or off).
     */
    protected function groups($change, $kind, array $channels, ?array $modes)
    {
        if (!is_array($change) || ($change && array_is_list($change))) {
            throw new SetError('invalidProperties', $kind.' is an object.', [$kind]);
        }
        if (array_diff(array_keys($change), ['mode', 'texts', 'channels']) || ($modes === null && array_key_exists('mode', $change))) {
            throw new SetError('invalidProperties', $kind.': '.($modes === null ? '' : 'mode, ').'texts and channels.', [$kind]);
        }
        $groups = [];
        if (array_key_exists('mode', $change) || array_key_exists('texts', $change)) {
            if (array_key_exists('mode', $change) && !in_array($change['mode'], (array) $modes, true)) {
                throw new SetError('invalidProperties', $kind.': mode is one of '.implode(', ', (array) $modes).'.', [$kind]);
            }
            $groups['mailbox'] = array_intersect_key($change, ['mode' => true, 'texts' => true]);
        }
        $given = $change['channels'] ?? [];
        if (!is_array($given) || ($given && array_is_list($given))) {
            throw new SetError('invalidProperties', $kind.': channels is an object.', [$kind]);
        }
        foreach ($given as $key => $values) {
            if (!in_array($key, $channels, true)) {
                continue;
            }
            if (!is_array($values) || (array_key_exists('mode', $values) && !in_array($values['mode'], [ChannelMessages::MAILBOX, ChannelMessages::OWN, ChannelMessages::OFF], true))) {
                throw new SetError('invalidProperties', $kind.': a channel\'s mode is mailbox, own or off.', [$kind]);
            }
            $groups[$key] = array_intersect_key($values, ['mode' => true, 'texts' => true]);
        }

        return $groups;
    }

    /**
     * A group's texts as given, by language ('' the default, first; unknown languages left out):
     * plain text (trimmed), or an email's subject (null when not given) and message (HTML, or
     * messageMarkdown and the HTML made from it). Null when none were given.
     */
    protected function postedTexts($texts, $kind, $email)
    {
        if ($texts === null) {
            return null;
        }
        if (!is_array($texts) || ($texts && array_is_list($texts))) {
            throw new SetError('invalidProperties', $kind.': texts are by language.', [$kind]);
        }
        $result = [];
        foreach ($texts as $language => $text) {
            $language = $language === 'default' ? '' : (string) $language;
            if ($language !== '' && !isset(Ai::LANGUAGES[$language])) {
                continue;
            }
            if ($email) {
                $text = is_array($text) ? $text : [];
                $input = array_key_exists('messageMarkdown', $text) && $text['messageMarkdown'] !== null
                    ? ['message_markdown' => (string) $text['messageMarkdown']] : ['message' => (string) ($text['message'] ?? '')];
                [$html, $markdown] = Markdown::fromInput($input, 'message');
                $result[$language] = [
                    'subject'          => array_key_exists('subject', $text) && $text['subject'] !== null ? mb_substr(trim((string) $text['subject']), 0, 255) : null,
                    'message'          => \Helper::stripDangerousTags(\Helper::purifyHtml($html)),
                    'message_markdown' => $markdown,
                ];
            } else {
                $result[$language] = mb_substr(trim(is_string($text) ? $text : ''), 0, self::MAX_TEXT);
            }
        }
        $default = array_key_exists('', $result) ? ['' => $result['']] : [];

        return $default + array_diff_key($result, ['' => true]);
    }

    /**
     * Every version of a group is needed: its text, and an email's subject (when it has them).
     */
    protected function textRules(array $texts, $group, $email, $subjects, array &$rules)
    {
        foreach (array_keys(['' => true] + $texts) as $language) {
            $field = $group.'.'.($language === '' ? 'default' : $language);
            if ($email && $subjects) {
                // The mailbox's default subject: its column's length.
                $rules[$field.'.subject'] = 'required|string|max:'.($group == 'mailbox' && $language === '' ? 128 : 255);
            }
            $rules[$field.'.message'] = 'required|string';
        }
    }

    /**
     * The groups' texts checked by their words (an email's message without its tags): refused,
     * with each version's reason ("<kind>/<group>/<language>", "/subject" for its subject).
     */
    protected function check($kind, array $groups, array $rules)
    {
        if (!$rules) {
            return;
        }
        $data = [];
        $names = [];
        foreach ($groups as $group => $values) {
            foreach ((array) ($values['texts'] ?? []) as $language => $text) {
                $field = $group.'.'.($language === '' ? 'default' : $language);
                $data[$group][$language === '' ? 'default' : $language] = is_array($text)
                    ? ['subject' => $text['subject'], 'message' => trim(str_replace('&nbsp;', ' ', strip_tags($text['message'], '<img>')))]
                    : ['message' => $text];
                $names[$field.'.subject'] = __('Subject');
                $names[$field.'.message'] = __('Message');
            }
        }
        $validator = Validator::make($data, $rules)->setAttributeNames($names);
        if ($validator->fails()) {
            $messages = [];
            foreach ($validator->errors()->messages() as $field => $errors) {
                [$group, $language, $part] = explode('.', $field);
                $messages[$kind.'/'.$group.'/'.$language.($part == 'subject' ? '/subject' : '')] = $errors[0];
            }
            throw new SetError('invalidProperties', reset($messages), [$kind], $messages);
        }
    }
}
