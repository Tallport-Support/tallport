<?php

/**
 * What the servers of a browser test run (browser-server.php): public/index.php for the test's own
 * site. Its environment is the test's (never the installation's .env), its files are in the test's
 * storage folder, and nothing it does reaches the network.
 */
$public = dirname(__DIR__, 2).'/public';
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path !== '/' && is_file($public.$path)) {
    $types = ['js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2'];
    $type = $types[pathinfo($path, PATHINFO_EXTENSION)] ?? null;
    if (!$type) {
        return false;
    }
    // Kept by the browser for the test: each page has dozens, and each takes connections.
    header('Content-Type: '.$type);
    header('Cache-Control: max-age=3600');
    readfile($public.$path);

    return true;
}
chdir($public);
define('LARAVEL_START', microtime(true));

require __DIR__.'/../bootstrap.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->useStoragePath(getenv('BROWSER_TEST_STORAGE'));
$app->booted(function () {
    \Illuminate\Support\Facades\Hash::setRounds(4);
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Helper::$resolver = fn () => [];
    // Quick translations by a worker that answers in capitals, with the models a test puts in place.
    \App\Ai\Bergamot::$command = [PHP_BINARY, __DIR__.'/fake-translation-worker.php'];
});

$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$request = \Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
