<?php

namespace Tests\Feature;

use App\Misc\BrowserApp;
use Tests\FeatureTestCase;

/**
 * Keyboard shortcuts: on unless a user turns them off; ? lists them (public/js/app/shortcuts.js).
 */
class KeyboardShortcutsTest extends FeatureTestCase
{
    public function testOnUnlessTurnedOff()
    {
        $user = $this->createUser();
        $mailbox = $this->createMailbox([$user]);

        // The app follows them, and the account menu shows them (js/app/sidebar.js).
        $this->assertTrue($this->accountData($this->actingAs($user)->get($mailbox->url())->assertOk())['shortcuts']);

        $this->assertTrue($this->preferencesPage($this->get(route('own.preferences')))['preferences']['list'][0]['keyboardShortcuts']);
        $this->assertNull($this->changePreferences($user, ['keyboardShortcuts' => false]));
        $this->assertFalse($user->fresh()->hasKeyboardShortcuts());

        $this->assertFalse($this->accountData($this->actingAs($user->fresh())->get($mailbox->url()))['shortcuts']);
    }

    /**
     * The composers' keys and the sheet's are one definition.
     */
    public function testTheSendKeys()
    {
        $config = BrowserApp::config($this->createUser());

        $this->assertSame(['chat' => ['Enter', 'Mod+Enter'], 'message' => ['Mod+Enter']], $config['send_keys']);
        $this->assertSame('Shift+Enter', $config['chat_new_line']);
        $this->assertSame(['chat' => 'submit', 'message' => 'newline'], $config['editor_enter']);
    }

    /**
     * Each word the sheet shows is one the app has, in the user's language.
     */
    public function testTheSheetsWords()
    {
        preg_match('/function groups\(\) \{.*?\n\}/s', file_get_contents(public_path('js/app/shortcuts.js')), $groups);
        preg_match_all("/label\('(\w+)'\)|\['(shortcuts_\w+)'/", $groups[0], $keys);
        $keys = array_filter(array_merge($keys[1], $keys[2]));

        $this->assertGreaterThan(20, count($keys));
        $this->assertSame([], array_diff($keys, array_keys(BrowserApp::LABELS)));
    }

    public function testNoreplyPatternsFromTheEnvironmentFile()
    {
        require_once base_path('database/migrations/2026_10_11_010101_add_keyboard_shortcuts_column_to_users_table.php');
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "APP_URL=https://x\nNOREPLY_EMAILS_CUSTOM='[\"alerts\",\"Bounces@shop.example\"]'\n");

        \AddKeyboardShortcutsColumnToUsersTable::importNoreplyPatterns($file);
        @unlink($file);

        $this->assertSame(['alerts', 'bounces@shop.example'], \App\Misc\Noreply::customPatterns());
    }
}
