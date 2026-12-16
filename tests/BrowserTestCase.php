<?php

namespace Tests;

use HeadlessChromium\AutoDiscover;
use HeadlessChromium\BrowserFactory;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\JavascriptException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;

/**
 * Base for tests of the app the browser runs (public/js/app), in a real Chrome driven from PHP
 * (chrome-php/chrome, dev/). Each test has a site of its own on 127.0.0.1 (Support/browser-server.php)
 * with its own SQLite database and storage folder, which the test shares: it makes the models
 * it needs and checks what the browser's changes did, as in other feature tests. Emails the browser's
 * user sends wait in the jobs table (runQueue() sends them, captured).
 *
 * Skipped without Chrome; BROWSER_TESTS=1 (releases, CI) fails instead, BROWSER_TESTS=0 leaves
 * them out. CHROME_PATH says where Chrome is, if not in the PATH. A failed test leaves a screenshot
 * in coverage/browser, and says what the page asked of the site last and what that logged.
 *
 * Any error the page or the site runs into fails the test.
 */
abstract class BrowserTestCase extends FeatureTestCase
{
    /**
     * How long something may take to show (seconds), on a slow machine too.
     */
    const PATIENCE = 20;

    /**
     * Without a transaction: the site reads what the test writes.
     */
    protected $connectionsToTransact = [];

    /**
     * This run's folder (the empty database, compiled code), and Chrome.
     */
    private static $run_folder;
    private static $chrome;

    protected $database;

    protected $server;
    protected $server_input;

    /**
     * The site's address, http://127.0.0.1:port.
     */
    protected $site;

    /**
     * A browser profile of the test's own, and its tab.
     */
    protected $profile;
    protected $page;

    /**
     * What went wrong in the page.
     */
    protected $page_errors = [];

    /**
     * What the page is fetching (request ID => [page load's ID, address]), and when it last began or ended one.
     */
    protected $fetching = [];
    protected $fetched_at = 0;

    protected function setUp(): void
    {
        if (getenv('BROWSER_TESTS') === '0') {
            $this->markTestSkipped('Left out (BROWSER_TESTS=0).');
        }
        if (!is_executable((new AutoDiscover())->guessChromeBinaryPath())) {
            getenv('BROWSER_TESTS') ? $this->fail('Chrome is not installed (CHROME_PATH).') : $this->markTestSkipped('Chrome is not installed (CHROME_PATH).');
        }
        parent::setUp();

        // What the site caches and who it knows, the test does too.
        $storage = $this->app->storagePath();
        foreach (['framework/cache/data', 'framework/sessions', 'framework/views'] as $folder) {
            mkdir($storage.'/'.$folder, 0777, true);
        }
        config(['cache.default' => 'file', 'cache.stores.file.path' => $storage.'/framework/cache/data', 'cache.stores.file.lock_path' => $storage.'/framework/cache/data']);
        $this->app['cache']->forgetDriver('file');
        $this->app['cache']->forgetDriver('array');
        // Files (attachments) too, where the site keeps them.
        foreach (['local' => '/app/public', \App\Attachment::DISK => '/app'] as $disk => $folder) {
            config(['filesystems.disks.'.$disk.'.root' => $storage.$folder]);
            \Storage::forgetDisk($disk);
        }

        $this->startSite($storage);
        $this->openBrowser();
    }

    protected function tearDown(): void
    {
        if ($this->page && $this->hasFailed()) {
            $this->keepScreenshot();
        }
        if ($this->profile) {
            self::$chrome->getConnection()->sendMessageSync(new Message('Target.disposeBrowserContext', ['browserContextId' => $this->profile]));
        }
        if ($this->server) {
            fclose($this->server_input);
            proc_close($this->server);
        }
        $this->page = $this->profile = $this->server = null;

        parent::tearDown();

        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->database.$suffix);
        }
    }

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->js('1');
        $this->assertSame([], $this->page_errors, 'The page ran without errors.');
        $logs = implode('', array_map('file_get_contents', glob($this->app->storagePath('logs/*.log'))));
        $this->assertSame('', $logs, 'The site logged no errors.');
    }

    /**
     * The test's own database file, a copy of an empty one made once per run.
     */
    protected function refreshApplication()
    {
        $this->app = $this->createApplication();

        if (!self::$run_folder) {
            self::$run_folder = sys_get_temp_dir().'/tallport-browser-'.getmypid().'-'.uniqid();
            mkdir(self::$run_folder.'/opcache', 0700, true);
            mkdir(self::$run_folder.'/migrate/logs', 0700, true);
            register_shutdown_function(fn () => (new Filesystem())->deleteDirectory(self::$run_folder));
            $storage = $this->app->storagePath();
            $this->app->useStoragePath(self::$run_folder.'/migrate');
            $this->useDatabase(self::$run_folder.'/empty.sqlite');
            $this->app[Kernel::class]->call('migrate:fresh', ['--force' => true]);
            // An installation has made this file by now; a fresh checkout would at the first page, and
            // log that. Gone again after the run: it has the site's address.
            $vars = public_path('js/builds/vars.js');
            if (!file_exists($vars)) {
                \Storage::fake(config('filesystems.default'));
                $this->app[Kernel::class]->call('tallport:generate-vars');
                register_shutdown_function(fn () => @unlink($vars));
            }
            $this->app['db']->purge('sqlite');
            $this->app->useStoragePath($storage);
        }
        $this->database = self::$run_folder.'/'.uniqid('site').'.sqlite';
        copy(self::$run_folder.'/empty.sqlite', $this->database);
        $this->useDatabase($this->database);
    }

    /**
     * An error the browser reports that's meant to happen (the site refused something): it did, and
     * doesn't fail the test.
     */
    protected function expectPageError($text)
    {
        $expected = array_filter($this->page_errors, fn ($error) => str_contains($error, $text));
        $this->assertNotEmpty($expected, 'The browser reports '.$text.'.');
        $this->page_errors = array_values(array_diff($this->page_errors, $expected));
    }

    private function useDatabase($file)
    {
        touch($file);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $file]);
        $this->app['db']->purge('sqlite');
        $this->app['db']->setDefaultConnection('sqlite');
    }

    private function startSite($storage)
    {
        $log = $storage.'/server.log';
        $this->server = proc_open(
            [PHP_BINARY, __DIR__.'/Support/browser-server.php', $log, self::$run_folder.'/opcache'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $log, 'a']],
            $pipes,
            null,
            // phpunit.xml's "false" is an empty value, which proc_open() leaves out.
            array_merge(array_map(fn ($value) => $value === '' ? 'false' : $value, getenv()), [
                'BROWSER_TEST_STORAGE' => $storage, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->database,
                'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'file', 'QUEUE_CONNECTION' => 'database',
            ])
        );
        $this->server_input = $pipes[0];
        $port = (int) fgets($pipes[1]);
        $this->assertGreaterThan(0, $port, 'The site started: '.@file_get_contents($log));
        $this->site = 'http://127.0.0.1:'.$port;
        config(['app.url' => $this->site]);
        \URL::forceRootUrl($this->site);
        \URL::forceScheme('http');
    }

    private function openBrowser()
    {
        self::$chrome ??= (new BrowserFactory())->createBrowser([
            'windowSize' => [1400, 900], 'sendSyncDefaultTimeout' => 15000, 'startupTimeout' => 30,
            'customFlags' => ['--lang=en-US', '--disable-extensions', '--no-default-browser-check'],
        ]);
        $connection = self::$chrome->getConnection();
        $this->profile = $connection->sendMessageSync(new Message('Target.createBrowserContext'))['result']['browserContextId'];
        $target = $connection->sendMessageSync(new Message('Target.createTarget', ['url' => 'about:blank', 'browserContextId' => $this->profile]));
        $this->page_errors = [];
        $this->useTab($target['result']['targetId']);
    }

    /**
     * Go on in this tab, with its errors kept.
     */
    private function useTab($target)
    {
        $this->page = self::$chrome->getPage($target);
        $session = $this->page->getSession();
        $session->on('method:Runtime.exceptionThrown', function ($params) {
            $details = $params['exceptionDetails'];
            $this->page_errors[] = $details['exception']['description'] ?? $details['text'];
        });
        $session->on('method:Log.entryAdded', function ($params) {
            if ($params['entry']['level'] == 'error') {
                $this->page_errors[] = $params['entry']['text'].' '.($params['entry']['url'] ?? '');
            }
        });
        $session->on('method:Network.requestWillBeSent', function ($params) {
            // The app's push stays open.
            if (!str_contains($params['request']['url'], '/jmap/eventsource')) {
                $this->fetching[$params['requestId']] = [$params['loaderId'], $params['request']['url']];
                $this->fetched_at = microtime(true);
            }
        });
        foreach (['loadingFinished', 'loadingFailed'] as $event) {
            $session->on('method:Network.'.$event, function ($params) {
                if (isset($this->fetching[$params['requestId']])) {
                    unset($this->fetching[$params['requestId']]);
                    $this->fetched_at = microtime(true);
                }
            });
        }
        // What the page before still fetched, it doesn't hear of any more.
        $session->on('method:Page.frameNavigated', function ($params) {
            if (empty($params['frame']['parentId'])) {
                $this->fetching = array_filter($this->fetching, fn ($request) => $request[0] == $params['frame']['loaderId']);
            }
        });
        $this->devtools('Log.enable');
        $this->devtools('Network.enable');
        // As the window in front, whichever tab that is.
        $this->devtools('Emulation.setFocusEmulationEnabled', ['enabled' => true]);
    }

    /**
     * A Chrome DevTools command to the tab (https://chromedevtools.github.io/devtools-protocol).
     */
    protected function devtools($method, array $params = [])
    {
        $response = $this->page->getSession()->sendMessageSync(new Message($method, $params));
        $this->assertTrue($response->isSuccessful(), $method.': '.$response->getErrorMessage());

        return $response['result'] ?? [];
    }

    /**
     * Sign in as the user, without the sign-in page (SignInTest has that); confirmed: with the
     * password given again just now, as the security pages want it.
     */
    protected function signIn($user, $confirmed = false)
    {
        $session = new \Illuminate\Session\Store(config('session.cookie'), new \Illuminate\Session\FileSessionHandler(new Filesystem(), $this->app->storagePath('framework/sessions'), 120));
        $session->start();
        $session->put(\Auth::guard('web')->getName(), $user->id);
        if ($confirmed) {
            $session->put('auth.password_confirmed_at', time());
        }
        $session->save();
        $encrypter = $this->app['encrypter'];
        $value = $encrypter->encrypt(\Illuminate\Cookie\CookieValuePrefix::create($session->getName(), $encrypter->getKey()).$session->getId(), false);
        $this->devtools('Network.setCookie', ['name' => $session->getName(), 'value' => rawurlencode($value), 'url' => $this->site, 'httpOnly' => true]);
    }

    /**
     * Open an address of the site as from the address bar, and wait until the page is drawn.
     */
    protected function open($url)
    {
        $this->devtools('Page.navigate', ['url' => str_starts_with($url, 'http') ? $url : $this->site.$url]);
        $this->waitFor('document.readyState === "complete" && location.href !== "about:blank" && !document.querySelector(".app-loading")', 'The page '.$url.' is drawn.');
    }

    /**
     * What a JavaScript expression is in the page (awaited, if it's a promise).
     */
    protected function js($expression)
    {
        return $this->page->evaluate($expression)->getReturnValue(30000);
    }

    /**
     * Wait until a JavaScript expression is true: its value.
     */
    protected function waitFor($expression, $message = '', $patience = self::PATIENCE)
    {
        $until = microtime(true) + $patience;
        do {
            try {
                $value = $this->js($expression);
            } catch (JavascriptException|CommunicationException $e) {
                // E.g. the page is being left.
                $value = null;
            }
            if ($value) {
                $this->addToAssertionCount(1);

                return $value;
            }
            usleep(30000);
        } while (microtime(true) < $until);

        $this->fail(($message ?: 'In time, this is true.').' ('.$expression.(isset($e) ? ': '.$e->getMessage() : '').'; at '.$this->js('location.href').')');
    }

    /**
     * Wait until the page's address is this one (a path), or continues it with a slash.
     */
    protected function waitForPath($path)
    {
        $this->waitFor('(location.pathname + "/").startsWith("'.$path.'/")', 'The address is '.$path.'.');
    }

    /**
     * Wait until the page opened another tab at this address (a path), and go on in that one.
     */
    protected function waitForTab($path)
    {
        $until = microtime(true) + self::PATIENCE;
        do {
            foreach ($this->devtools('Target.getTargets')['targetInfos'] as $target) {
                if ($target['type'] == 'page' && ($target['browserContextId'] ?? null) == $this->profile && parse_url($target['url'], PHP_URL_PATH) == $path) {
                    $this->useTab($target['targetId']);

                    return;
                }
            }
            usleep(30000);
        } while (microtime(true) < $until);

        $this->fail('A tab opens at '.$path.'.');
    }

    /**
     * Wait until the page has asked the site for nothing for a moment: what it had to say or
     * fetch is done.
     */
    protected function settle()
    {
        $until = microtime(true) + self::PATIENCE;
        do {
            // What the browser reports is read with its answers.
            $this->js('1');
            if (!$this->fetching && microtime(true) - $this->fetched_at > 0.7) {
                $this->addToAssertionCount(1);

                return;
            }
            usleep(30000);
        } while (microtime(true) < $until);

        $this->fail('The page is done. It still fetches: '.implode(', ', array_column($this->fetching, 1)));
    }

    /**
     * An element by a CSS selector and, optionally, its exact text, as a JavaScript expression; only
     * one that's shown.
     */
    protected function element($selector, $text = null)
    {
        return '[...document.querySelectorAll('.json_encode($selector).')].find(e => e.checkVisibility()'
            .($text === null ? '' : ' && (e.innerText || e.getAttribute("aria-label") || "").trim() === '.json_encode($text)).')';
    }

    protected function waitForElement($selector, $text = null)
    {
        return $this->waitFor('!!'.$this->element($selector, $text), 'The page shows '.$selector.($text === null ? '' : ' “'.$text.'”').'.');
    }

    protected function waitForNoElement($selector, $text = null)
    {
        return $this->waitFor('!'.$this->element($selector, $text), 'The page no longer shows '.$selector.($text === null ? '' : ' “'.$text.'”').'.');
    }

    /**
     * Click an element (element()), with the mouse, as a person would: once it stands still, where
     * it's seen. One that's covered or disabled isn't clicked.
     */
    protected function click($selector, $text = null)
    {
        $place = $this->waitFor('(async () => { const e = '.$this->element($selector, $text).'; if (!e || e.disabled) { return null; } e.scrollIntoView({block: "nearest", inline: "nearest"});'
            .' const frame = () => new Promise(requestAnimationFrame); const before = e.getBoundingClientRect(); await frame(); await frame(); const r = e.getBoundingClientRect();'
            .' if (r.x !== before.x || r.y !== before.y || r.width !== before.width) { return null; } const x = r.x + r.width / 2, y = r.y + r.height / 2; const hit = document.elementFromPoint(x, y);'
            .' return hit && (e.contains(hit) || hit.contains(e)) ? [x, y] : null; })()', 'There is '.$selector.($text === null ? '' : ' “'.$text.'”').' to click.');
        foreach (['mouseMoved', 'mousePressed', 'mouseReleased'] as $type) {
            $this->devtools('Input.dispatchMouseEvent', ['type' => $type, 'x' => $place[0], 'y' => $place[1], 'button' => $type == 'mouseMoved' ? 'none' : 'left', 'clickCount' => $type == 'mouseMoved' ? 0 : 1]);
        }
    }

    /**
     * Choose an option of a select element, once it has it.
     */
    protected function select($selector, $value)
    {
        $this->waitFor('(() => { const e = '.$this->element($selector).'; if (!e || e.disabled || ![...e.options].some(option => option.value === "'.$value.'")) { return false; }'
            .' e.value = "'.$value.'"; e.dispatchEvent(new Event("change", {bubbles: true})); return true; })()', $selector.' offers '.$value.'.');
    }

    /**
     * Type text where the cursor is.
     */
    protected function type($text)
    {
        $this->devtools('Input.insertText', ['text' => $text]);
    }

    /**
     * Type text in a field, in place of what it has.
     */
    protected function fill($selector, $text)
    {
        $this->click($selector);
        $this->js($this->element($selector).'.select()');
        $this->type($text);
    }

    /**
     * Press a key: a character, or a named one (Enter, Escape, ArrowDown), with Ctrl+, Shift+ or Alt+ before it.
     */
    protected function press($keys)
    {
        $names = explode('+', $keys);
        $key = array_pop($names);
        $modifiers = array_sum(array_map(fn ($name) => ['Alt' => 1, 'Ctrl' => 2, 'Shift' => 8][$name], $names));
        $codes = ['Enter' => 13, 'Escape' => 27, 'Tab' => 9, 'Backspace' => 8, 'ArrowLeft' => 37, 'ArrowUp' => 38, 'ArrowRight' => 39, 'ArrowDown' => 40];
        $event = ['key' => $key, 'modifiers' => $modifiers, 'windowsVirtualKeyCode' => $codes[$key] ?? ord(strtoupper($key)),
            'code' => isset($codes[$key]) ? $key : (ctype_alpha($key) ? 'Key'.strtoupper($key) : '')];
        $text = $key == 'Enter' ? "\r" : (isset($codes[$key]) || $modifiers & 3 ? '' : $key);
        $this->devtools('Input.dispatchKeyEvent', ['type' => $text === '' ? 'rawKeyDown' : 'keyDown'] + $event + ($text === '' ? [] : ['text' => $text]));
        $this->devtools('Input.dispatchKeyEvent', ['type' => 'keyUp'] + $event);
    }

    /**
     * The tab's connection: offline, or each answer later by so many milliseconds.
     */
    protected function network($offline = false, $latency = 0)
    {
        $this->devtools('Network.emulateNetworkConditions', ['offline' => $offline, 'latency' => $latency, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
    }

    /**
     * Run the jobs the site queued (emails the user sent): those due, or all of them.
     */
    protected function runQueue()
    {
        \DB::table('jobs')->update(['available_at' => 0]);
        \Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'emails,default', '--stop-when-empty' => true, '--sleep' => 0]);
    }

    private function keepScreenshot()
    {
        $folder = dirname(__DIR__).'/coverage/browser';
        @mkdir($folder, 0777, true);
        $file = $folder.'/'.class_basename($this).'-'.preg_replace('/\W+/', '-', $this->getName()).'.png';
        try {
            $this->page->screenshot()->saveToFile($file, 15000);
            fwrite(STDERR, "\nScreenshot: $file\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, "\nNo screenshot: ".$e->getMessage()."\n");
        }
        foreach ($this->page_errors as $error) {
            fwrite(STDERR, 'Page error: '.$error."\n");
        }
        $requests = preg_grep('#GET /(js|css|vendor|fonts|img)/#', (array) @file($this->app->storagePath('server.log.requests')), PREG_GREP_INVERT);
        fwrite(STDERR, "The last requests:\n".implode('', array_slice($requests, -12)));
        foreach (glob($this->app->storagePath('logs/*.log')) as $log) {
            fwrite(STDERR, basename($log).":\n".substr(file_get_contents($log), 0, 3000)."\n");
        }
    }
}
