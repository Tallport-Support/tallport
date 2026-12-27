<?php

namespace App\Jmap\Types;

use App\Http\Controllers\SystemController;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\Misc\FileCheck;
use App\User;
use Carbon\Carbon;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * System Status (js/app/system.js), for those who operate the installation (the operate ability).
 * System/status: what needs attention first, each problem with its fix, then the facts (sections of
 * rows, in the user's language), the background tasks and the queued and failed jobs. System/run:
 * an action on the page (RUNS) and its result: a message, a command's output, or what it found.
 * Updating Tallport stays SystemController::ajax(): a page from before an update asks it how the
 * update went once the code has changed under it.
 */
class SystemStatus extends Type
{
    /**
     * Actions and the arguments they take.
     */
    const RUNS = [
        'clearCache'         => [],
        'migrateDb'          => [],
        'logoutUsers'        => [],
        'cancelJob'          => ['jobId'],
        'retryJob'           => ['jobId'],
        'jobDetails'         => ['jobId'],
        'deleteFailedJobs'   => ['queue'],
        'retryFailedJobs'    => ['queue'],
        'retryAllFailedJobs' => [],
        'fetchEmails'        => ['days', 'unseen', 'debug'],
        'checkFiles'         => [],
        'deleteLeftovers'    => [],
    ];

    public function updates(array $arguments)
    {
        $this->authorize();

        return [
            'accountId' => Session::ACCOUNT_ID,
            'version'   => config('app.version'),
            'updates'   => $this->updateInfo(SystemController::updateData()),
        ];
    }

    protected function updateInfo(array $data)
    {
        return config('app.disable_updating') ? null : [
            'available' => $data['new_version_available'] ? $data['latest_version'] : null,
            'url'       => config('app.tallport_url').'/releases',
            'error'     => $data['latest_version_error'] ?: null,
        ];
    }

    public function status(array $arguments)
    {
        $this->authorize();
        $data = SystemController::statusData();
        $problems = SystemController::problems($data);
        SystemController::cacheProblemCount($problems);
        $crontab = '* * * * * php '.base_path().'/artisan schedule:run >> /dev/null 2>&1';
        $updated_at = $data['recent_update'];

        return [
            'accountId'   => Session::ACCOUNT_ID,
            'version'     => config('app.version'),
            'updates'     => $this->updateInfo($data),
            'justUpdated' => $updated_at
                ? __('Tallport was updated :time. Background commands restart within a minute or two.', ['time' => Carbon::createFromTimestamp($updated_at)->diffForHumans()])
                : null,
            'problems'    => array_map(fn ($problem) => $this->problem($problem, $crontab), $problems),
            'sections'    => array_values(array_filter([$this->info($data), $this->requirements($data), $this->matrix()])),
            'tasks'       => array_map(fn ($command) => $this->task($command), $data['commands']),
            'crontab'     => $crontab,
            'webCronUrl'  => route('system.cron', ['hash' => \Helper::getWebCronHash()]),
            'queuedJobs'  => $data['queued_jobs']->map(fn ($job) => $this->queuedJob($job))->values()->all(),
            'failedJobs'  => $data['failed_jobs']->map(fn ($job) => $this->failedJob($job))->values()->all(),
            'failedQueues' => $data['failed_queues']->values()->all(),
            'migrationsWaiting' => (bool) $data['missing_migrations'],
        ];
    }

    public function run(array $arguments)
    {
        $this->authorize();
        $action = $arguments['action'] ?? null;
        if (!is_string($action) || !array_key_exists($action, self::RUNS)) {
            throw new MethodError('invalidArguments', 'action is one of: '.implode(', ', array_keys(self::RUNS)).'.');
        }
        $given = array_diff(array_keys($arguments), ['accountId', 'action']);
        if (array_diff($given, self::RUNS[$action])) {
            throw new MethodError('invalidArguments', $action.' takes: '.(implode(', ', self::RUNS[$action]) ?: 'nothing').'.');
        }
        $result = ['accountId' => Session::ACCOUNT_ID, 'action' => $action];

        switch ($action) {
            case 'clearCache':
                return $result + ['output' => $this->artisan('tallport:clear-cache')];

            case 'migrateDb':
                return $result + ['output' => $this->artisan('migrate', ['--force' => true])];

            case 'logoutUsers':
                return $result + ['output' => $this->artisan('tallport:logout-users')];

            case 'fetchEmails':
                $days = $arguments['days'] ?? 3;
                if (!is_int($days) || $days < 1 || !is_bool($arguments['unseen'] ?? true) || !is_bool($arguments['debug'] ?? false)) {
                    throw new MethodError('invalidArguments', 'days is a number from 1; unseen and debug are true or false.');
                }

                return $result + ['output' => $this->artisan('tallport:fetch-emails', [
                    '--days' => $days, '--unseen' => (int) ($arguments['unseen'] ?? true), '--debug' => (int) ($arguments['debug'] ?? false),
                ])];

            case 'cancelJob':
            case 'retryJob':
                $job = \App\Job::findPending($this->jobId($arguments));
                if ($job) {
                    $action == 'cancelJob' ? $job->cancel() : $job->runNow();
                }

                return $result + ['message' => __('Done')];

            case 'jobDetails':
                $job = \App\FailedJob::find($this->jobId($arguments));
                if (!$job) {
                    throw new MethodError('invalidArguments', 'No failed job '.$arguments['jobId'].'.');
                }
                $payload = json_decode($job->payload, true);

                return $result + [
                    'command'   => !empty($payload['data']['command']) ? print_r(unserialize($payload['data']['command'], ['allowed_classes' => false]), true) : null,
                    'exception' => (string) $job->exception,
                ];

            case 'deleteFailedJobs':
                \App\FailedJob::where('queue', $this->queue($arguments))->delete();

                return $result + ['message' => __('Failed jobs deleted')];

            case 'retryFailedJobs':
            case 'retryAllFailedJobs':
                $ids = $action == 'retryAllFailedJobs' ? \App\FailedJob::pluck('id') : \App\FailedJob::where('queue', $this->queue($arguments))->pluck('id');
                foreach ($ids as $failed_job_id) {
                    \Artisan::call('queue:retry', ['id' => $failed_job_id]);
                }

                return $result + ['message' => __('Failed jobs restarted')];

            case 'checkFiles':
            case 'deleteLeftovers':
                $file_check = app(FileCheck::class);
                try {
                    if ($action == 'deleteLeftovers') {
                        $file_check->deleteLeftovers($this->user);
                    }

                    return $result + ['files' => $file_check->scan(), 'message' => $action == 'deleteLeftovers' ? __('Leftovers deleted.') : null];
                } catch (\Exception $e) {
                    return $result + ['error' => $e->getMessage()];
                }
        }
    }

    protected function authorize()
    {
        if (!$this->user->can('operate')) {
            throw new MethodError('forbidden', 'System Status is for those who operate the installation.');
        }
    }

    protected function artisan($command, array $parameters = [])
    {
        $output = new BufferedOutput();
        \Artisan::call($command, $parameters, $output);

        return $output->fetch();
    }

    protected function jobId(array $arguments)
    {
        // A number, or a UUID in Redis.
        $id = $arguments['jobId'] ?? null;
        if (!is_string($id) || !preg_match('#^[A-Za-z0-9-]{1,64}$#', $id)) {
            throw new MethodError('invalidArguments', 'jobId is a job\'s ID.');
        }

        return $id;
    }

    protected function queue(array $arguments)
    {
        if (!is_string($arguments['queue'] ?? null) || $arguments['queue'] === '') {
            throw new MethodError('invalidArguments', 'queue is a queue\'s name.');
        }

        return $arguments['queue'];
    }

    /**
     * A problem (SystemController::problems()) and its fix: words, a command to copy, a link, an
     * action of System/run (or checkAgain: System/status anew).
     */
    protected function problem(array $problem, $crontab)
    {
        [$key, $text, $tone, $detail, $explanation] = $problem;
        $fix = ['help' => is_string($detail) && $detail !== '' ? $detail : null, 'commandIntro' => null, 'command' => null, 'link' => null, 'action' => null];
        switch ($key) {
            case 'command':
                if (!array_key_exists('last_run', $detail)) {
                    // Several running at once: how to stop the extra ones.
                    $fix['help'] = self::plain($detail['status_text']);
                } else {
                    $fix['help'] = null;
                    $fix['commandIntro'] = __('The server\'s scheduled task (cron) isn\'t calling Tallport. Add this line to its crontab:');
                    $fix['command'] = $crontab;
                    $fix['action'] = 'checkAgain';
                    if ($detail['name'] == 'tallport:fetch-emails') {
                        $fix['link'] = ['url' => route('logs', ['name' => 'fetch_errors']), 'text' => __('See logs')];
                    }
                }
                break;
            case 'permissions':
                $fix['commandIntro'] = __('Run the following command').':';
                $fix['command'] = 'sudo chown -R www-data:www-data '.base_path();
                break;
            case 'symlink':
                $fix['commandIntro'] = __('Create symlink manually').':';
                $fix['command'] = 'ln -s storage/app/public public/storage';
                break;
            case 'module_symlinks':
                $fix['commandIntro'] = __('Tallport couldn\'t create them itself. Run this as the web server\'s user:');
                $fix['command'] = 'sudo -u www-data php '.base_path().'/artisan tallport:module-install';
                break;
            case 'migrations':
                $fix['action'] = 'migrateDb';
                break;
            case 'failed_jobs':
                $fix['action'] = 'retryAllFailedJobs';
                break;
        }

        return ['key' => $key, 'text' => $text, 'tone' => $tone, 'explanation' => $explanation] + $fix;
    }

    /**
     * Info: the version, time, protocol, database, search index, retention, Redis, server and PHP.
     */
    protected function info(array $data)
    {
        $rows = [];
        $rows[] = ['id' => 'version', 'label' => __('App Version'), 'url' => config('app.disable_updating') ? null : route('system.updates'), 'value' => config('app.version')];
        $rows[] = ['label' => __('Date & Time'), 'value' => User::dateFormat(new \Illuminate\Support\Carbon(), 'M j, Y H:i', null, true, false)];
        $rows[] = [
            'label' => __('Timezone'),
            'help'  => \App\Misc\DatabaseSettings::lockedByEnv('timezone') ? \App\Misc\DatabaseSettings::lockedNote('timezone') : null,
            'value' => config('app.timezone').', GMT'.preg_replace('#^([+-])0?(\d+)00$#', '$1$2', date('O')),
        ];
        // Drawn by the browser, which knows the address it was opened at.
        $rows[] = [
            'id'      => 'protocol',
            'kind'    => 'protocol',
            'label'   => __('Protocol'),
            'help'    => __('HTTPS protocol is required for the browser push notifications to work.'),
            'command' => config('session.secure') ? null : ['intro' => __('Run the following command'), 'value' => 'SESSION_SECURE_COOKIE=true'],
        ];
        // Visitors' IPs come from Cloudflare's header when the request comes from Cloudflare (App\Http\Middleware\HttpsAndCloudflareIp).
        if (\Helper::detectCloudFlare()) {
            $rows[] = \App\Http\Middleware\HttpsAndCloudflareIp::$visitor_ip_from_cloudflare
                ? ['label' => 'Cloudflare', 'help' => __('Tallport sees visitors\' own IP addresses. In Cloudflare, leave the Cloudflare OWASP Core Ruleset (Security » WAF » Managed Rules) off: it blocks ordinary requests such as replies. Turn Rocket Loader off: Tallport\'s Content Security Policy blocks the scripts it rewrites. Cloudflare\'s log of blocked requests is in Security » Events.'), 'check' => ['text' => __('Visitor IPs Detected')]]
                : ['label' => 'Cloudflare', 'help' => __('Requests carry Cloudflare\'s headers but don\'t come from Cloudflare\'s addresses, so Tallport ignores the visitor\'s IP address in them. Is there another proxy between Cloudflare and Tallport?'), 'badge' => ['tone' => 'warning', 'text' => __('Visitor IPs Unknown')]];
        }
        $rows[] = ['id' => 'db', 'label' => __('Database'), 'value' => self::database()];
        if ($data['search_index']) {
            [$indexed, $total] = $data['search_index'];
            $rows[] = $indexed >= $total && \App\Search\Indexer::isReady()
                ? ['label' => __('Search Index'), 'value' => trans_choice('1 conversation indexed|:count conversations indexed', $total)]
                : ['label' => __('Search Index'), 'badge' => ['tone' => 'warning', 'text' => __('Building: :indexed of :total conversations', ['indexed' => $indexed, 'total' => $total])]];
        }
        $rows[] = ['label' => __('Retention'), 'value' => self::retention()];
        if ($data['redis_uses']) {
            $rows[] = $data['redis_error']
                ? ['id' => 'redis', 'label' => 'Redis', 'help' => $data['redis_error'], 'badge' => ['tone' => 'danger', 'text' => __('Not found')]]
                : ['id' => 'redis', 'label' => 'Redis', 'help' => implode(', ', $data['redis_uses']), 'value' => 'Redis '.$data['redis_version']];
        }
        $rows[] = ['label' => __('Web Server'), 'value' => !empty($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '—'];
        $rows[] = ['label' => __('PHP Version'), 'value' => 'PHP '.phpversion()];
        $rows[] = [
            'label' => __('Maximum Upload Size'),
            'help'  => __('Requests up to :size (post_max_size)', ['size' => self::size(ini_get('post_max_size'))]),
            'value' => self::size(ini_get('upload_max_filesize')),
        ];

        return ['id' => 'info', 'title' => __('Info'), 'rows' => $rows];
    }

    /**
     * Requirements: PHP's extensions and functions, HEIC conversion, writable folders; each one
     * missing on a line of its own.
     */
    protected function requirements(array $data)
    {
        $rows = [];
        $installed = array_keys(array_filter($data['php_extensions']));
        $missing = array_keys(array_filter($data['php_extensions'], fn ($status) => !$status));
        $rows[] = ['label' => __('PHP Extensions'), 'help' => __('Parts of PHP that Tallport uses')] + ($missing
            ? ['value' => __(':count of :total installed', ['count' => count($installed), 'total' => count($data['php_extensions'])])]
            : ['check' => ['text' => __('All :count installed', ['count' => count($installed)]), 'title' => implode(', ', $installed)]]);
        foreach ($missing as $name) {
            $purpose = config('installer.optional.'.strtolower($name));
            $rows[] = [
                'label' => $name.($purpose ? ' '.__('(optional)') : ''),
                'help'  => $purpose ? __('Needed for').': '.__($purpose) : null,
                'badge' => ['tone' => $purpose ? 'warning' : 'danger', 'text' => __('Not found')],
            ];
        }
        $heic = \App\Misc\AttachmentImages::converter(true);
        $rows[] = [
            'label' => __('HEIC Images').' '.__('(optional)'),
            'help'  => __('iPhone photos are converted on the server by ImageMagick with HEIC support. Without it, browsers decode them, which is slower.'),
        ] + ($heic ? ['check' => ['text' => __('Converted on the server'), 'title' => $heic]] : ['badge' => ['tone' => 'warning', 'text' => __('Not found')]]);
        $quick = \App\Ai\Bergamot::unavailable();
        $rows[] = [
            'label' => __('Quick Translations').' '.__('(optional)'),
            'help'  => __('Customers\' messages are translated to English on the server at once, and English replies for their preview, until the AI\'s translation is ready. A language\'s models are downloaded from Mozilla when it\'s first needed.'),
        ] + ($quick ? ['badge' => ['tone' => 'warning', 'text' => $quick]] : ['check' => ['text' => __('Available'), 'title' => implode(', ', array_map(fn ($pair) => str_replace('_', ' → ', $pair), array_keys(\App\Ai\Bergamot::models())))]]);

        $missing_functions = array_keys(array_filter($data['functions'], fn ($status) => !$status));
        $rows[] = ['label' => __('PHP Functions'), 'help' => __('Some hosts turn these off; Tallport needs them')] + ($missing_functions
            ? ['value' => __(':count of :total available', ['count' => count($data['functions']) - count($missing_functions), 'total' => count($data['functions'])])]
            : ['check' => ['text' => __('All :count available', ['count' => count($data['functions'])]), 'title' => implode(', ', array_keys($data['functions']))]]);
        foreach ($missing_functions as $name) {
            $rows[] = ['label' => $name, 'badge' => ['tone' => 'danger', 'text' => __('Not found')]];
        }

        $unwritable = array_keys(array_filter($data['permissions'], fn ($permission) => !$permission['status']));
        $writable = array_merge(array_diff(array_keys($data['permissions']), $unwritable), $data['public_symlink_exists'] ? ['public/storage'] : [], $data['env_is_writable'] ? ['.env'] : []);
        $all = count($data['permissions']) + 2;
        $rows[] = [
            'label' => __('Folders'),
            'help'  => __('These folders must be writable by web server user (:user).', ['user' => function_exists('get_current_user') ? get_current_user() : '']),
        ] + (count($writable) == $all
            ? ['check' => ['text' => __('All :count writable', ['count' => count($writable)]), 'title' => implode(', ', $writable)]]
            : ['value' => __(':count of :total writable', ['count' => count($writable), 'total' => $all])]);
        foreach (array_merge($unwritable, $data['public_symlink_exists'] ? [] : ['public/storage'], $data['env_is_writable'] ? [] : ['.env']) as $path) {
            $rows[] = ['label' => $path, 'badge' => ['tone' => 'danger', 'text' => $path == 'public/storage' ? __('Not found') : __('Not writable')]];
        }

        return ['id' => 'requirements', 'title' => __('Requirements'), 'rows' => $rows];
    }

    /**
     * Matrix: each mailbox's identity, when there are any.
     */
    protected function matrix()
    {
        if (!\Schema::hasTable('matrix_mailboxes')) {
            return null;
        }
        $rows = [];
        foreach (\App\Matrix\MatrixMailbox::with('mailbox')->whereNotNull('active_mailbox_id')->get() as $identity) {
            $rows[] = [
                'label' => $identity->mailbox->name,
                'url'   => route('mailboxes.matrix', ['id' => $identity->mailbox->getSlug()]),
                'help'  => array_values(array_filter([
                    $identity->user_id,
                    __('Last successful sync').': '.($identity->last_synced_at ? $identity->last_synced_at->diffForHumans() : __('Never')),
                    $identity->status === 'verification' ? __('This device is unverified. You can still send and receive messages.') : null,
                    $identity->error ? __('Check the Matrix connection and device verification.') : null,
                ])),
                'badge' => [
                    'tone' => $identity->isVerified() && !$identity->error ? 'success' : 'warning',
                    'text' => $identity->status === 'disabled' ? __('Disabled') : ($identity->isReady() ? __('Connected') : __('Verify this device')),
                ],
            ];
        }

        return $rows ? ['id' => 'matrix', 'title' => 'Matrix', 'rows' => $rows] : null;
    }

    /**
     * A background task: its name, what it does, and whether and when it ran.
     */
    protected function task(array $command)
    {
        [$name, $purpose] = SystemController::taskName($command['name']);
        $ran = fn ($time) => __('Last ran :time', ['time' => $time->diffForHumans()]);
        if ($command['status'] == 'success') {
            $value = !empty($command['last_successful_run']) ? $ran($command['last_successful_run']) : self::plain($command['status_text']);
        } elseif ($command['status'] == 'restarting') {
            $value = __('Restarting');
        } elseif (array_key_exists('last_run', $command)) {
            $value = empty($command['last_run']) ? __('Hasn\'t run yet') : $ran($command['last_run']);
        } else {
            $value = null;
        }

        return [
            'name'       => $name,
            'help'       => ($purpose ? $purpose.' · ' : '').$command['name'],
            'note'       => $command['status'] != 'success' && !array_key_exists('last_run', $command) ? self::plain($command['status_text']) : null,
            'value'      => $value,
            'running'    => $command['status'] == 'success',
            'restarting' => $command['status'] == 'restarting',
            'fetchNow'   => $command['name'] == 'tallport:fetch-emails',
        ];
    }

    protected function queuedJob(\App\Job $job)
    {
        [$name, $conversation, $last_thread] = $this->jobInfo($job->getPayloadDecoded(), $job);
        $details = $this->jobDetails($job, $conversation, $last_thread);
        if ($job->attempts > 0) {
            $details[] = ['text' => trans_choice('Tried once|Tried :count times', $job->attempts)];
            $details[] = ['text' => __('Next attempt in :time', ['time' => \Illuminate\Support\Carbon::make(is_numeric($job->available_at) ? '@'.$job->available_at : $job->available_at)->diffForHumans(['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1])])];
        }

        return [
            'id'       => (string) $job->id,
            'name'     => $name,
            'details'  => $details,
            'logUrl'   => $job->attempts > 0 && $last_thread ? route('logs', ['name' => 'out_emails', 'thread_id' => $last_thread->id]) : null,
            'mayRetry' => $job->attempts > 0,
        ];
    }

    protected function failedJob(\App\FailedJob $job)
    {
        [$name, $conversation, $last_thread] = $this->jobInfo($job->getPayloadDecoded(), $job);
        $details = $this->jobDetails($job, $conversation, $last_thread);
        $details[] = ['text' => __('Failed At').': '.User::dateFormat($job->failed_at, 'M j, Y H:i')];

        return [
            'id'      => (string) $job->id,
            'name'    => $name,
            'details' => $details,
            'logUrl'  => $last_thread ? route('logs', ['name' => 'out_emails', 'thread_id' => $last_thread->id]) : null,
        ];
    }

    /**
     * A job's conversation (a link) and its queue.
     */
    protected function jobDetails($job, $conversation, $last_thread)
    {
        $details = [];
        if ($conversation) {
            $details[] = ['text' => __('Conversation').' #'.$conversation->number, 'url' => route('conversations.view', ['id' => $last_thread->conversation_id]).'#thread-'.$last_thread->id];
        }
        $details[] = ['text' => __('Queue').': '.$job->queue];

        return $details;
    }

    /**
     * A job in words ("Send reply to customer"), its conversation and last message.
     */
    protected function jobInfo($payload, $job)
    {
        $name = $payload ? \Illuminate\Support\Str::ucfirst(strtolower(\Illuminate\Support\Str::headline(class_basename($payload['displayName'])))) : '';
        if ($payload && $payload['displayName'] == 'App\Jobs\TriggerAction' && !empty($payload['data']['command'])) {
            $name .= ' ('.\App\Job::getTriggerActionName($payload).')';
        }
        $command = null;
        $last_thread = null;
        if ($payload && \Str::startsWith($payload['displayName'], 'App\Jobs\Send')) {
            $command = $job->getCommand();
            if ($command && !empty($command->conversation) && !empty($command->threads)) {
                $last_thread = \App\Thread::getLastThread($command->threads);
            }
        }

        return [$name, $last_thread ? $command->conversation : null, $last_thread];
    }

    /**
     * The database as people know it: "MariaDB 11.8.6".
     */
    protected static function database()
    {
        $driver = \DB::connection()->getPDO()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $version = (string) \DB::connection()->getPDO()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $name = str_contains(strtolower($version), 'mariadb') ? 'MariaDB' : (['mysql' => 'MySQL', 'pgsql' => 'PostgreSQL', 'sqlite' => 'SQLite'][$driver] ?? ucfirst($driver));
        // Older MariaDB reports "5.5.5-10.11.6-MariaDB"; PostgreSQL "17.2 (Debian 17.2-1)".
        $version = preg_match('#(\d+\.\d+(?:\.\d+)?)#', preg_replace('#^5\.5\.5-#', '', $version), $match) ? $match[1] : $version;

        return $name.' '.$version;
    }

    /**
     * Retention (Settings » Retention): the last night's run and what waits to be deleted.
     */
    protected static function retention()
    {
        $pending = \App\Retention\Retention::isEnabled() ? \App\Retention\Retention::pending() : null;
        if (!$pending) {
            return __('Off');
        }
        $last = \Option::get(\App\Retention\Retention::LAST_RUN_OPTION);
        $parts = [];
        if (!empty($last['at'])) {
            $parts[] = __('Last run :date: :expired expired, :deleted deleted for good.', [
                'date'    => User::dateFormat($last['at'], 'M j, H:i'),
                'expired' => $last['expired'] ?? 0,
                'deleted' => ($last['deleted'] ?? 0) + ($last['trash'] ?? 0) + ($last['spam'] ?? 0),
            ]);
        }
        if ($pending['count']) {
            $parts[] = __(':count waiting, the first to be deleted on :date.', ['count' => $pending['count'], 'date' => User::dateFormat($pending['next'], 'M j, Y')]);
        }

        return implode(' ', $parts);
    }

    /**
     * "64M" as "64 MB".
     */
    protected static function size($size)
    {
        return preg_replace('#^(\d+)\s*([KMG])$#i', '$1 $2B', trim((string) $size));
    }

    /**
     * Status text written for HTML (SystemController::statusData()) as plain text.
     */
    protected static function plain($html)
    {
        return trim(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5));
    }
}
