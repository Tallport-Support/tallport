<?php

namespace App\Http\Controllers;

use App\Reports\ConversationsReport;
use App\Reports\ProductivityReport;
use App\User;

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

    public function conversations()
    {
        return $this->show();
    }

    public function productivity()
    {
        return $this->show();
    }

    /**
     * A report, drawn in the browser (js/app/reports.js) from Report/run.
     */
    protected function show()
    {
        if (!self::canAccess(auth()->user())) {
            abort(403);
        }

        return view('app');
    }
}
