<?php

namespace App\Http\Controllers;

use App\Option;
use Validator;

class SettingsController extends Controller
{
    /**
     * Sections drawn in the browser (js/app/appsettings.js and aisettings.js, App\Jmap\Types\AppSettings
     * and AiSettings), saved with the API.
     */
    const BROWSER_SECTIONS = ['general', 'emails', 'alerts', 'ai', 'ai_host', 'retention', 'branding'];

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
     * General settings.
     *
     * @return \Illuminate\Http\Response
     */
    public function view($section = 'general')
    {
        return view('settings/view', $this->sectionData($section));
    }

    /**
     * What a section's page (settings/view) shows; also beside a level of its own (a webhook).
     */
    public function sectionData($section)
    {
        $settings = $this->getSectionSettings($section);

        $sections = $this->getSections();

        if ((!$settings && !in_array($section, self::BROWSER_SECTIONS)) || !isset($sections[$section])) {
            abort(404);
        }

        $template_vars = [
            'settings'     => $settings,
            'section'      => $section,
            'sections'     => $this->getSections(),
            'section_name' => $sections[$section]['title'],
        ];

        return $this->getTemplateVars($section, $template_vars);
    }

    public function getValidator($section)
    {
        $rules = $this->getSectionParams($section, 'validator_rules');

        if (!empty($rules)) {
            // Shown on the field's row, beside its label: "The value must be at least 0."
            $keys = array_keys($rules);
            $keys = array_merge($keys, array_map(fn ($key) => str_replace('\\.', '.', $key), $keys));

            return Validator::make(request()->all(), $rules)->setAttributeNames(array_fill_keys($keys, __('value')));
        }
    }

    public function getTemplateVars($section, $template_vars)
    {
        $section_vars = $this->getSectionParams($section, 'template_vars');

        if ($section_vars && is_array($section_vars)) {
            return array_merge($template_vars, $section_vars);
        } else {
            return $template_vars;
        }
    }

    /**
     * Parameters of the sections settings.
     *
     * If in settings parameter `env` is set, option will be saved into .env file
     * instead of DB (only for modules' settings: Tallport's own are options,
     * see App\Misc\DatabaseSettings).
     *
     * @param [type] $section [description]
     * @param string $param   [description]
     *
     * @return [type] [description]
     */
    public function getSectionParams($section, $param = '')
    {
        $params = [];

        switch ($section) {
            case 'api':
                $params = [
                    'template_vars' => [
                        'api_key'        => \App\Api\ApiKey::globalKey(),
                        'api_keys'       => \App\Api\ApiKey::with('user')->orderBy('user_id')->orderBy('id')->get(),
                        'webhooks'       => \App\Api\Webhook::orderBy('id')->get(),
                        'webhook_secret' => \App\Api\Webhook::secret(),
                        'webhook_events' => \App\Api\Webhook::allEvents(),
                        'mailboxes'      => \App\Mailbox::orderBy('name')->get(),
                    ],
                    'validator_rules' => [
                        'settings.api\.cors_hosts' => 'nullable|string|max:1000',
                    ],
                    'settings' => [
                        'api.cors_hosts' => [
                            'env' => 'APIWEBHOOKS_CORS_HOSTS',
                        ],
                    ],
                ];
                break;
            default:
                $params = \Eventy::filter('settings.section_params', $params, $section);
                break;
        }

        $params = \Eventy::filter('settings.alter_section_params', $params, $section);

        if ($param) {
            if (isset($params[$param])) {
                return $params[$param];
            } else {
                return;
            }
        } else {
            return $params;
        }
    }

    public function getSectionSettings($section)
    {
        $settings = [];

        switch ($section) {
            case 'api':
                $settings = [
                    'api.cors_hosts' => config('api.cors_hosts'),
                ];
                break;
            default:
                $settings = \Eventy::filter('settings.section_settings', $settings, $section);
                break;
        }

        $settings = \Eventy::filter('settings.alter_section_settings', $settings, $section);

        return $settings;
    }

    public function getSections()
    {
        $sections = [
            // todo: order
            'general' => ['title' => __('General'), 'icon' => 'cog', 'order' => 100],
            'emails'  => ['title' => __('Mail Settings'), 'icon' => 'transfer', 'order' => 200],
            'alerts'  => ['title' => __('Alerts'), 'icon' => 'bell', 'order' => 300],
            'ai'      => ['title' => __('AI'), 'icon' => 'ai', 'order' => 400],
            // The operator's (HOSTING.md).
            'ai_host' => ['title' => __('AI Provided by the Host'), 'icon' => 'ai', 'order' => 410],
            'api'     => ['title' => __('API & Webhooks'), 'icon' => 'transfer', 'order' => 600],
            'retention' => ['title' => __('Retention'), 'icon' => 'archive', 'order' => 620],
            'branding' => ['title' => __('Appearance'), 'icon' => 'adjust', 'order' => 650],
        ];
        if (!auth()->user()?->isOperator()) {
            unset($sections['ai_host']);
        }
        $sections = \Eventy::filter('settings.sections', $sections);

        return $sections;
    }

    /**
     * Save general settings.
     *
     * @param \Illuminate\Http\Request $request
     */
    public function save($section = 'general')
    {
        $settings = $this->getSectionSettings($section);

        if (!$settings || in_array($section, self::BROWSER_SECTIONS)) {
            abort(404);
        }

        return $this->processSave($section, array_keys($settings));
    }

    public function processSave($section, $settings)
    {
        // Validate
        $validator = $this->getValidator($section);

        if ($validator && $validator->fails()) {
            // Saved as it changes (Tallport.autoSave()): what's wrong, nothing saved.
            if (request()->ajax()) {
                return response()->json(['status' => 'error', 'msg' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            return redirect()->route('settings', ['section' => $section])
                        ->withErrors($validator)
                        ->withInput();
        }

        $request = request();

        $request = \Eventy::filter('settings.before_save', $request, $section, $settings);

        $cc_required = false;
        $restart_workers = false;
        $settings_params = $this->getSectionParams($section, 'settings');
        foreach ($settings as $i => $option_name) {
            // Do not save dummy passwords, and keep the password when the
            // field wasn't sent at all.
            if (!empty($settings_params[$option_name])
                && !empty($settings_params[$option_name]['safe_password'])
                && (!isset($request->settings[$option_name])
                    || preg_match("/^\*+$/", $request->settings[$option_name]))
            ) {
                continue;
            }

            // Settings FreeScout kept in .env are options; the environment
            // (.env) setting one wins, and it isn't saved then.
            if (isset(\App\Misc\DatabaseSettings::SETTINGS[$option_name])) {
                if (\App\Misc\DatabaseSettings::lockedByEnv($option_name)) {
                    continue;
                }
                $option_value = \App\Misc\DatabaseSettings::optionValue($option_name, $request->settings[$option_name] ?? '');
                if (Option::get($option_name, null, true, false) !== $option_value) {
                    Option::set($option_name, $option_value);
                    $restart_workers = true;
                }
                continue;
            }

            // Modules' settings with `env` (settings.section_params filter)
            // are still saved to the .env file, as in FreeScout.
            if (!empty($settings_params[$option_name]) && !empty($settings_params[$option_name]['env'])) {
                $env_value = $request->settings[$option_name] ?? '';

                if (is_array($env_value)) {
                    $env_value = json_encode($env_value);
                }

                if ($env_value !== '' && !empty($settings_params[$option_name]['encrypt'])) {
                    $env_value = encrypt($env_value);
                }

                if (!empty($settings_params[$option_name]['env_encode'])) {
                    $env_value = base64_encode($env_value);
                }

                \Helper::setEnvFileVar($settings_params[$option_name]['env'], $env_value);

                config($option_name, $env_value);
                $cc_required = true;
                continue;
            }

            // By some reason isset() does not work for empty elements.
            if (isset($request->settings) && array_key_exists($option_name, $request->settings)) {
                $option_value = $request->settings[$option_name];

                if (!empty($settings_params[$option_name]['encrypt'])) {
                    $option_value = encrypt($option_value);
                }

                Option::set($option_name, $option_value);
            } else {
                // If option does not exist, default will be used,
                // so we can not just remove bool settings.
                if (isset($settings_params[$option_name]['default'])) {
                    $default = $settings_params[$option_name]['default'];
                } else {
                    $default = \Option::getDefault($option_name, null);
                }
                if ($default === true) {
                    Option::set($option_name, false);
                } elseif (is_array(\Option::getDefault($option_name, -1))) {
                    Option::set($option_name, []);
                } else {
                    Option::remove($option_name);
                }
            }
        }

        // Clear cache if some options have been saved to .env file.
        // Clearing the cache also restarts queue:work as it also
        // needs to get new .env parameters.
        if ($cc_required) {
            \Helper::clearCache(['--doNotGenerateVars' => true]);
        } elseif ($restart_workers) {
            // Queue workers read the settings when they start.
            \Helper::queueWorkerRestart();
        }

        // \Helper::clearCache prevents \Session::flash() from displaying.
        if (!$request->ajax()) {
            $request->session()->flash('flash_success_floating', __('Settings updated'));
        }

        $response = redirect()->route('settings', ['section' => $section]);

        $response = \Eventy::filter('settings.after_save', $response, $request, $section, $settings);

        // Saved as it changes (Tallport.autoSave()).
        if ($request->ajax()) {
            return response()->json(['status' => 'success', 'reload' => false]);
        }

        return $response;
    }
}
