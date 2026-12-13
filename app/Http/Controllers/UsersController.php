<?php

namespace App\Http\Controllers;

use App\Folder;
use App\Mailbox;
use App\Thread;
use App\User;

class UsersController extends Controller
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
     * Users list.
     */
    public function users()
    {
        $this->authorize('create', 'App\User');

        return view('users/users');
    }

    /**
     * New user.
     */
    public function create()
    {
        $this->authorize('create', 'App\User');

        return view('users/create');
    }

    /**
     * User profile.
     */
    public function profile($id)
    {
        $user = User::findOrFail($id);
        if ($user->isDeleted()) {
            abort(404);
        }
        // Settings › Users › a person: managing them, oneself too; one's own Profile is /profile.
        if ($user->id == auth()->id() && !auth()->user()->can('create', 'App\User')) {
            return redirect()->route('own.profile');
        }

        // Admins see another admin's account as it is, without changing it.
        if (!auth()->user()->can('update', $user)) {
            $this->authorize('view', $user);
        }

        return view('users/profile', ['user' => $user, 'own' => false]);
    }

    /**
     * One's own Profile (/profile): what each person sets for themselves.
     */
    public function ownProfile()
    {
        return view('users/profile', ['user' => auth()->user(), 'own' => true]);
    }

    /**
     * User permissions.
     */
    public function permissions($id)
    {
        $user = auth()->user();
        if (!$user->isAdmin()) {
            abort(403);
        }

        $user = User::findOrFail($id);

        if ($user->isDeleted()) {
            abort(404);
        }

        // The levels before it: Users and the person (js/app/accounts.js).
        return view('users/permissions', ['user' => $user]);
    }

    /**
     * User notifications settings.
     */
    public function notifications($id)
    {
        // One's own (/notifications): nobody sets another person's.
        if ($id == auth()->id()) {
            return redirect()->route('own.notifications');
        }

        return $this->notificationsPage(User::findOrFail($id));
    }

    public function ownNotifications()
    {
        return $this->notificationsPage(auth()->user());
    }

    protected function notificationsPage(User $user)
    {
        $this->authorize('updateNotifications', $user);

        if ($user->isDeleted()) {
            abort(404);
        }

        return view('users/notifications', ['user' => $user]);
    }

    /**
     * The user's own preferences: language, timezone, time format, keyboard shortcuts,
     * the status of a reply, where to go after sending, how each channel's conversations
     * look, the languages that aren't translated and the accent.
     */
    public function preferences($id)
    {
        if (auth()->id() != $id) {
            abort(403);
        }

        return redirect()->route('own.preferences');
    }

    public function ownPreferences()
    {
        return view('users/preferences', ['user' => auth()->user()]);
    }

    /**
     * Change user password.
     */
    public function password($id)
    {
        // One's own only (the current password goes with the new one).
        if (auth()->id() != $id) {
            abort(403);
        }

        return redirect()->route('own.password');
    }

    public function ownPassword()
    {
        return view('users/password', ['user' => auth()->user()]);
    }
}
