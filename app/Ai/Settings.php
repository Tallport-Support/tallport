<?php

namespace App\Ai;

/**
 * AI Assistant settings (Manage » Settings » AI Assistant), stored as
 * aiassistant.* options. Languages: an installation default, overridden per
 * mailbox and per user.
 */
class Settings
{
    const DEFAULT_MODEL = 'gpt-4.1-nano';

    const DEFAULT_LANGUAGE = 'en';

    const DEFAULT_DRAFTS_PER_DAY = 50;

    const DEFAULT_TRANSLATIONS_PER_CUSTOMER_HOUR = 60;

    /**
     * Languages for summaries and translations (as the module offered, and
     * one for each language of the interface: fromLocale()).
     */
    const LANGUAGES = [
        'en'         => 'English',
        'az'         => 'Azərbaycan dili',
        'ms-Arab'    => 'Bahasa Melayu (Arab)',
        'ms-Latn'    => 'Bahasa Melayu (Latin)',
        'ca'         => 'Català',
        'cs'         => 'Čeština',
        'de'         => 'Deutsch',
        'es'         => 'Español',
        'fr'         => 'Français',
        'el-monoton' => 'Ελληνικά (μονοτονικό)',
        'el-polyton' => 'Ελληνικά (πολυτονικό)',
        'hr'         => 'Hrvatski',
        'it'         => 'Italiano',
        'hu'         => 'Magyar',
        'mt'         => 'Malti',
        'nl'         => 'Nederlands',
        'no'         => 'Norsk',
        'pl'         => 'Polski',
        'pt-PT'      => 'Português (PT)',
        'pt-BR'      => 'Português (BR)',
        'ro'         => 'Română',
        'sk'         => 'Slovenčina',
        'sl'         => 'Slovenščina',
        'fi'         => 'Suomi',
        'sv'         => 'Svenska',
        'th'         => 'ไทย',
        'tr'         => 'Türkçe',
        'uk'         => 'Українська',
        'vi'         => 'Tiếng Việt',
        'ru'         => 'Русский',
        'kk'         => 'Қазақ тілі',
        'he'         => 'עברית',
        'ja'         => '日本語',
        'ko'         => '한국어',
        'zh-Hans'    => '简体中文',
        'zh-Hant'    => '繁體中文',
    ];

    /**
     * The AI features, each with a primary model and an optional backup (aiassistant.models):
     * tried in turn when one fails (Agents\TallportAgent::prompt()).
     */
    const MODEL_FEATURES = ['summaries', 'translations', 'drafts', 'language'];

    /**
     * The two sets of AI keys (providers, models, the embedding provider, the daily token limit):
     * the installation's own (aiassistant.*), and the one its host provides (aiassistant.host.*,
     * set by the operator, HOSTING.md). The host's is used while it's set up and the installation
     * hasn't chosen its own keys (aiassistant.own_keys); without one, the own, as always.
     */
    const OWN = 'aiassistant.';
    const HOST = 'aiassistant.host.';

    public static function usesHost()
    {
        return !\Option::get('aiassistant.own_keys') && self::isConfigured(self::HOST);
    }

    /**
     * A set (OWN or HOST); null: the one in use.
     */
    public static function set($set = null)
    {
        return $set ?? (self::usesHost() ? self::HOST : self::OWN);
    }

    /**
     * The providers set up (aiassistant.providers): id, provider (a Providers::PRESETS key),
     * api_key (encrypted), base_url, fast_mode (Providers::fastTierOptions(), where the
     * provider has it; off unless switched on). Before there were several: the one provider of the
     * aiassistant.provider, api_key and base_url options.
     */
    public static function providers($set = null)
    {
        $set = self::set($set);
        $providers = \Option::get($set.'providers', null);
        if (!is_array($providers) && $set == self::HOST) {
            $providers = [];
        } elseif (!is_array($providers)) {
            $providers = [
                [
                    'id'       => 'p1',
                    'provider' => \Option::get('aiassistant.provider', 'openai'),
                    'api_key'  => \Option::get('aiassistant.api_key', ''),
                    'base_url' => \Option::get('aiassistant.base_url', ''),
                ],
            ];
        }
        $result = [];
        foreach ($providers as $provider) {
            $id = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($provider['id'] ?? '')));
            if ($id === '' || isset($result[$id])) {
                continue;
            }
            $preset = Providers::normalize($provider['provider'] ?? 'openai');
            $result[$id] = [
                'id'        => $id,
                'provider'  => $preset,
                'api_key'   => (string) ($provider['api_key'] ?? ''),
                'base_url'  => rtrim(trim((string) ($provider['base_url'] ?? '')), '/'),
                'fast_mode' => !empty($provider['fast_mode']) && Providers::hasFastTier($preset),
            ];
        }

        return $result;
    }

    /**
     * Whether a provider can be used: an API key where one is needed.
     */
    public static function providerUsable(array $provider)
    {
        return (string) \Helper::decrypt($provider['api_key']) !== '' || !Providers::PRESETS[$provider['provider']]['requires_api_key'];
    }

    /**
     * The first provider (the one before there were several; embeddings' "same").
     */
    protected static function firstProvider($set = null)
    {
        return array_values(self::providers($set))[0] ?? ['id' => 'p1', 'provider' => 'openai', 'api_key' => '', 'base_url' => '', 'fast_mode' => false];
    }

    public static function provider($set = null)
    {
        return self::firstProvider($set)['provider'];
    }

    public static function apiKey($set = null)
    {
        return (string) \Helper::decrypt(self::firstProvider($set)['api_key']);
    }

    public static function baseUrl($set = null)
    {
        return self::firstProvider($set)['base_url'];
    }

    /**
     * A feature's models as set: ['primary' => [provider id, model], 'backup' => ... or null].
     * Before: the aiassistant.model (translations: aiassistant.translation_model) of the one provider.
     */
    public static function featureModels($feature, $set = null)
    {
        $set = self::set($set);
        $models = (array) (((array) \Option::get($set.'models', []))[$feature] ?? []);
        $first = self::firstProvider($set)['id'];
        $old = ($set == self::OWN ? trim((string) \Option::get('aiassistant.model', '')) : '') ?: self::DEFAULT_MODEL;
        if ($feature == 'translations' && $set == self::OWN) {
            $old = trim((string) \Option::get('aiassistant.translation_model', '')) ?: $old;
        }
        $pick = function ($model) {
            $model = (array) $model;
            $provider = (string) ($model['provider'] ?? '');
            $name = trim((string) ($model['model'] ?? ''));

            return $provider !== '' && $name !== '' ? [$provider, $name] : null;
        };

        return [
            'primary' => $pick($models['primary'] ?? null) ?? [$first, $old],
            'backup'  => $pick($models['backup'] ?? null),
        ];
    }

    /**
     * The models to try for a feature, in turn: [laravel/ai provider name, model], usable ones only.
     */
    public static function attempts($feature)
    {
        $providers = self::providers();
        $attempts = [];
        foreach (array_filter(self::featureModels($feature)) as [$id, $model]) {
            if (isset($providers[$id]) && self::providerUsable($providers[$id])) {
                $attempts[] = [Providers::textName($id), $model];
            }
        }

        return $attempts;
    }

    /**
     * Whether a provider has been set up (an API key where one is needed).
     */
    public static function isConfigured($set = null)
    {
        foreach (self::providers($set) as $provider) {
            if (self::providerUsable($provider)) {
                return true;
            }
        }

        return false;
    }

    public static function embeddingProvider($set = null)
    {
        $set = self::set($set);
        $provider = strtolower(trim((string) \Option::get($set.'documentation.embedding_provider', 'same')));

        return $provider == 'same' || $provider == '' ? self::provider($set) : Providers::normalize($provider);
    }

    public static function embeddingProviderIsSame($set = null)
    {
        $provider = strtolower(trim((string) \Option::get(self::set($set).'documentation.embedding_provider', 'same')));

        return $provider == 'same' || $provider == '';
    }

    public static function embeddingApiKey($set = null)
    {
        $set = self::set($set);
        $key = (string) \Helper::decrypt(\Option::get($set.'documentation.embedding_api_key', ''));

        return $key === '' && self::embeddingProviderIsSame($set) ? self::apiKey($set) : $key;
    }

    public static function embeddingBaseUrl($set = null)
    {
        $set = self::set($set);
        $url = rtrim(trim((string) \Option::get($set.'documentation.embedding_base_url', '')), '/');

        return $url === '' && self::embeddingProviderIsSame($set) ? self::baseUrl($set) : $url;
    }

    public static function embeddingModel($set = null)
    {
        $set = self::set($set);

        return trim((string) \Option::get($set.'documentation.embedding_model', ''))
            ?: (string) Providers::PRESETS[self::embeddingProvider($set)]['embedding_model'];
    }

    public static function embeddingsAvailable($set = null)
    {
        return Providers::supportsEmbeddings(self::embeddingProvider($set));
    }

    public static function chunkSize()
    {
        return max(500, min(20000, (int) \Option::get('aiassistant.documentation.chunk_size', 3000)));
    }

    public static function chunkOverlap()
    {
        return max(0, min(5000, (int) \Option::get('aiassistant.documentation.chunk_overlap', 400)));
    }

    public static function retrievalLimit()
    {
        return max(1, min(20, (int) \Option::get('aiassistant.documentation.retrieval_limit', 5)));
    }

    /**
     * Conversations with more messages than this get a summary.
     */
    public static function summaryThreshold()
    {
        return max(0, min(10, (int) \Option::get('aiassistant.summary_conversation_threshold', 3)));
    }

    /**
     * The language summaries and translations are in: for a user, their own
     * (the language of their interface); else the mailbox's, else the
     * installation's.
     */
    public static function language($mailbox = null, $user = null)
    {
        if ($user) {
            return self::fromLocale($user->getLocale());
        }
        if ($mailbox && self::isLanguage($code = self::mailboxLanguage($mailbox))) {
            return $code;
        }

        return self::defaultLanguage();
    }

    /**
     * The language of an interface locale (config('app.locales')).
     */
    public static function fromLocale($locale)
    {
        $code = ['zh-CN' => 'zh-Hans', 'zh-TW' => 'zh-Hant', 'kz' => 'kk'][$locale] ?? $locale;

        return self::isLanguage($code) ? $code : self::DEFAULT_LANGUAGE;
    }

    /**
     * Whether a user reads a language as it is written: their own, or one of
     * those they need no translation of (users.languages).
     */
    public static function reads($user, $code)
    {
        return $user && $code && ($code === self::language(null, $user) || in_array($code, (array) $user->languages, true));
    }

    public static function defaultLanguage()
    {
        $code = \Option::get('aiassistant.translation_language', self::DEFAULT_LANGUAGE);

        return self::isLanguage($code) ? $code : self::DEFAULT_LANGUAGE;
    }

    public static function mailboxLanguage($mailbox)
    {
        $languages = (array) \Option::get('aiassistant.mailbox_language', []);

        return $languages[$mailbox->id] ?? null;
    }

    /**
     * A language code an AI detected (ISO 639-1, "zh", "zh-hans", "pt-BR"), as one of the
     * languages (zh: Simplified Chinese), or null.
     */
    public static function detectedLanguage($code)
    {
        return \App\AutoReply\AutoReplies::fromLanguageTag((string) $code, array_keys(self::LANGUAGES));
    }

    public static function isLanguage($code)
    {
        return is_string($code) && isset(self::LANGUAGES[$code]);
    }

    public static function languageName($code)
    {
        return self::LANGUAGES[$code] ?? $code;
    }

    /**
     * A language's name in the viewer's language (with PHP's intl; else its
     * own name).
     */
    public static function displayName($code, $locale = null)
    {
        if (class_exists('Locale')) {
            $name = \Locale::getDisplayName($code, str_replace('-', '_', $locale ?: app()->getLocale()));
            if ($name && $name != $code) {
                return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
            }
        }

        return self::languageName($code);
    }

    /**
     * For a list to choose from: the name in the viewer's language, and its
     * own name if that is different.
     */
    public static function optionName($code)
    {
        $name = self::displayName($code);

        return $name == self::languageName($code) ? $name : $name.' ('.self::languageName($code).')';
    }

    /**
     * The languages, code => name in the viewer's language, in alphabetical
     * order.
     */
    public static function displayNames()
    {
        $names = [];
        foreach (array_keys(self::LANGUAGES) as $code) {
            $names[$code] = self::displayName($code);
        }
        if (class_exists('Collator')) {
            (new \Collator(app()->getLocale()))->asort($names);
        } else {
            asort($names);
        }

        return $names;
    }

    /**
     * Features that can be turned off per mailbox (all on by default). closing: App\Ai\Resolved;
     * research: App\Ai\Research.
     */
    const FEATURES = ['summaries', 'translations', 'drafts', 'closing', 'research'];

    public static function enabled($feature, $mailbox)
    {
        if (!$mailbox) {
            return false;
        }
        $off = (array) (((array) \Option::get('aiassistant.mailbox_features_off', []))[$mailbox->id] ?? []);

        return !in_array($feature, $off);
    }

    /**
     * A mailbox's AI Assistant in a word (its row in Settings › Mailboxes and AI Assistant):
     * "On · Dutch" while a feature is on, "Off", or "Not set up" for the installation.
     */
    public static function mailboxSummary($mailbox)
    {
        if (!self::isConfigured()) {
            return __('Not set up');
        }
        $on = self::chatTranslation($mailbox) || self::emailTranslation($mailbox) || ChatAgent::channels($mailbox)
            || collect(self::FEATURES)->contains(fn ($feature) => self::enabled($feature, $mailbox));

        return $on ? __('On').' · '.self::displayName(self::language($mailbox)) : __('Off');
    }

    /**
     * Whether a mailbox's chats are translated both ways: the agent reads and writes in their
     * own language, the customer in theirs (off unless turned on for the mailbox).
     */
    public static function chatTranslation($mailbox)
    {
        return $mailbox && !empty(((array) \Option::get('aiassistant.mailbox_chat_translation', []))[$mailbox->id]);
    }

    /**
     * Whether a mailbox's email conversations are translated both ways, like its chats (off
     * unless turned on for the mailbox).
     */
    public static function emailTranslation($mailbox)
    {
        return $mailbox && !empty(((array) \Option::get('aiassistant.mailbox_email_translation', []))[$mailbox->id]);
    }

    /**
     * A mailbox's terms for translations: kept as they are, or translated a certain way
     * ("server = Server"), one per line.
     */
    public static function glossary($mailbox)
    {
        return $mailbox ? trim((string) (((array) \Option::get('aiassistant.translation_glossary', []))[$mailbox->id] ?? '')) : '';
    }

    /**
     * Whether a mailbox's translated replies (chats and emails) say so, in the customer's language.
     */
    public static function translationNote($mailbox)
    {
        return $mailbox && !empty(((array) \Option::get('aiassistant.mailbox_translation_note', []))[$mailbox->id]);
    }

    /**
     * Tokens each mailbox may use per day (all AI features); 0: no limit.
     */
    public static function dailyTokens($set = null)
    {
        return max(0, (int) \Option::get(self::set($set).'daily_tokens', 0));
    }

    /**
     * Whether a mailbox still has tokens left today; when not, the AI Assistant is
     * unavailable there until tomorrow.
     */
    public static function withinBudget($mailbox)
    {
        $limit = self::dailyTokens();

        return !$limit || !$mailbox || Usage::mailboxToday($mailbox->id) < $limit;
    }

    /**
     * Messages of one customer translated per hour, against floods; 0: no limit.
     */
    public static function translationsPerCustomerHour()
    {
        return max(0, (int) \Option::get('aiassistant.translations_per_customer_hour', self::DEFAULT_TRANSLATIONS_PER_CUSTOMER_HOUR));
    }

    /**
     * Drafts a user may make per day: their own limit, else the
     * installation's. 0 turns drafting off.
     */
    public static function draftsPerDay($user)
    {
        if ($user && $user->ai_drafts_per_day !== null) {
            return max(0, (int) $user->ai_drafts_per_day);
        }

        return max(0, (int) \Option::get('aiassistant.drafts_per_day', self::DEFAULT_DRAFTS_PER_DAY));
    }
}
