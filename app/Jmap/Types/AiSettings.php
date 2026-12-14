<?php

namespace App\Jmap\Types;

use App\Ai\Documents;
use App\Ai\Providers;
use App\Ai\Settings;
use App\Ai\Usage;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Jmap\SetError;
use App\Option;
use Illuminate\Support\Facades\Validator;

/**
 * The installation's AI settings, one object ("singleton"), for admins, as Settings › AI and AI
 * Provided by the Host show them (js/app/aisettings.js). Each set of keys (App\Ai\Settings::OWN, and
 * the host's, HOSTING.md, as host… properties: the operator's, null for others) has its providers
 * (the list as it is: one without an id is added, one left out removed), each feature's primary and
 * backup model (with how its last calls went: …ModelStatus), the documentation's embeddings, and a
 * daily limit of tokens per mailbox. Then whether to use the installation's own keys when the host
 * provides AI (hostProvides), how documentation is split and found, and how conversations use the
 * AI. API keys come as asterisks, which saved again keep them.
 */
class AiSettings extends Type
{
    const ID = 'singleton';

    /**
     * A set of keys' properties: the installation's own as they are, the host's with "host" before them.
     */
    const KEYS = ['providers', 'models', 'embeddingProvider', 'embeddingApiKey', 'embeddingBaseUrl', 'embeddingModel', 'dailyTokens'];

    const HOST_KEYS = ['hostProviders', 'hostModels', 'hostEmbeddingProvider', 'hostEmbeddingApiKey', 'hostEmbeddingBaseUrl', 'hostEmbeddingModel', 'hostDailyTokens'];

    const GENERAL = ['ownKeys', 'chunkSize', 'chunkOverlap', 'retrievalLimit', 'language', 'summaryStart', 'draftsPerDay', 'translationsPerCustomerHour'];

    const PROPERTIES = [
        'id', 'hostProvides', ...self::GENERAL, ...self::KEYS, 'modelStatus', 'embeddingsAvailable',
        ...self::HOST_KEYS, 'hostModelStatus', 'hostEmbeddingsAvailable',
    ];

    /**
     * Each page's properties: get with section (a page's name) gives them.
     */
    const SECTIONS = [
        'ai'      => ['id', 'hostProvides', ...self::GENERAL, ...self::KEYS, 'modelStatus', 'embeddingsAvailable'],
        'ai_host' => ['id', ...self::HOST_KEYS, 'hostModelStatus', 'hostEmbeddingsAvailable'],
    ];

    /**
     * The options of a set's keys, after its prefix (Settings::OWN or HOST).
     */
    const KEY_OPTIONS = [
        'embeddingProvider' => 'documentation.embedding_provider',
        'embeddingApiKey'   => 'documentation.embedding_api_key',
        'embeddingBaseUrl'  => 'documentation.embedding_base_url',
        'embeddingModel'    => 'documentation.embedding_model',
        'dailyTokens'       => 'daily_tokens',
    ];

    /**
     * The other settings' options, and the bounds of those that are numbers (kept within them).
     */
    const OPTIONS = [
        'ownKeys'                     => 'aiassistant.own_keys',
        'chunkSize'                   => 'aiassistant.documentation.chunk_size',
        'chunkOverlap'                => 'aiassistant.documentation.chunk_overlap',
        'retrievalLimit'              => 'aiassistant.documentation.retrieval_limit',
        'language'                    => 'aiassistant.translation_language',
        'summaryStart'                => 'aiassistant.summary_conversation_threshold',
        'draftsPerDay'                => 'aiassistant.drafts_per_day',
        'translationsPerCustomerHour' => 'aiassistant.translations_per_customer_hour',
    ];

    const BOUNDS = [
        'chunkSize'      => [500, 20000],
        'chunkOverlap'   => [0, 5000],
        'retrievalLimit' => [1, 20],
        'summaryStart'   => [0, 10],
    ];

    public function get(array $arguments)
    {
        $this->mayChange();
        $ids = $this->ids($arguments, true);
        $properties = $this->properties(self::section($arguments, self::SECTIONS));
        $object = $this->object();
        $response = $this->found([self::ID => $object], $ids, $properties, $this->state($object));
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
        $response = ['accountId' => Session::ACCOUNT_ID, 'oldState' => $this->state($this->object()), 'updated' => null, 'notUpdated' => null];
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
        \Option::$cache = [];
        $response['newState'] = $this->state($this->object());

        return $response;
    }

    protected function mayChange()
    {
        if (!$this->user->isAdmin()) {
            throw new MethodError('forbidden', __('Not enough permissions'));
        }
    }

    protected function state(array $object)
    {
        return substr(sha1(json_encode($object)), 0, 16);
    }

    protected function object()
    {
        $object = [
            'id'                          => self::ID,
            'hostProvides'                => Settings::isConfigured(Settings::HOST),
            'ownKeys'                     => (bool) Option::get('aiassistant.own_keys'),
            'chunkSize'                   => Settings::chunkSize(),
            'chunkOverlap'                => Settings::chunkOverlap(),
            'retrievalLimit'              => Settings::retrievalLimit(),
            'language'                    => Settings::defaultLanguage(),
            'summaryStart'                => Settings::summaryThreshold(),
            'draftsPerDay'                => Settings::draftsPerDay(null),
            'translationsPerCustomerHour' => Settings::translationsPerCustomerHour(),
        ];
        $object += $this->keys(Settings::OWN);
        $operator = $this->user->isOperator();
        foreach ($this->keys(Settings::HOST) as $property => $value) {
            $object['host'.ucfirst($property)] = $operator ? $value : null;
        }

        return $object;
    }

    /**
     * A set of keys as its properties (without "host").
     */
    protected function keys($set)
    {
        $providers = [];
        foreach (Settings::providers($set) as $provider) {
            $providers[] = [
                'id'       => $provider['id'],
                'provider' => $provider['provider'],
                'apiKey'   => \Helper::safePassword((string) \Helper::decrypt($provider['api_key'])),
                'baseUrl'  => $provider['base_url'],
                'fastMode' => $provider['fast_mode'],
            ];
        }
        $models = [];
        $status = [];
        foreach (Settings::MODEL_FEATURES as $feature) {
            foreach (Settings::featureModels($feature, $set) as $slot => $model) {
                $models[$feature][$slot] = $model ? ['provider' => $model[0], 'model' => $model[1]] : null;
                $calls = $model ? Usage::modelStatus($feature, ...$model) : null;
                $status[$feature][$slot] = $calls ? $calls + ['url' => route('logs.ai', array_filter(['model' => $model[1], 'outcome' => $calls['failing'] ? 'errors' : null]))] : null;
            }
        }

        return [
            'providers'           => $providers,
            'models'              => $models,
            'embeddingProvider'   => Settings::embeddingProviderIsSame($set) ? 'same' : Settings::embeddingProvider($set),
            'embeddingApiKey'     => \Helper::safePassword((string) \Helper::decrypt(Option::get($set.'documentation.embedding_api_key', ''))),
            'embeddingBaseUrl'    => (string) Option::get($set.'documentation.embedding_base_url', ''),
            'embeddingModel'      => (string) Option::get($set.'documentation.embedding_model', ''),
            'dailyTokens'         => Settings::dailyTokens($set),
            'modelStatus'         => $status,
            'embeddingsAvailable' => Settings::embeddingsAvailable($set),
        ];
    }

    protected function choices()
    {
        $presets = [];
        foreach (Providers::PRESETS as $id => $preset) {
            $presets[] = [
                'id'             => $id,
                'name'           => $preset['name'],
                'baseUrl'        => $preset['base_url'],
                'requiresApiKey' => $preset['requires_api_key'],
                'embeddingModel' => $preset['embedding_model'],
                'fastMode'       => Providers::hasFastTier($id) ? Providers::fastTierDescription($id) : null,
            ];
        }

        return [
            'presets'      => $presets,
            'features'     => array_map(null, Settings::MODEL_FEATURES, [__('Summaries'), __('Translations'), __('Drafts'), __('Language Detection')]),
            'languages'    => array_map(fn ($code) => [$code, Settings::optionName($code)], array_keys(Settings::displayNames())),
            'defaultModel' => Settings::DEFAULT_MODEL,
        ];
    }

    protected function save($patch)
    {
        if (!is_array($patch)) {
            throw new SetError('invalidPatch', 'The patch is an object.');
        }
        $settable = [...self::GENERAL, ...self::KEYS, ...self::HOST_KEYS];
        $unknown = array_values(array_diff(array_keys($patch), $settable));
        if ($unknown) {
            throw new SetError('invalidProperties', 'Not settable: '.implode(', ', $unknown), $unknown);
        }
        $host = array_values(array_intersect(array_keys($patch), self::HOST_KEYS));
        if ($host && !$this->user->isOperator()) {
            throw new SetError('forbidden', __('Not enough permissions'), $host);
        }
        $this->validate($patch);

        $fingerprint = Documents::embeddingFingerprint();
        foreach ([Settings::OWN => '', Settings::HOST => 'host'] as $set => $prefix) {
            $name = fn ($property) => $prefix ? $prefix.ucfirst($property) : $property;
            if (array_key_exists($name('providers'), $patch) || array_key_exists($name('models'), $patch)) {
                $providers = array_key_exists($name('providers'), $patch) ? $this->providers($patch[$name('providers')], $set) : array_values(Settings::providers($set));
                Option::set($set.'providers', $providers);
                Option::set($set.'models', $this->models($patch[$name('models')] ?? $this->currentModels($set), $providers));
            }
            foreach (self::KEY_OPTIONS as $property => $option) {
                if (array_key_exists($name($property), $patch)) {
                    $this->store($set.$option, $property, $patch[$name($property)]);
                }
            }
        }
        foreach (self::OPTIONS as $property => $option) {
            if (array_key_exists($property, $patch)) {
                $this->store($option, $property, $patch[$property]);
            }
        }
        \Option::$cache = [];

        if ($fingerprint !== Documents::embeddingFingerprint() && Documents::available()) {
            Documents::queueStale();
        }
    }

    /**
     * Stores a setting as it's kept: numbers within their bounds, addresses without the slash at the
     * end, an embedding provider by its key, an API key encrypted (asterisks keep it).
     */
    protected function store($option, $property, $value)
    {
        if ($property == 'embeddingApiKey') {
            if (is_string($value) && preg_match('/^\*+$/', $value)) {
                return;
            }
            $value = (string) $value === '' ? '' : encrypt((string) $value);
        } elseif ($property == 'embeddingBaseUrl') {
            $value = rtrim(trim((string) $value), '/');
        } elseif ($property == 'embeddingModel') {
            $value = trim((string) $value);
        } elseif ($property == 'embeddingProvider') {
            $value = $value == 'same' ? 'same' : Providers::normalize($value);
        } elseif ($property == 'ownKeys') {
            $value = (bool) $value;
        } elseif (isset(self::BOUNDS[$property])) {
            $value = max(self::BOUNDS[$property][0], min(self::BOUNDS[$property][1], (int) $value));
        }
        if ($value === null) {
            Option::remove($option);
        } else {
            Option::set($option, $value);
        }
    }

    /**
     * The providers as stored: an API key of asterisks keeps the key, one left out goes, one without
     * an id (with the key it needs) gets the next (the host's h1, h2…, apart from the own p1, p2…);
     * the own set keeps at least one, the host's may be emptied.
     */
    protected function providers(array $list, $set)
    {
        $current = Settings::providers($set);
        $letter = $set == Settings::HOST ? 'h' : 'p';
        $providers = [];
        foreach ($list as $provider) {
            $id = (string) ($provider['id'] ?? '');
            $key = (string) ($provider['apiKey'] ?? '');
            $preset = Providers::normalize($provider['provider'] ?? 'openai');
            $entry = [
                'provider'  => $preset,
                'api_key'   => isset($current[$id]) && preg_match('/^\*+$/', $key) ? $current[$id]['api_key'] : ($key === '' ? '' : encrypt($key)),
                'base_url'  => rtrim(trim((string) ($provider['baseUrl'] ?? '')), '/'),
                'fast_mode' => !empty($provider['fastMode']) && Providers::hasFastTier($preset),
            ];
            if (!isset($current[$id])) {
                $id = $letter.(max(array_map(fn ($id) => (int) substr($id, 1), array_merge(array_keys($current), array_keys($providers), [$letter.'0']))) + 1);
            }
            $providers[$id] = ['id' => $id] + $entry;
        }

        return array_values($providers ?: ($set == Settings::HOST ? [] : $current));
    }

    /**
     * The models as set now, as a patch gives them.
     */
    protected function currentModels($set)
    {
        $models = [];
        foreach (Settings::MODEL_FEATURES as $feature) {
            foreach (Settings::featureModels($feature, $set) as $slot => $model) {
                $models[$feature][$slot] = $model ? ['provider' => $model[0], 'model' => $model[1]] : null;
            }
        }

        return $models;
    }

    /**
     * Each feature's models as stored: a primary (on a provider that's set up, else the first),
     * and a backup only when complete.
     */
    protected function models($input, array $providers)
    {
        $ids = array_column($providers, 'id');
        $models = [];
        foreach (Settings::MODEL_FEATURES as $feature) {
            foreach (['primary', 'backup'] as $slot) {
                $model = (array) ($input[$feature][$slot] ?? []);
                $provider = (string) ($model['provider'] ?? '');
                $name = trim((string) ($model['model'] ?? ''));
                if ($slot == 'primary') {
                    $models[$feature][$slot] = [
                        'provider' => in_array($provider, $ids) ? $provider : ($ids[0] ?? ''),
                        'model'    => $name ?: Settings::DEFAULT_MODEL,
                    ];
                } elseif (in_array($provider, $ids) && $name !== '') {
                    $models[$feature][$slot] = ['provider' => $provider, 'model' => $name];
                }
            }
        }

        return $models;
    }

    /**
     * What's wrong with the patch, as an invalidProperties SetError: the message of each property
     * (a provider's field as providers/<id, or "new">/<field>).
     */
    protected function validate(array $patch)
    {
        $messages = [];
        $check = function ($key, $value, $rules) use (&$messages) {
            $validator = Validator::make(['value' => $value], ['value' => $rules]);
            if ($validator->fails()) {
                $messages[$key] = $validator->errors()->first('value');
            }
        };
        $embedding_providers = ['same', ...array_keys(array_filter(Providers::PRESETS, fn ($preset) => $preset['embedding_model']))];
        foreach (['', 'host'] as $prefix) {
            $name = fn ($property) => $prefix ? $prefix.ucfirst($property) : $property;
            if (array_key_exists($name('providers'), $patch)) {
                $list = $patch[$name('providers')];
                if (!is_array($list) || !array_is_list($list)) {
                    $messages[$name('providers')] = __('validation.array', ['attribute' => 'value']);
                } else {
                    foreach ($list as $provider) {
                        if (!is_array($provider)) {
                            $messages[$name('providers')] = __('validation.array', ['attribute' => 'value']);
                            continue;
                        }
                        $key = $name('providers').'/'.((string) ($provider['id'] ?? '') ?: 'new');
                        $check($key.'/provider', strtolower(trim((string) ($provider['provider'] ?? ''))), ['required', 'in:'.implode(',', array_keys(Providers::PRESETS))]);
                        $check($key.'/baseUrl', $provider['baseUrl'] ?? null, ['nullable', 'string', 'url:http,https']);
                        $check($key.'/apiKey', $provider['apiKey'] ?? null, ['nullable', 'string']);
                        $preset = Providers::PRESETS[strtolower(trim((string) ($provider['provider'] ?? '')))] ?? null;
                        if (empty($provider['id']) && $preset && $preset['requires_api_key']) {
                            $check($key.'/apiKey', $provider['apiKey'] ?? null, ['required']);
                        }
                    }
                }
            }
            if (array_key_exists($name('models'), $patch) && !is_array($patch[$name('models')])) {
                $messages[$name('models')] = __('validation.array', ['attribute' => 'value']);
            } elseif (array_key_exists($name('models'), $patch)) {
                foreach ($patch[$name('models')] as $feature => $slots) {
                    foreach ((array) $slots as $slot => $model) {
                        $check($name('models').'/'.$feature.'/'.$slot, is_array($model) ? (string) ($model['model'] ?? '') : $model, ['nullable', 'string', 'max:255']);
                    }
                }
            }
            $rules = [
                'embeddingProvider' => ['required', 'string', 'in:'.implode(',', $embedding_providers)],
                'embeddingApiKey'   => ['nullable', 'string'],
                'embeddingBaseUrl'  => ['nullable', 'string', 'url:http,https'],
                'embeddingModel'    => ['nullable', 'string', 'max:255'],
                'dailyTokens'       => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            ];
            foreach ($rules as $property => $property_rules) {
                if (array_key_exists($name($property), $patch)) {
                    $value = $patch[$name($property)];
                    if (is_string($value) && in_array($property, ['embeddingProvider', 'embeddingBaseUrl'])) {
                        $value = $property == 'embeddingProvider' ? strtolower(trim($value)) : trim($value);
                    }
                    $check($name($property), $value, $property_rules);
                }
            }
        }
        $rules = [
            'ownKeys'                     => ['required', 'boolean'],
            'chunkSize'                   => ['required', 'integer'],
            'chunkOverlap'                => ['required', 'integer'],
            'retrievalLimit'              => ['required', 'integer'],
            'summaryStart'                => ['required', 'integer'],
            'language'                    => ['required', 'string', 'in:'.implode(',', array_keys(Settings::LANGUAGES))],
            'draftsPerDay'                => ['nullable', 'integer', 'min:0', 'max:10000'],
            'translationsPerCustomerHour' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ];
        foreach ($rules as $property => $property_rules) {
            if (array_key_exists($property, $patch)) {
                $check($property, $patch[$property], $property_rules);
            }
        }
        if ($messages) {
            $properties = array_values(array_unique(array_map(fn ($key) => explode('/', $key)[0], array_keys($messages))));
            throw new SetError('invalidProperties', implode(' ', $messages), $properties, $messages);
        }
    }
}
