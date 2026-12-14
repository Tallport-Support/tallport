<?php

namespace App\Jmap\Types;

use App\Ai\ChatAgent;
use App\Ai\CustomerContext;
use App\Ai\Errors;
use App\Ai\Settings;
use App\AutoReply\ChannelMessages;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Mailbox;
use Illuminate\Support\Facades\Validator;

/**
 * A mailbox's AI (js/app/mailboxai.js), by the mailbox's ID, for admins; the installation's
 * providers, models and limits are in Settings › AI. Whether the AI is set up (isConfigured), its
 * features, the channels its agent takes new conversations on (agentChannels: each with its label,
 * whether the mailbox has it, whether it's on), its language (empty: the installation's, named in
 * defaultLanguage) and glossary, translating chats and emails (and marking translated replies),
 * and the customer context drafts use (its secret key shown as asterisks). Saved as it changes;
 * until the AI is set up nothing is. testContext asks a customer context URL about a customer.
 * /get comes with what the page offers (choices()).
 */
class MailboxAi extends Type
{
    const PROPERTIES = [
        'id', 'isConfigured', 'features', 'agentChannels', 'language', 'defaultLanguage', 'glossary', 'chatTranslation', 'emailTranslation',
        'translationNote', 'customerContext',
    ];

    const SETTINGS = ['features', 'agentChannels', 'language', 'glossary', 'chatTranslation', 'emailTranslation', 'translationNote', 'customerContext'];

    const CONTEXT = ['url' => 'url', 'secretKey' => 'secret_key', 'signatureHeader' => 'signature_header', 'guidance' => 'guidance'];

    /**
     * How much of a tested answer is shown.
     */
    const TEST_BODY_BYTES = 4096;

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
     * What the page offers: the languages (by their names in the user's), the signature headers,
     * and where the installation's AI is set up.
     */
    public static function choices()
    {
        $languages = [];
        foreach (Settings::displayNames() as $code => $name) {
            $languages[] = ['code' => $code, 'option' => Settings::optionName($code)];
        }

        return ['languages' => $languages, 'signatureHeaders' => CustomerContext::HEADERS, 'setUpUrl' => route('settings', ['section' => 'ai'])];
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
            $response['notCreated'][$creation_id] = (new SetError('forbidden', 'A mailbox\'s AI comes with the mailbox.'))->toArray();
        }
        foreach ($arguments['destroy'] ?? [] as $id) {
            $response['notDestroyed'][(string) $id] = (new SetError('forbidden', 'Turn its features off instead.'))->toArray();
        }
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            try {
                $mailbox = ctype_digit($id) ? Mailbox::find($id) : null;
                if (!$mailbox || !$this->visible($mailbox)) {
                    throw new SetError('notFound');
                }
                if (!is_array($patch) || !$patch || array_is_list($patch) || array_diff(array_keys($patch), self::SETTINGS)) {
                    throw new SetError('invalidProperties', 'Unknown properties.', array_values(array_diff(array_keys((array) $patch), self::SETTINGS)));
                }
                if (!Settings::isConfigured()) {
                    throw new SetError('forbidden', __('AI isn\'t set up yet.'));
                }
                $this->save($mailbox, $patch);
                $response['updated'][$id] = null;
            } catch (SetError $e) {
                $response['notUpdated'][$id] = $e->toArray();
            }
        }

        return $response;
    }

    /**
     * Asks a customer context URL about a customer (mailboxId, email, url, secretKey: asterisks for
     * the saved one, signatureHeader), as drafting would: the answer's HTTP status, size, time,
     * signature and the start of its body; or why not (error).
     */
    public function testContext(array $arguments)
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
            'email' => 'required|string|email|max:191',
            'url'   => 'required|string|url:http,https|max:2048',
        ])->setAttributeNames(['email' => __('Email'), 'url' => __('URL')]);
        if ($validator->fails()) {
            return ['error' => $validator->errors()->first()];
        }
        $secret = (string) ($arguments['secretKey'] ?? '');
        $header = (string) ($arguments['signatureHeader'] ?? '');
        $started = microtime(true);
        try {
            $result = CustomerContext::test($mailbox, $arguments['email'], [
                'url'              => $arguments['url'],
                'secret_key'       => preg_match('/^\*+$/', $secret) ? CustomerContext::settings($mailbox)['secret_key'] : $secret,
                'signature_header' => in_array($header, CustomerContext::HEADERS, true) ? $header : CustomerContext::HEADERS[0],
            ]);
        } catch (\Throwable $e) {
            return ['error' => Errors::message($e, 'Customer context test for mailbox '.$mailbox->id.':')];
        }
        // How long and how much, and the start of a long answer.
        $answer = [
            'httpStatus'      => (int) $result['http_status'],
            'bytes'           => strlen($result['body']),
            'ms'              => (int) round((microtime(true) - $started) * 1000),
            'signatureHeader' => $result['signature_header'],
            'signature'       => $result['signature'],
            'body'            => strlen($result['body']) > self::TEST_BODY_BYTES ? mb_strcut($result['body'], 0, self::TEST_BODY_BYTES).'…' : $result['body'],
            'error'           => null,
        ];
        if ($answer['httpStatus'] < 200 || $answer['httpStatus'] >= 300) {
            $answer['error'] = Errors::message(new \RuntimeException('HTTP '.$answer['httpStatus']), 'Customer context test for mailbox '.$mailbox->id.':');
            $answer['body'] = '';
        }

        return $answer;
    }

    protected function visible(Mailbox $mailbox)
    {
        return $this->user->isAdmin();
    }

    protected function object(Mailbox $mailbox, array $properties)
    {
        $context = CustomerContext::settings($mailbox);
        $on = ChatAgent::channels($mailbox);
        $values = [
            'id'              => fn () => (string) $mailbox->id,
            'isConfigured'    => fn () => (bool) Settings::isConfigured(),
            'features'        => fn () => array_combine(Settings::FEATURES, array_map(fn ($feature) => (bool) Settings::enabled($feature, $mailbox), Settings::FEATURES)),
            'agentChannels'   => fn () => array_values(array_map(fn ($key, $channel) => [
                'key' => $key, 'label' => (string) $channel['label'], 'isSetUp' => (bool) ($channel['has'])($mailbox), 'isOn' => ($channel['has'])($mailbox) && in_array($key, $on, true),
            ], array_keys($channels = array_intersect_key(ChannelMessages::channels(), array_flip(ChatAgent::CHANNELS))), $channels)),
            'language'        => fn () => (string) (((array) \Option::get('aiassistant.mailbox_language', []))[$mailbox->id] ?? ''),
            'defaultLanguage' => fn () => Settings::displayName(Settings::defaultLanguage()),
            'glossary'        => fn () => (string) Settings::glossary($mailbox),
            'chatTranslation' => fn () => (bool) Settings::chatTranslation($mailbox),
            'emailTranslation' => fn () => (bool) Settings::emailTranslation($mailbox),
            'translationNote' => fn () => (bool) Settings::translationNote($mailbox),
            'customerContext' => fn () => [
                'url' => $context['url'], 'secretKey' => (string) \Helper::safePassword($context['secret_key']), 'signatureHeader' => $context['signature_header'],
                'guidance' => $context['guidance'],
            ],
        ];

        return array_map(fn ($value) => $value(), array_intersect_key($values, array_flip(array_merge(['id'], $properties))));
    }

    /**
     * Saves what changed, each in its option keyed by mailbox (removed when empty); refused, says
     * why on its property (customerContext/url for one of the customer context's).
     */
    protected function save(Mailbox $mailbox, array $patch)
    {
        $context = $patch['customerContext'] ?? [];
        if (!is_array($context) || ($context && array_is_list($context)) || array_diff(array_keys($context), array_keys(self::CONTEXT))) {
            throw new SetError('invalidProperties', 'customerContext: url, secretKey, signatureHeader and guidance.', ['customerContext']);
        }
        $features = $patch['features'] ?? [];
        if (!is_array($features) || ($features && array_is_list($features)) || array_diff(array_keys($features), Settings::FEATURES)
            || array_filter($features, fn ($on) => !is_bool($on))) {
            throw new SetError('invalidProperties', 'features: '.implode(', ', Settings::FEATURES).', each on or off.', ['features']);
        }
        if (array_key_exists('agentChannels', $patch) && (!is_array($patch['agentChannels']) || !array_is_list($patch['agentChannels']))) {
            throw new SetError('invalidProperties', 'agentChannels is a list.', ['agentChannels']);
        }
        foreach (['chatTranslation', 'emailTranslation', 'translationNote'] as $name) {
            if (array_key_exists($name, $patch) && !is_bool($patch[$name])) {
                throw new SetError('invalidProperties', $name.' is on or off.', [$name]);
            }
        }
        $data = ['language' => $patch['language'] ?? '', 'glossary' => $patch['glossary'] ?? ''] + array_combine(
            array_map(fn ($name) => 'customerContext/'.$name, array_keys(self::CONTEXT)),
            array_map(fn ($name) => $context[$name] ?? '', array_keys(self::CONTEXT))
        );
        $validator = Validator::make($data, [
            'language'                        => ['nullable', 'string', fn ($attribute, $value, $fail) => $value === '' || $value === null || Settings::isLanguage($value) ? null : $fail(__('validation.in', ['attribute' => __('Language')]))],
            'glossary'                        => 'nullable|string|max:3000',
            'customerContext/url'             => 'nullable|string|url:http,https|max:2048',
            'customerContext/secretKey'       => 'nullable|string|max:255',
            'customerContext/signatureHeader' => 'nullable|in:'.implode(',', CustomerContext::HEADERS),
            'customerContext/guidance'        => 'nullable|string|max:6000',
        ])->setAttributeNames([
            'language' => __('Language'), 'glossary' => __('Glossary'), 'customerContext/url' => __('URL'), 'customerContext/secretKey' => __('Secret Key'),
            'customerContext/signatureHeader' => __('Signature Header'), 'customerContext/guidance' => __('Reply Guidance'),
        ]);
        if ($validator->fails()) {
            $messages = array_map(fn ($errors) => $errors[0], $validator->errors()->messages());
            throw new SetError('invalidProperties', reset($messages), array_keys($messages), $messages);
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
        if ($features) {
            // Those not given stay as they are.
            $set('aiassistant.mailbox_features_off', array_values(array_filter(Settings::FEATURES, fn ($feature) => !($features[$feature] ?? Settings::enabled($feature, $mailbox)))));
        }
        if (array_key_exists('agentChannels', $patch)) {
            $set('aiassistant.mailbox_agent_channels', array_values(array_intersect(ChatAgent::CHANNELS, $patch['agentChannels'])));
        }
        if (array_key_exists('language', $patch)) {
            $set('aiassistant.mailbox_language', (string) $patch['language']);
        }
        if (array_key_exists('glossary', $patch)) {
            $set('aiassistant.translation_glossary', trim((string) $patch['glossary']));
        }
        foreach (['chatTranslation' => 'mailbox_chat_translation', 'emailTranslation' => 'mailbox_email_translation', 'translationNote' => 'mailbox_translation_note'] as $name => $option) {
            if (array_key_exists($name, $patch)) {
                $set('aiassistant.'.$option, $patch[$name] ? 1 : '');
            }
        }
        foreach ($context as $name => $value) {
            $value = trim((string) $value);
            if ($name == 'secretKey') {
                // Asterisks: the saved one stays.
                if (!preg_match('/^\*+$/', $value)) {
                    $set('aiassistant.customer_context_secret_key', $value === '' ? '' : encrypt($value));
                }
                continue;
            }
            $set('aiassistant.customer_context_'.self::CONTEXT[$name], $value);
        }
        \Option::$cache = [];
    }
}
