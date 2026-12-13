<?php

namespace App\Http\Controllers;

use App\Misc\BrowserApp;
use App\Reports\ConversationsReport;
use App\Reports\ProductivityReport;
use App\User;
use Illuminate\Http\Request;

/**
 * Reports: for administrators and users allowed to see them, on the
 * mailboxes they can view.
 */
class ReportsController extends Controller
{
    const REPORTS = [
        'conversations' => ConversationsReport::class,
        'productivity'  => ProductivityReport::class,
    ];

    public function __construct()
    {
        $this->middleware('auth');
    }

    public static function canAccess(?User $user)
    {
        return $user && ($user->isAdmin() || $user->hasPermission(User::PERM_ACCESS_REPORTS));
    }

    public function conversations(Request $request)
    {
        return $this->show($request, 'conversations');
    }

    public function productivity(Request $request)
    {
        return $this->show($request, 'productivity');
    }

    protected function show(Request $request, $name)
    {
        if (!self::canAccess(auth()->user())) {
            abort(403);
        }

        // Drawn in the browser (js/app/reports.js), which counts the figures after the page.
        return view('reports/report', [
            'title' => $name == 'conversations' ? __('Conversations Report') : __('Productivity Report'),
            'data'  => BrowserApp::reportData(auth()->user(), $name, (array) $request->query()),
        ]);
    }
}
