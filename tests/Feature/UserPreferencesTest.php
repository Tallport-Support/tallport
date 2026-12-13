<?php

namespace Tests\Feature;

use App\Conversation;
use App\Misc\ConversationActions;
use App\User;
use Illuminate\Http\Request;
use Tests\Concerns\ComposesReplies;
use Tests\FeatureTestCase;

/**
 * A user's own preferences: language, timezone, time format and keyboard shortcuts;
 * the status a reply leaves and where the user goes after sending, for every mailbox;
 * the accent.
 */
class UserPreferencesTest extends FeatureTestCase
{
    use ComposesReplies;

    public function testSavedAndUsedWhenReplying()
    {
        $agent = $this->createUser();
        $mailbox = $this->createMailbox([$agent]);
        $this->receiveEmail($mailbox, $this->makeEmail([
            'from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => 'Broken zipper',
        ]));
        $conversation = Conversation::where('mailbox_id', $mailbox->id)->first();

        $page = $this->preferencesPage($this->actingAs($agent)->get(route('own.preferences')));
        $this->assertSame(['Status After a Reply', 'When a Conversation Moves', 'Stay in Folder'], [$page['labels']['reply_status'], $page['labels']['stay'], $page['labels']['stay_in_folder']]);
        $this->assertSame(['pending', false], [$page['preferences']['list'][0]['replyStatus'], $page['preferences']['list'][0]['stayInConversation']]);
        $this->actingAs($agent)->get(route('users.preferences', ['id' => $this->createUser()->id]))->assertForbidden();

        $this->assertNull($this->changePreferences($agent, ['replyStatus' => 'closed', 'stayInConversation' => true]));
        $agent->refresh();
        $this->assertSame(Conversation::STATUS_CLOSED, (int) $agent->reply_status);

        // The reply: Send & Close, then this conversation again, closed (in Closed: stayed in).
        $composer = $this->composerFor($conversation, $agent);
        $this->assertSame(Conversation::STATUS_CLOSED, $composer['status']);
        $sent = $this->sendFromComposer($conversation, ['bodyHtml' => '<p>Fixed.</p>', 'status' => $composer['status']], $agent);
        $this->assertSame(url('/conversation/'.$conversation->id), $sent['nextUrl']);
        $this->assertSame(Conversation::STATUS_CLOSED, $conversation->fresh()->status);

        // An accent of one's own, else the installation's.
        \Option::set('branding.accent', 'green');
        $this->assertNull($this->changePreferences($agent, ['accent' => 'pink']));
        $this->assertSame('pink', $agent->fresh()->accent);
        $this->actingAs($agent->fresh())->get(route('own.preferences'))->assertSee('data-fruit-accent="pink"', false);
        $this->assertSame(['pink', 'green'], [$this->preferences($agent->fresh())['accent'], $this->preferences($agent->fresh())['choices']['installationAccent']]);
        $this->assertNull($this->changePreferences($agent, ['accent' => null]));
        $this->assertNull($agent->fresh()->accent);
        $this->actingAs($agent->fresh())->get(route('own.preferences'))->assertSee('data-fruit-accent="green"', false);
        $this->assertSame(['accent'], $this->changePreferences($agent, ['accent' => 'neon'])['properties']);

        // Back to Pending, and staying in the folder; nothing else is a status after a reply.
        $this->changePreferences($agent, ['replyStatus' => 'pending', 'stayInConversation' => false]);
        $this->assertSame(Conversation::STATUS_PENDING, $agent->fresh()->replyStatus());
        $this->assertFalse($agent->fresh()->stay_in_conversation);
        $this->assertSame(['replyStatus'], $this->changePreferences($agent, ['replyStatus' => 'spam'])['properties']);
        $this->assertSame(['stayInConversation'], $this->changePreferences($agent, ['stayInConversation' => 1])['properties']);
    }

    /**
     * Only a conversation leaving the folder the user is in takes them away from it: to the
     * folder's next conversation (Stay in Folder, the default), or along with it (Stay in Conversation).
     */
    public function testWhenAConversationMoves()
    {
        $agent = $this->createUser();
        $colleague = $this->createUser();
        $mailbox = $this->createMailbox([$agent, $colleague]);
        foreach (['Broken zipper', 'Late parcel'] as $subject) {
            $this->receiveEmail($mailbox, $this->makeEmail(['from' => 'casey@customer.example.org', 'to' => $mailbox->email, 'subject' => $subject]));
        }
        $zipper = Conversation::where('subject', 'Broken zipper')->first();
        $parcel = Conversation::where('subject', 'Late parcel')->first();
        $unassigned = $mailbox->folders()->where('type', \App\Folder::TYPE_UNASSIGNED)->first();
        $this->actingAs($agent);

        // Pending, then a reply: still in Unassigned, so the agent stays on it.
        $result = ConversationActions::changeStatus($parcel, Conversation::STATUS_PENDING, $agent, new Request());
        $this->assertSame($parcel->url(), $result['redirect_url']);
        $response = $this->sendReply($agent, ['mailbox_id' => $mailbox->id, 'conversation_id' => $parcel->id, 'body' => '<p>On its way.</p>', 'status' => Conversation::STATUS_PENDING]);
        $this->assertSame($parcel->url(), $response['redirect_url']);

        // Assigned to a colleague, it leaves Unassigned: the next one there.
        $result = ConversationActions::changeUser($parcel->fresh(), $colleague->id, $agent, new Request());
        $this->assertSame($zipper->url(), $result['redirect_url']);

        // Taking one is working on it: the agent stays on it, though it moved to Mine.
        $result = ConversationActions::changeUser($zipper, $agent->id, $agent, new Request());
        $this->assertSame($zipper->url(), $result['redirect_url']);

        // Sent and closed, the last one in Mine: the folder.
        $mine = $mailbox->folders()->where('type', \App\Folder::TYPE_MINE)->where('user_id', $agent->id)->first();
        $response = $this->sendReply($agent, ['mailbox_id' => $mailbox->id, 'conversation_id' => $zipper->id, 'body' => '<p>Fixed.</p>', 'status' => Conversation::STATUS_CLOSED]);
        $this->assertSame($mine->url($mailbox->id), $response['redirect_url']);

        // Staying in the conversation: along with it, back to Unassigned.
        $agent->stay_in_conversation = true;
        $agent->save();
        $result = ConversationActions::changeUser($parcel->fresh(), -1, $agent, new Request());
        $this->assertSame($parcel->url(), $result['redirect_url']);
        $this->assertSame($unassigned->id, $parcel->fresh()->folder_id);
    }

    public function testLanguageTimezoneAndTimeFormat()
    {
        $agent = $this->createUser(['locale' => 'en', 'timezone' => 'Europe/Amsterdam', 'time_format' => User::TIME_FORMAT_24]);

        // On the preferences, not the profile.
        $page = $this->preferencesPage($this->actingAs($agent)->get(route('own.preferences')));
        $this->assertSame('preferences', $page['page']);
        $shown = $page['preferences']['list'][0];
        $this->assertSame(['en', 'Europe/Amsterdam', 24, true, []], [$shown['language'], $shown['timezone'], $shown['timeFormat'], $shown['keyboardShortcuts'], $shown['untranslatedLanguages']]);
        $choices = $page['preferences']['choices'];
        $this->assertContains(['nl', 'Nederlands'], $choices['languages']);
        $this->assertContains(['America/New_York', '(GMT-04:00) Eastern Time (US)'], $choices['timezones']);
        $this->assertSame(['pending', 'Pending'], $choices['replyStatuses'][1]);
        $this->actingAs($agent)->get(route('own.profile'))->assertOk()->assertDontSee('app-preferences-data', false);
        // Settings' search finds them on Preferences.
        $keywords = \App\Misc\Sidebar::pageKeywords('preferences');
        foreach (['language', 'timezone', 'keyboard shortcuts', 'no translation needed'] as $keyword) {
            $this->assertStringContainsString($keyword, $keywords);
        }

        $this->assertNull($this->changePreferences($agent, ['language' => 'nl', 'timezone' => 'America/New_York', 'timeFormat' => 12, 'keyboardShortcuts' => false]));
        $agent->refresh();
        $this->assertSame('nl', $agent->locale);
        $this->assertSame('America/New_York', $agent->timezone);
        $this->assertSame(User::TIME_FORMAT_12, (int) $agent->time_format);
        $this->assertFalse($agent->hasKeyboardShortcuts());
        // The new language right away.
        $this->assertSame('nl', session('user_locale'));
        $this->actingAs($agent->fresh())->get(route('own.preferences'))->assertSee('Voorkeuren');
        $this->assertSame('Taal', $this->preferencesPage($this->actingAs($agent->fresh())->get(route('own.preferences')))['labels']['language']);

        // Only what there is: a known language, a real timezone, 12 or 24.
        $refused = $this->changePreferences($agent, ['language' => 'xx', 'timeFormat' => 7, 'timezone' => 'Mars/Olympus']);
        $this->assertSame(['language', 'timezone', 'timeFormat'], $refused['properties']);
        $this->assertSame(['invalidProperties', ['locale']], [$this->changePreferences($agent, ['locale' => 'de'])['type'], $this->changePreferences($agent, ['locale' => 'de'])['properties']]);
        $this->assertSame('nl', $agent->fresh()->locale);
        $this->assertSame(['forbidden'], array_column($this->preferencesApi($agent, 'Preferences/set', ['create' => ['x' => []], 'destroy' => ['singleton']])['notCreated'], 'type'));
        $this->assertSame('notFound', $this->preferencesApi($agent, 'Preferences/set', ['update' => ['other' => ['timeFormat' => 24]]])['notUpdated']['other']['type']);

        // Languages shown as written: known ones, or none.
        $this->assertNull($this->changePreferences($agent, ['untranslatedLanguages' => ['nl', 'zh-Hans', 'nl']]));
        $this->assertSame(['nl', 'zh-Hans'], $agent->fresh()->languages);
        $this->assertSame(['untranslatedLanguages'], $this->changePreferences($agent, ['untranslatedLanguages' => ['xx']])['properties']);
        $this->changePreferences($agent, ['untranslatedLanguages' => []]);
        $this->assertNull($agent->fresh()->languages);
    }
}
