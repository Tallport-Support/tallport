<?php

/**
 * Parts of the application that no test exercises, on purpose.
 * Format: 'item as printed by tests/inventory.php' => 'reason'.
 */

$network = 'downloads modules from their own addresses';
$modules_on_disk = 'builds, installs or migrates modules in Modules/ and public/modules, which tests must not touch';
$oauth = 'OAuth flow with Microsoft/Google servers';

return [

    'command tallport:module-laroute' => $modules_on_disk,
    'command module:migrate'           => $modules_on_disk,
    'command tallport:clean-tmp'      => 'cleans the real system temp dir; its logic (CleanTmp::cleanDirectory) is tested on a scratch dir',

    'job App\Jobs\RestartQueueWorker' => 'calls exit() to stop the queue worker',

    // Route::redirect('/home') registers every verb; GET is tested.
    'route POST home'    => 'redirect route registered for every verb; GET is tested',
    'route PUT home'     => 'redirect route registered for every verb; GET is tested',
    'route PATCH home'   => 'redirect route registered for every verb; GET is tested',
    'route DELETE home'  => 'redirect route registered for every verb; GET is tested',
    'route OPTIONS home' => 'redirect route registered for every verb; GET is tested',
    'route QUERY home'   => 'redirect route registered for every verb; GET is tested',
];
