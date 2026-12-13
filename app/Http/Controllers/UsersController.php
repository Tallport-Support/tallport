<?php

namespace App\Http\Controllers;

use App\Folder;
use App\Mailbox;
use App\Subscription;
use App\Thread;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Validator;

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
        $id = $user->id;
        $this->authorize('updateNotifications', $user);

        if ($user->isDeleted()) {
            abort(404);
        }
        
        $subscriptions = $user->subscriptions()->select('medium', 'event')->get();

        $person = '';
        if ($id != auth()->user()->id) {
            $person = $user->getFirstName(true);
        }

        return view('users/notifications', [
            'user'          => $user,
            'subscriptions' => $subscriptions,
            'person'        => $person,
        ]);
    }

    /**
     * Save user notifications settings.
     *
     * @param int                      $id
     * @param \Illuminate\Http\Request $request
     */
    public function notificationsSave($id, Request $request)
    {
        $user = User::findOrFail($id);
        $this->authorize('updateNotifications', $user);

        Subscription::saveFromArray($request->subscriptions, $user->id);

        // Saved as it changes (users/notifications).
        if ($request->ajax()) {
            return response()->json(['status' => 'success']);
        }
        \Session::flash('flash_success_floating', __('Notifications saved successfully'));

        return redirect()->route('own.notifications');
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

    public function preferencesSave($id, Request $request)
    {
        $user = auth()->user();
        if ($user->id != $id) {
            abort(403);
        }

        $request->validate([
            'reply_status' => 'nullable|in:'.implode(',', array_keys(\App\Conversation::$statuses)),
            'stay_in_conversation' => 'nullable|boolean',
            'accent'       => ['nullable', \Illuminate\Validation\Rule::in(\FruitUI\Fruit::ACCENTS)],
            'locale'       => ['nullable', Rule::in(config('app.locales'))],
            'timezone'     => 'nullable|string|max:255',
            'time_format'  => ['nullable', Rule::in([User::TIME_FORMAT_12, User::TIME_FORMAT_24])],
            'languages'    => 'nullable|array',
            'languages.*'  => [Rule::in(array_keys(\App\Ai\Settings::LANGUAGES))],
            'reply_editor' => ['nullable', Rule::in(['rich', 'markdown'])],
        ]);
        if ($request->filled('locale')) {
            $user->locale = $request->locale;
            // Used right away (Localize middleware).
            session()->put('user_locale', $user->locale);
            \Helper::setLocale($user->locale);
        }
        if ($request->filled('timezone')) {
            $user->timezone = \Helper::stripTags($request->timezone);
        }
        if ($request->filled('time_format')) {
            $user->time_format = (int) $request->time_format;
        }
        if ($request->exists('keyboard_shortcuts_shown')) {
            $user->keyboard_shortcuts = (bool) $request->keyboard_shortcuts;
        }
        if ($request->exists('languages_shown')) {
            $user->languages = array_values(array_unique((array) $request->languages)) ?: null;
        }
        $user->reply_status = $request->reply_status ?: null;
        $user->stay_in_conversation = (bool) $request->stay_in_conversation;
        if ($request->filled('reply_editor')) {
            $user->markdown_replies = $request->reply_editor == 'markdown';
        }
        // Off: the installation's accent (Settings » Appearance).
        $user->accent = $request->filled('accent_default') ? null : ($request->accent ?: null);
        $relocalized = $user->isDirty('locale');
        $user->save();

        // Saved as it changes (users/preferences): a new language shows on a reload.
        if ($request->ajax()) {
            return response()->json(['status' => 'success', 'reload' => $relocalized]);
        }
        \Session::flash('flash_success_floating', __('Settings updated'));

        return redirect()->route('own.preferences');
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

    /**
     * Save changed user password.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     */
    public function passwordSave($id, Request $request)
    {
        // It is allowed to edit only your own password
        $user = auth()->user();
        if ($user->id != $id) {
            abort(403);
        }

        // This is also present in PublicController::userSetup
        $validator = Validator::make($request->all(), [
            'password_current' => 'required|string',
            'password'         => 'required|string|min:8|confirmed',
        ]);

        $validator->after(function ($validator) use ($user, $request) {
            // Check current password
            if (!Hash::check($request->password_current, $user->password)) {
                $validator->errors()->add('password_current', __('This password is incorrect.'));
            } elseif (Hash::check($request->password, $user->password)) {
                // Check new password
                $validator->errors()->add('password', __('The new password is the same as the old password.'));
            }
        });

        if ($validator->fails()) {
            return redirect()->route('own.password')
                        ->withErrors($validator)
                        ->withInput();
        }

        $user->password = bcrypt($request->password);
        $user->save();

        $user->sendPasswordChanged();

        \Session::flash('flash_success_floating', __('Password saved successfully!'));

        return redirect()->route('own.profile');
    }
}
