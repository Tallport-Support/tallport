<?php

namespace App\Jmap\Types;

use App\Misc\BrowserApp;

/**
 * The sidebars the browser draws beside its pages (js/app/sidebar.js, settingssidebar.js), for a
 * page drawn without the server's: the app's (its mailboxes and folders, as BrowserApp::sidebarData()
 * gives them) or Settings' (BrowserApp::settingsSidebarData()), with what modules add.
 */
class Sidebars extends Type
{
    const KINDS = ['app', 'settings'];

    public function get(array $arguments)
    {
        $kind = $arguments['kind'] ?? null;
        if (!in_array($kind, self::KINDS, true)) {
            throw new \App\Jmap\MethodError('invalidArguments', 'kind is one of: '.implode(', ', self::KINDS).'.');
        }

        return [
            'kind'    => $kind,
            'sidebar' => $kind == 'app' ? BrowserApp::sidebarData($this->user) : BrowserApp::settingsSidebarData($this->user),
        ];
    }
}
