<?php

use Illuminate\Database\Migrations\Migration;

// Not required by the migrator when it has run before.
require_once __DIR__.'/2026_10_30_010101_move_env_settings_to_options.php';

/**
 * The global API key's salt, which Generate a New API Key wrote to .env, becomes an option
 * (App\Misc\DatabaseSettings) as the other settings FreeScout kept in .env did: the value in .env
 * is saved as the option, so the key stays the same, and its line is removed.
 */
class MoveApiKeySaltToOptions extends Migration
{
    public function up()
    {
        // Tests call MoveEnvSettingsToOptions::moveToOptions() with a file of their own.
        if (app()->runningUnitTests()) {
            return;
        }
        if (\MoveEnvSettingsToOptions::moveToOptions(app()->environmentFilePath())) {
            // The cached config has the removed variable.
            \Helper::clearCache(['--doNotGenerateVars' => true]);
        }
    }

    public function down()
    {
    }
}
