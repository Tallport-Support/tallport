<?php

namespace App\Http\Controllers;

use App\Attachment;
use App\Conversation;
use App\Misc\BrowserApp;
use App\Option;
use App\Thread;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Validator;

class OpenController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
    }

    /**
     * Setup user from invitation.
     *
     * @return \Illuminate\Http\Response
     */
    public function userSetup($hash, $invite_sent_at)
    {
        if (auth()->user()) {
            return redirect()->route('dashboard');
        }

        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-jqj5-r72v-v29g
        $hash = trim($hash);

        $user = null;
        if (strlen($hash) == User::INVITE_HASH_LENGTH) {
            $user = User::where('invite_hash', $hash)->first();
        }

        if ($user && $user->locale) {
            \Helper::setLocale($user->locale);
        }

        if ($user && !$this->isInviteExpirationValid($invite_sent_at, $user)) {
            $user = null;
        }

        return BrowserApp::guest('user_setup', ['setup' => $user ? [
            'company'          => Option::getCompanyName(),
            'first_name'       => $user->first_name,
            'email'            => $user->email,
            'job_title'        => $user->job_title,
            'phone'            => $user->phone,
            'timezone'         => $user->timezone,
            'timezones'        => collect(require resource_path('data/timezones.php'))->map(fn ($name, $value) => [$value, $name])->values(),
            'time_format'      => (int) ($user->time_format ?: User::TIME_FORMAT_24),
            'time_formats'     => [
                [User::TIME_FORMAT_12, __('12-hour clock (e.g. 2:13pm)')],
                [User::TIME_FORMAT_24, __('24-hour clock (e.g. 14:13)')],
            ],
            'photo_url'        => $user->photo_url ? $user->getPhotoUrl() : null,
            'before_job_title' => BrowserApp::printed(fn () => \Eventy::action('user.setup.before_job_title', $user)),
        ] : null]);
    }

    /**
     * Save user from invitation.
     */
    public function userSetupSave($hash, $invite_sent_at, Request $request)
    {
        if (auth()->user()) {
            return redirect()->route('dashboard');
        }

        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-jqj5-r72v-v29g
        $hash = trim($hash);

        $user = null;
        if (strlen($hash) == User::INVITE_HASH_LENGTH) {
            $user = User::where('invite_hash', $hash)->first();
        }

        if (!$user) {
            abort(404);
        }

        if (!$this->isInviteExpirationValid($invite_sent_at, $user)) {
            \Helper::denyAccess();
        }

        $validator = Validator::make($request->all(), [
            'email'       => 'required|string|email|max:100|unique:users,email,'.$user->id,
            'password'    => 'required|string|min:8|confirmed',
            'job_title'   => 'max:100',
            'phone'       => 'max:60',
            'timezone'    => 'required|string|max:255',
            'time_format' => 'required',
            'photo_url'   => 'nullable|image|mimes:jpeg,png,jpg,gif',
        ]);
        $validator->setAttributeNames([
            'photo_url'   => __('Photo'),
        ]);

        $validator->after(function ($validator) use ($user, $request) {
            // Users and mailboxes can't share an address.
            if (User::mailboxEmailExists($request->email)) {
                $validator->errors()->add('email', __('There is a mailbox with such email. Users and mailboxes can not have the same email addresses.'));
            }
        });

        $validator->validate();

        // Photo, saved once everything else is valid.
        if ($request->hasFile('photo_url')) {
            $path_url = $user->savePhoto($request->file('photo_url'));

            if (!$path_url) {
                throw ValidationException::withMessages(['photo_url' => __('Error occurred processing the image. Make sure that PHP GD extension is enabled.')]);
            }
            $user->photo_url = $path_url;
        }

        $request_data = [
            'email' => \App\Email::sanitizeEmail($request->email),
            'password' => $request->password,
            'job_title' => $request->job_title,
            'phone' => $request->phone,
            'timezone' => $request->timezone,
            'time_format' => $request->time_format,
        ];

        $user->fill($request_data);

        $user->password = bcrypt($request->password);

        $user->invite_state = User::INVITE_STATE_ACTIVATED;
        $user->invite_hash = '';
        
        $user = \Eventy::filter('user.setup_save', $user, $request);
        $user->save();

        // Login user
        Auth::guard()->login($user);

        \Session::flash('flash_success_floating', __('Welcome to :company_name!', ['company_name' => htmlspecialchars(Option::getCompanyName())]));

        return response()->json(['redirect' => route('dashboard')]);
    }

    public function isInviteExpirationValid($invite_sent_at_encrypted, $user)
    {
        $invite_sent_at = \Helper::decrypt($invite_sent_at_encrypted, $user->password);

        if ($invite_sent_at == $invite_sent_at_encrypted) {
            return false;
        }

        if (!$invite_sent_at 
            || !is_numeric($invite_sent_at) 
            || (int)$invite_sent_at < time() - User::INVITE_TTL_DAYS*86400
        ) {
            return false;
        }

        return true;
    }

    /*
     * Set a thread as read by customer
     */
    public function setThreadAsRead($conversation_id, $thread_id, $hash)
    {
        $mark_as_read = true;

        $conversation = Conversation::findOrFail($conversation_id);
        $thread = Thread::findOrFail($thread_id);

        if ((int)$thread->conversation_id !== (int)$conversation_id) {
            $mark_as_read = false;
        } elseif (!\Helper::hashEquals($hash, Thread::getOpenTrackingHash($thread, $conversation, $conversation->mailbox))) {
            $mark_as_read = false;
        }

        // We only track the first opening
        if ($mark_as_read && empty($thread->opened_at)) {
            $thread->opened_at = date('Y-m-d H:i:s');
            $thread->save();
            \Eventy::action('thread.opened', $thread, $conversation);
        }

        // We return always the same result for security purposes.
        // Create a 1x1 ttransparent pixel and return it
        $pixel = sprintf('%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c%c', 71, 73, 70, 56, 57, 97, 1, 0, 1, 0, 128, 255, 0, 192, 192, 192, 0, 0, 0, 33, 249, 4, 1, 0, 0, 0, 0, 44, 0, 0, 0, 0, 1, 0, 1, 0, 0, 2, 2, 68, 1, 0, 59);
        $response = \Response::make($pixel, 200);
        $response->header('Content-type', 'image/gif');
        $response->header('Content-Length', 42);
        $response->header('Cache-Control', 'private, no-cache, no-cache=Set-Cookie, proxy-revalidate');
        $response->header('Expires', 'Wed, 11 Jan 2000 12:59:00 GMT');
        $response->header('Last-Modified', 'Wed, 11 Jan 2006 12:59:00 GMT');
        $response->header('Pragma', 'no-cache');

        return $response;
    }

    /**
     * An image attachment's thumbnail (App\Misc\AttachmentImages), with the attachment's token.
     */
    public function attachmentThumbnail(Request $request, $id)
    {
        $attachment = $this->tokenAttachment($request, $id);

        return $this->attachmentImage($attachment, \App\Misc\AttachmentImages::thumbnail($attachment));
    }

    /**
     * A HEIC photo converted to JPEG for the viewer; downloading gives the original.
     */
    public function attachmentConverted(Request $request, $id)
    {
        $attachment = $this->tokenAttachment($request, $id);

        return $this->attachmentImage($attachment, \App\Misc\AttachmentImages::converted($attachment));
    }

    protected function tokenAttachment(Request $request, $id)
    {
        $attachment = Attachment::findOrFail($id);
        if (!\Helper::hashEquals($attachment->getToken(), (string) $request->query('token', ''))) {
            \Helper::denyAccess();
        }

        return $attachment;
    }

    protected function attachmentImage(Attachment $attachment, $path)
    {
        if (!$path) {
            abort(404);
        }

        // Made once per attachment and never changed: browsers keep them a month.
        return Attachment::getDisk()->response($path, pathinfo($attachment->file_name, PATHINFO_FILENAME).'.jpg', [
            'Content-Type'           => 'image/jpeg',
            'Cache-Control'          => 'private, max-age=2592000',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Download an attachment.
     */
    public function downloadAttachment($dir_1, $dir_2, $dir_3, $file_name, Request $request)
    {
        $id = $request->query('id', '');
        $token = $request->query('token', '');
        $attachment = null;

        // Old attachments can not be requested by id.
        if (!$token && $id) {
            return \Helper::denyAccess();
        }

        // Get attachment by id.
        if ($id) {
            $attachment = Attachment::findOrFail($id);
        }
        
        if (!$attachment) {
            $attachment = Attachment::where('file_dir', $dir_1.DIRECTORY_SEPARATOR.$dir_2.DIRECTORY_SEPARATOR.$dir_3.DIRECTORY_SEPARATOR)
                ->where('file_name', $file_name)
                ->firstOrFail();
        }

        // Check attachment name.
        if (mb_strtolower(trim($attachment->file_name)) != mb_strtolower(trim($file_name))) {
            return \Helper::denyAccess();
        }

        // Links to atachments without token have been disabled.
        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-wg74-ww4w-2qpc
        //if ($token != $attachment->getToken() && $attachment->token_type != Attachment::TOKEN_TYPE_LEGACY) {
        if (!\Helper::hashEquals($token, $attachment->getToken())) {
            return \Helper::denyAccess();
        }

        $view_attachment = false;
        $file_ext = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));

        // Some file type should be viewed in the browser instead of downloading.
        if (in_array($file_ext, config('app.viewable_attachments'))) {
            $view_attachment = true;
        }
        // If HTML file is renamed into .txt for example it will be shown by the browser as HTML.
        if ($view_attachment && $attachment->mime_type) {
            $allowed_mime_type = false;

            foreach (config('app.viewable_mime_types') as $mime_type) {
                if (preg_match('#^'.$mime_type.'$#', $attachment->mime_type)) {
                    $allowed_mime_type = true;
                    break;
                }
            }
            if ($allowed_mime_type) {
                foreach (config('app.non_viewable_mime_types') as $mime_type) {
                    if (preg_match('#^'.$mime_type.'$#', $attachment->mime_type)) {
                        $allowed_mime_type = false;
                        break;
                    }
                }
            }
            if (!$allowed_mime_type) {
                $view_attachment = false;
            }
        }

        // CSP header for extra security.
        $csp_header_value = "script-src 'none'; frame-src 'none'; object-src 'none'; font-src 'none'; connect-src 'none'; media-src 'self'; form-action 'none'; base-uri 'none'; sandbox";

        // https://github.com/freescout-help-desk/freescout/issues/5281
        //
        // The bare sandbox directive gives the attachment document an opaque
        // ("null") origin. The media element the browser's built-in player creates
        // then requests the file cross-origin and is blocked by CORS, so the player
        // appears but never plays. allow-same-origin keeps the real origin.
        // nosniff replaces the protection sandbox was providing here: the browser
        // is not allowed to reinterpret an audio/* response as HTML.
        // https://github.com/freescout-help-desk/freescout/pull/5597
        if (preg_match('#^audio/.*$#', $attachment->mime_type)) {
             //$csp_header_value .= ' allow-scripts';
            $csp_header_value .= ' allow-same-origin';
        }

        // A team chat's file: stored encrypted (App\Jmap\Types\TeamMessages).
        if ($attachment->team_message_id) {
            $headers = ['Content-Type' => $attachment->mime_type];
            if ($view_attachment) {
                $headers['Content-Security-Policy'] = $csp_header_value;
            } else {
                $headers['Content-Disposition'] = 'attachment; filename="'.$attachment->file_name.'"';
            }

            return response(\Crypt::decryptString(Attachment::getDisk()->get($attachment->getStorageFilePath())), 200, $headers);
        }

        // Send file.
        if (config('app.download_attachments_via') == 'apache') {
            // Send using Apache mod_xsendfile.
            $response = response(null)
               ->header('Content-Type', $attachment->mime_type)
               // Laravel adds 'nosniff' by itself.
               //->header('X-Content-Type-Options', 'nosniff')
               ->header('X-Sendfile', $attachment->getLocalFilePath());

            if (!$view_attachment) {
                $response->header('Content-Disposition', 'attachment; filename="'.$attachment->file_name.'"');
            } else {
                $response->header('Content-Security-Policy', $csp_header_value);
            }
        } elseif (config('app.download_attachments_via') == 'nginx') {
            // Send using Nginx.
            $response = response(null)
               ->header('Content-Type', $attachment->mime_type)
               // Laravel adds 'nosniff' by itself.
               //->header('X-Content-Type-Options', 'nosniff')
               ->header('X-Accel-Redirect', $attachment->getLocalFilePath(false));
               
            if (!$view_attachment) {
                $response->header('Content-Disposition', 'attachment; filename="'.$attachment->file_name.'"');
            } else {
                $response->header('Content-Security-Policy', $csp_header_value);
            }
        } else {
            // Send via PHP.
            // In this case whether the file is viewed or downloaded is controlled
            // via the web server config or /storage/app/public/.htaccess.
            $headers = [
                'Content-Type' => $attachment->mime_type,
                // Laravel adds 'nosniff' by itself.
                //'X-Content-Type-Options' => 'nosniff',
            ];
            if ($view_attachment) {
                $headers['Content-Security-Policy'] = $csp_header_value;
            }
            // Storage::download() returns a StreamedResponse, which does not
            // implement HTTP Range requests: no Accept-Ranges, no 206 responses.
            // Browsers disable seeking without it, so audio and video attachments
            // can not be rewound or fast forwarded. BinaryFileResponse handles
            // Range requests, so use it whenever the file is shown in the browser.
            if ($view_attachment && \Helper::isLocalStorage() && $attachment->fileExists()) {
                $response = response()->file(
                    $attachment->getLocalFilePath(),
                    $headers
                );
            } else {
                $response = $attachment->download($view_attachment, $headers);
            }
        }

        return $response;
    }

    /**
     * Needed for the mobile app.
     */
    // public function mobilePing()
    // {
    //     echo file_get_contents(public_path('installer/css/fontawesome.css'));
    // }
}
