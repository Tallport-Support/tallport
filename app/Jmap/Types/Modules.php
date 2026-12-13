<?php

namespace App\Jmap\Types;

use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Module;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Settings › Modules (js/app/modules.js), for those who operate the installation (the operate
 * ability). Module/get: the installed modules, what each needs that's missing, and links in
 * public/modules that couldn't be made. Module/checkUpdates: their new versions, asked of each
 * module's own address after the page has opened. Module/set: activating and deactivating
 * (update: {id: {active}}) and deleting (destroy). Module/upgrade: installing new versions. Each
 * action reports a message and what its commands printed (reports, by ID).
 */
class Modules extends Type
{
    public function get(array $arguments)
    {
        $this->authorize();
        $ids = $this->ids($arguments, true);
        \Module::clearCache();
        $modules = \Module::all();
        $objects = [];
        foreach ($modules as $module) {
            $objects[(string) $module->getAlias()] = $this->module($module, $modules);
        }
        $links = Module::checkSymlinks(array_keys(array_filter($objects, fn ($object) => $object['active'])));

        return $this->found($objects, $ids, null, md5(json_encode($objects))) + [
            // [from, to]; the command makes them as the web server's user.
            'brokenLinks'    => array_map(null, array_keys($links), array_values($links)),
            'installCommand' => 'sudo -u www-data php '.base_path().'/artisan tallport:module-install',
        ];
    }

    public function checkUpdates(array $arguments)
    {
        $this->authorize();
        $updates = Module::availableUpdates();

        return [
            'accountId' => Session::ACCOUNT_ID,
            'list'      => array_map(fn ($alias) => ['id' => (string) $alias] + $updates[$alias], array_keys($updates)),
            'errors'    => array_values(array_map(fn ($error) => __(':name couldn\'t be checked for updates: :error', ['name' => $error[0], 'error' => Str::limit($error[1], 200)]), Module::$update_check_errors)),
        ];
    }

    public function set(array $arguments)
    {
        $this->authorize();
        $update = $arguments['update'] ?? [];
        $destroy = $arguments['destroy'] ?? [];
        if (!is_array($update) || ($update && array_is_list($update)) || array_filter($update, fn ($patch) => !is_array($patch) || array_keys($patch) !== ['active'] || !is_bool($patch['active']))) {
            throw new MethodError('invalidArguments', 'update is {id: {active: true or false}}.');
        }
        if (!is_array($destroy) || !array_is_list($destroy) || array_filter($destroy, fn ($id) => !is_string($id))) {
            throw new MethodError('invalidArguments', 'destroy is a list of IDs.');
        }

        $response = ['accountId' => Session::ACCOUNT_ID, 'updated' => null, 'notUpdated' => null, 'destroyed' => null, 'notDestroyed' => null, 'reports' => []];
        foreach ($update as $id => $patch) {
            $id = (string) $id;
            $module = \Module::findByAlias($id);
            if (!$module) {
                $response['notUpdated'][$id] = ['type' => 'notFound', 'description' => __('Module not found').': '.$id];
                continue;
            }
            $report = $patch['active'] ? $this->activate($module) : $this->deactivate($module);
            $response['reports'][$id] = $report;
            if ($patch['active'] && !$report['ok']) {
                $response['notUpdated'][$id] = ['type' => 'serverFail', 'description' => $report['message']];
            } else {
                $response['updated'][$id] = null;
            }
        }
        foreach ($destroy as $id) {
            $module = \Module::findByAlias($id);
            if (!$module) {
                $response['notDestroyed'][$id] = ['type' => 'notFound', 'description' => __('Module not found').': '.$id];
                continue;
            }
            // Deactivated first: an active module without its files breaks the app.
            Module::deactiveModule($id);
            $module->delete();
            $response['destroyed'][] = $id;
        }

        return $response;
    }

    public function upgrade(array $arguments)
    {
        $this->authorize();
        $reports = [];
        foreach ($this->ids($arguments, false) as $id) {
            $result = Module::updateModule($id);
            $ok = $result['status'] == 'success';
            $message = $ok ? $result['msg_success'] : trim($result['msg']);
            $parts = $message !== '' ? [['text' => $message]] : [];
            if ($result['download_url']) {
                $parts = array_merge($parts, $this->downloadByHand($result['download_url'], (bool) $parts));
            }
            $reports[$id] = ['ok' => $ok, 'name' => Module::formatName($result['module_name'] ?: $id), 'message' => $parts, 'output' => self::lines($result['output'])];
        }

        return ['accountId' => Session::ACCOUNT_ID, 'reports' => $reports];
    }

    protected function module($module, $modules)
    {
        $data = Module::formatModuleData(['name' => $module->getName(), 'detailsUrl' => $module->get('detailsUrl'), 'author' => $module->get('author')]);
        $needs = [];
        $required_version = (string) $module->get('requiredAppVersion');
        $old_app = $required_version !== '' && !\Helper::checkAppVersion($required_version);
        if ($old_app) {
            $needs[] = [__('Required :app_name version', ['app_name' => config('app.name')]), $required_version];
        }
        $extensions = Module::getMissingExtensions($module->get('requiredPhpExtensions'));
        if ($extensions) {
            $needs[] = [__('Required PHP extensions'), implode(', ', $extensions)];
        }
        $missing_modules = Module::getMissingModules($module->get('requiredModules'), $modules);
        if ($missing_modules) {
            $needs[] = [__('Required Modules'), implode(', ', array_map(fn ($alias, $version) => $alias.' ('.$version.')', array_keys($missing_modules), $missing_modules))];
        }

        return [
            'id'          => (string) $module->getAlias(),
            'name'        => Module::formatName($data['name']),
            'description' => (string) $module->getDescription(),
            'version'     => (string) $module->get('version'),
            'author'      => $module->get('author') ?: null,
            'authorUrl'   => $module->get('authorUrl') ?: null,
            'detailsUrl'  => $module->get('detailsUrl') ?: null,
            'img'         => $module->get('img') ?: asset(Module::IMG_DEFAULT),
            'active'      => (bool) $module->active(),
            // It can run here: the Tallport version and PHP extensions it needs (modules it needs don't stop it).
            'runs'        => !$old_app && !$extensions,
            // [what, which], in the user's language.
            'needs'       => $needs,
        ];
    }

    /**
     * Activates a module: its folder named as its provider expects, installed
     * (tallport:module-install) and migrated. An install that didn't finish leaves it inactive.
     */
    protected function activate($module)
    {
        $alias = $module->getAlias();
        $name = $module->getName();
        $rename = $this->nameFolder($alias);
        if ($rename !== '') {
            return ['ok' => false, 'message' => $rename, 'output' => ''];
        }
        $module = \Module::findByAlias($alias) ?: $module;

        Module::setActive($alias, true);
        $output = $this->artisan('tallport:module-install', ['module_alias' => $alias]);
        $ok = false;
        $message = __('Error occurred activating ":name" module', ['name' => $name]);
        $errors = session('flashes_floating');
        if ($errors && is_array($errors)) {
            // What the module reported while loading (modules.register_error deactivated it).
            $message = trim(implode(' ', array_column($errors, 'text')));
        } elseif (str_contains($output, 'Configuration cached successfully')) {
            $ok = true;
            $message = __('":name" module successfully activated!', ['name' => $name]);
            $public_link = public_path().\Module::getPublicPath($alias);
            if (file_exists($module->getPath().DIRECTORY_SEPARATOR.'Public') && !file_exists($public_link)) {
                $ok = false;
                $message = 'Error occurred creating a module symlink ('.$public_link.'). Please check folder permissions.';
            }
        }
        if ($ok) {
            // Again, in case its migrations didn't run while it was being activated.
            \Artisan::call('migrate', ['--force' => true]);
        } elseif (!$errors) {
            Module::setActive($alias, false);
            \Artisan::call('tallport:clear-cache');
        }

        return ['ok' => $ok, 'message' => $message, 'output' => $output];
    }

    protected function deactivate($module)
    {
        Module::setActive($module->getAlias(), false);
        $output = $this->artisan('tallport:clear-cache');
        $ok = str_contains($output, 'Configuration cached successfully');

        return [
            'ok'      => $ok,
            'message' => $ok ? __('":name" module successfully Deactivated!', ['name' => $module->getName()]) : __('Error occurred deactivating :name module', ['name' => $module->getName()]),
            'output'  => $output,
        ];
    }

    /**
     * Renames a module's folder to the name its first provider expects (else: Class
     * "Modules\X\Providers\XServiceProvider" not found); what to rename when it can't.
     */
    protected function nameFolder($alias)
    {
        $old_path = '';
        $correct_path = '';
        try {
            foreach (\Module::getScanPaths() as $path) {
                $manifests = \Module::getFiles()->glob("{$path}/module.json");
                foreach (is_array($manifests) ? $manifests : [] as $manifest) {
                    $json = \App\Modules\Json::make($manifest);
                    if ($json->get('alias') != $alias) {
                        continue;
                    }
                    $folder = preg_replace('#^Modules\\\\([^\\\\]+)\\\\.*#', '$1', $json->get('providers')[0] ?? '');
                    if (!$folder) {
                        break;
                    }
                    $old_path = str_replace('/module.json', '', $manifest);
                    $correct_path = \Module::getPath().'/'.$folder;
                    if (\File::exists($old_path) && !\File::exists($correct_path)) {
                        \File::move($old_path, $correct_path);
                        \Module::scan();
                    }
                    break;
                }
            }
        } catch (\Exception $e) {
            if ($old_path && $correct_path) {
                return __('Rename ":old_path" into ":new_path"', [
                    'old_path' => str_replace(\Module::getPath(), '/Modules', $old_path),
                    'new_path' => str_replace(\Module::getPath(), '/Modules', $correct_path),
                ]);
            }
            \Helper::logException($e, '[Modules] Error occured checking module folder name on activation');
        }

        return '';
    }

    /**
     * A download that failed: where to download the module by hand and where to extract it.
     */
    protected function downloadByHand($url, $after_message)
    {
        $text = __('Error occurred downloading the module. Please :%a_being%download:%a_end% module manually and extract into :folder', [
            '%a_being%' => "\0", '%a_end%' => "\0", 'folder' => \Module::getPath(),
        ]);
        [$before, $link, $after] = array_pad(explode("\0", $text, 3), 3, '');

        return array_values(array_filter([
            ['text' => trim($before), 'break' => $after_message],
            ['text' => trim($link), 'url' => $url, 'newTab' => true],
            ['text' => trim($after)],
        ], fn ($part) => $part['text'] !== ''));
    }

    /**
     * Runs a command and returns what it printed (lines()), the user's language kept (clearing the
     * cache forgets it).
     */
    protected function artisan($command, array $parameters = [])
    {
        $locale = app()->getLocale();
        $output = new BufferedOutput();
        \Artisan::call($command, $parameters, $output);
        \Helper::setUserLocale($locale);

        return self::lines($output->fetch());
    }

    /**
     * What commands printed, without their indentation and empty lines.
     */
    protected static function lines($output)
    {
        return implode("\n", array_filter(array_map('trim', explode("\n", (string) $output)), 'strlen'));
    }

    protected function authorize()
    {
        if (!$this->user->can('operate')) {
            throw new MethodError('forbidden', 'Modules are for those who operate the installation.');
        }
    }
}
