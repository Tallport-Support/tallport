<?php

namespace Tests\Feature;

use App\Ai\Agents\ChatIntake;
use App\Ai\Agents\ReplyDrafter;
use App\Ai\Agents\ResearchCheck;
use App\Ai\ChatAgent;
use App\Ai\Research;
use App\Ai\Usage;
use App\Conversation;
use App\Option;
use Tests\Concerns\CallsJmap;
use Tests\FeatureTestCase;

/**
 * Research Warnings (App\Ai\Research, AI faked): a conversation that reads like research by
 * competitors, reviewers or the press, or asks for unpublished details, warns the team; their
 * answer settles it, and drafts and the AI agent hold back meanwhile.
 */
class AiResearchTest extends FeatureTestCase
{
    use CallsJmap;

    protected $agent;
    protected $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = $this->createUser(['first_name' => 'Alex']);
        $this->mailbox = $this->createMailbox([$this->agent]);
        Option::set('aiassistant.api_key', encrypt('sk-test'));
        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries', 'translations', 'drafts', 'closing']]);
        Option::$cache = [];
    }

    protected function judgment(array $values = [])
    {
        return array_merge(['level' => 'none', 'signals' => [], 'questions' => 1, 'subjects' => 1, 'documented' => 0, 'sensitive' => []], $values);
    }

    protected function research()
    {
        return $this->judgment([
            'level' => 'likely', 'signals' => ['many_subjects', 'questionnaire', 'cant_find', 'not_a_signal'], 'questions' => 7, 'subjects' => 4, 'documented' => 5,
            'sensitive' => ['server hosting providers'],
        ]);
    }

    /**
     * Casey writes: a new conversation, or a reply to the first.
     */
    protected function write($body, $subject = 'A few questions', $reply = false)
    {
        $this->receiveEmail($this->mailbox, $this->makeEmail(array_filter([
            'from' => 'Casey <casey@example.org>', 'to' => $this->mailbox->email, 'subject' => ($reply ? 'Re: ' : '').$subject, 'body' => $body,
            'message_id' => $reply ? null : 'first@example.org', 'in_reply_to' => $reply ? 'first@example.org' : null,
        ])));

        return Conversation::where('subject', $subject)->firstOrFail();
    }

    protected function warning(Conversation $conversation, $user = null)
    {
        return $this->result('Conversation/get', ['ids' => [(string) $conversation->id], 'properties' => ['research']], $user)['list'][0]['research'];
    }

    protected function answer(Conversation $conversation, $answer, $user = null)
    {
        return $this->result('Conversation/set', ['update' => [(string) $conversation->id => ['research/answer' => $answer]]], $user);
    }

    public function testAConversationThatReadsLikeResearchWarnsTheTeam()
    {
        $prompts = [];
        ResearchCheck::fake(function ($prompt) use (&$prompts) {
            $prompts[] = (string) $prompt;

            return $this->research();
        });

        $conversation = $this->write('Which ciphers do you use? Where is your company registered? Which hosting providers run your servers? I could not find any of this on your website.');

        $this->assertSame([
            'isResearch' => true, 'level' => 'likely', 'signals' => ['cant_find', 'questionnaire', 'many_subjects'], 'questions' => 7, 'subjects' => 4, 'documented' => 5,
            'sensitive' => ['server hosting providers'], 'answer' => null, 'answeredBy' => null, 'earlier' => null,
        ], $this->warning($conversation));
        $this->assertTrue(Research::flagged($conversation->fresh()));
        // It read the customer's message, and how often they wrote before.
        $this->assertCount(1, $prompts);
        $this->assertStringContainsString('Which ciphers do you use?', $prompts[0]);
        $this->assertStringContainsString("<customer_history>\n{\"earlier_conversations\":0}", $prompts[0]);
        $this->assertSame(Usage::FEATURE_RESEARCH, Usage::where('conversation_id', $conversation->id)->value('feature'));
        ResearchCheck::assertPrompted(fn ($prompt) => $prompt->agent->language == 'en');
    }

    /**
     * Each message is judged with the whole conversation: an innocent first one gets no warning, the
     * third shows the pattern. Unpublished details alone are a warning of their own, not research.
     */
    public function testEachCustomerMessageIsJudgedAgain()
    {
        ResearchCheck::fake([$this->judgment(), $this->judgment(['sensitive' => ['payment processor']]), $this->research()]);

        $conversation = $this->write('Does your service work on Linux?');
        $this->assertNull($this->warning($conversation));

        $this->write('Thanks. Which company processes your payments?', 'A few questions', true);
        $this->assertSame(['isResearch' => false, 'sensitive' => ['payment processor']], array_intersect_key($this->warning($conversation), array_flip(['isResearch', 'sensitive'])));
        $this->assertFalse(Research::flagged($conversation->fresh()));

        $this->write('And what are your ciphers, your jurisdiction and your logging policy? I need it in writing.', 'A few questions', true);
        $this->assertSame('likely', $this->warning($conversation)['level']);
        ResearchCheck::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Does your service work on Linux?') && str_contains($prompt->prompt, 'logging policy'));

        // The AI failing: the last judgment stays.
        ResearchCheck::fake(fn () => throw new \RuntimeException('Down'));
        $this->write('One more thing: how many staff do you have?', 'A few questions', true);
        $this->assertSame('likely', $this->warning($conversation)['level']);
    }

    /**
     * The AI's level keeps to its rules: likely takes two strong signals, the weak ones alone count
     * only from someone without a need of their own, and fewer than three questions are no research.
     */
    public function testTheLevelKeepsToItsRules()
    {
        ResearchCheck::fake([
            $this->judgment(['level' => 'likely', 'signals' => ['cant_find', 'many_subjects'], 'questions' => 5]),
            $this->judgment(['level' => 'likely', 'signals' => ['many_subjects', 'widening', 'no_own_need'], 'questions' => 5]),
            $this->judgment(['level' => 'possible', 'signals' => ['many_subjects', 'widening'], 'questions' => 5]),
            $this->judgment(['level' => 'likely', 'signals' => ['cant_find', 'questionnaire'], 'questions' => 2]),
        ]);

        $conversation = $this->write('Which ciphers do you use, and where are you registered? I could not find it.');
        $this->assertSame('possible', $this->warning($conversation)['level']);
        $this->write('And your servers, your staff and your logs?', 'A few questions', true);
        $this->assertSame('possible', $this->warning($conversation)['level']);
        $this->write('Does it work on Linux, and with the router I have at home?', 'A few questions', true);
        $this->assertNull($this->warning($conversation));
        $this->write('Which ciphers, and which jurisdiction?', 'A few questions', true);
        $this->assertNull($this->warning($conversation));
    }

    /**
     * Not asked: switched off for the mailbox (its warnings hidden too), a short message without a
     * question, or an auto-responder's.
     */
    public function testWhenItIsntAsked()
    {
        $prompts = 0;
        ResearchCheck::fake(function () use (&$prompts) {
            $prompts++;

            return $this->research();
        });
        $conversation = $this->write('What ciphers do you use?');
        $this->assertSame(1, $prompts);

        $this->write('Thanks, noted.', 'A few questions', true);
        $this->receiveEmail($this->mailbox, $this->makeEmail([
            'from' => 'Casey <casey@example.org>', 'to' => $this->mailbox->email, 'subject' => 'Automatic reply: A few questions',
            'in_reply_to' => 'first@example.org', 'body' => 'I am out of the office. Questions? Ask my colleague.', 'headers' => ['Auto-Submitted' => 'auto-replied'],
        ]));

        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries', 'translations', 'drafts', 'closing', 'research']]);
        Option::$cache = [];
        $this->write('And where are your servers?', 'A few questions', true);
        $this->assertNull($this->warning($conversation));
        $this->assertFalse(Research::flagged($conversation->fresh()));

        $this->assertSame(1, $prompts);
    }

    /**
     * Genuine hides it (with Undo) and ends the checks; Research keeps it, and the customer's later
     * conversations start out flagged, until someone says Genuine there.
     */
    public function testTheTeamsAnswerSettlesIt()
    {
        $prompts = 0;
        ResearchCheck::fake(function () use (&$prompts) {
            $prompts++;

            return $this->research();
        });
        $conversation = $this->write('What ciphers do you use?');

        $this->assertArrayHasKey((string) $conversation->id, $this->answer($conversation, 'genuine')['updated']);
        $this->assertNull($this->warning($conversation));
        $this->assertFalse(Research::flagged($conversation->fresh()));
        $this->write('And where are your servers?', 'A few questions', true);
        $this->assertSame(1, $prompts);

        // Taken back, then marked as research: kept, by Alex.
        $this->answer($conversation, null);
        $this->assertSame('likely', $this->warning($conversation)['level']);
        $this->answer($conversation, 'research');
        $warning = $this->warning($conversation);
        $this->assertSame(['research', (string) $this->agent->id, null], [$warning['answer'], $warning['answeredBy'], $warning['earlier']]);

        // Casey's next conversation: flagged before the AI says anything.
        ResearchCheck::fake([$this->judgment()]);
        $later = $this->write('Is there a discount for students?', 'Discounts');
        $this->assertSame(['isResearch' => true, 'level' => null, 'earlier' => $conversation->number], array_intersect_key($this->warning($later), array_flip(['isResearch', 'level', 'earlier'])));
        $this->assertTrue(Research::flagged($later->fresh()));
        ResearchCheck::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '"earlier_conversations":1'));

        // Genuine there: Casey's mark is gone; Undo brings it back.
        $this->answer($later, 'genuine');
        $this->assertNull($this->warning($later));
        $this->assertNull($conversation->customer->fresh()->getMeta(Research::META));
        $this->answer($later, null);
        $this->assertSame($conversation->number, $this->warning($later)['earlier']);

        $this->assertSame('invalidProperties', $this->jmap([['Conversation/set', ['update' => [(string) $later->id => ['research/answer' => 'maybe']]], 's']])['s'][1]['notUpdated'][(string) $later->id]['type']);
        $stranger = $this->createUser();
        $this->assertSame('notFound', $this->jmap([['Conversation/set', ['update' => [(string) $later->id => ['research/answer' => 'genuine']]], 's']], $stranger)['s'][1]['notUpdated'][(string) $later->id]['type']);
    }

    /**
     * While it reads like research, a draft points to the documentation instead of restating it.
     */
    public function testDraftsPointToTheDocumentation()
    {
        $this->assertStringNotContainsString('reads like research', (new ReplyDrafter('en'))->instructions());
        $this->assertStringContainsString('reads like research', (new ReplyDrafter('en', false, true))->instructions());

        Option::set('aiassistant.mailbox_features_off', [$this->mailbox->id => ['summaries', 'translations', 'closing']]);
        Option::$cache = [];
        ResearchCheck::fake([$this->research()]);
        $conversation = $this->write('What ciphers do you use?');
        ReplyDrafter::fake([json_encode(['draft' => 'Our ciphers: https://example.org/docs/ciphers', 'translation' => '', 'language' => 'en', 'confidence' => 'high', 'documentation_urls' => [], 'staff_notes' => []])]);
        \App\Ai\Drafts::draft($conversation->fresh(), 'en');
        ReplyDrafter::assertPrompted(fn ($prompt) => $prompt->agent->research === true);
    }

    /**
     * The AI agent hands what reads like research to the team at once, without its questions.
     */
    public function testTheAiAgentHandsOverAtOnce()
    {
        Option::set('aiassistant.mailbox_agent_channels', [$this->mailbox->id => ['email']]);
        Option::$cache = [];
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\AiChatAgentSilence::class]);
        ChatIntake::fake()->preventStrayPrompts();
        ResearchCheck::fake([$this->research()]);

        $conversation = $this->write('Which ciphers do you use? Where is your company registered? I could not find it on your website.')->fresh();

        $this->assertFalse(ChatAgent::handles($conversation));
        $this->assertNull($conversation->user_id);
        $this->assertTrue(Research::flagged($conversation));
        // Nothing went to Casey.
        $this->assertCount(0, $this->sentEmailsTo('casey@example.org'));
        ChatIntake::assertNeverPrompted();
        ResearchCheck::assertPrompted(fn () => true);
    }
}
