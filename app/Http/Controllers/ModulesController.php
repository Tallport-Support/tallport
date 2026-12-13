<?php

namespace App\Http\Controllers;

use App\Misc\BrowserApp;
use Illuminate\Http\Request;

class ModulesController extends Controller
{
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
     * Settings › Modules, and a module beside them ($alias), drawn in the browser
     * (js/app/modules.js); its actions go through the API (App\Jmap\Types\Modules).
     */
    public function modules(Request $request, $alias = null)
    {
        $data = BrowserApp::modulesData(auth()->user(), $alias);

        // One that isn't there is a 404.
        $module = null;
        if ($alias !== null) {
            $list = $data['methodResponses'][0][1]['list'] ?? [];
            $module = collect($list)->firstWhere('id', $alias);
            abort_unless($module, 404);
        }

        return view('modules/modules', ['modules' => $data, 'module' => $module]);
    }
}
