<?php

namespace App\Http\Controllers;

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
        // One that isn't there is a 404.
        if ($alias !== null) {
            \Module::clearCache();
            abort_unless(\Module::findByAlias($alias), 404);
        }

        return view('app');
    }
}
