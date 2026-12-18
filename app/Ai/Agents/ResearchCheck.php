<?php

namespace App\Ai\Agents;

use App\Ai\Research;
use App\Ai\Settings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\HasStructuredOutput;

/**
 * Whether a conversation reads like research (competitors, reviewers or the press gathering
 * information) rather than a customer with a need of their own, and what it asks for that the
 * documentation doesn't publish (App\Ai\Research). For the team only: it judges, never answers.
 */
class ResearchCheck extends TallportAgent implements HasStructuredOutput
{
    /**
     * The language the unpublished details are named in (the mailbox's).
     */
    public $language;

    public function __construct($language)
    {
        $this->language = $language;
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You help a support team notice when a conversation is research rather than a customer\'s need: competitors, reviewers, analysts or journalists gathering information about the business. The team sees your judgment; the customer never does. You do not need to establish who they are, only whether the conversation reads like research.',
            self::dataRules(),
            self::conversationRules(),
            'Judge the whole conversation as it stands now, the customer\'s messages above all: a first message can look innocent and a later one show the pattern.',
            'A genuine customer or prospect wants to settle what stands between them and buying or using the product. Their questions are about their own situation, follow-ups narrow what is still open, and it ends in a decision. Research is broad and systematic: questions span unrelated subjects and go deeper than any practical need, each answer brings more questions, and there is little personal context.',
            'signals: those of these that the customer\'s own words show, else empty. Strong signals:',
            '- cant_find: says they could not find, or asks to be pointed to, information that is published.',
            '- written_confirmation: explicitly asks for answers in writing, on the record, officially or from a company representative, as if to quote them. Asking to confirm how something works is not.',
            '- questionnaire: reads like a questionnaire, review checklist, audit or interview: a systematic list of questions covering the service as a whole, not a list about their own setup.',
            '- business_internals: asks how the business is run (suppliers, servers, staff, ownership, finances, processes) rather than how to use the product.',
            'Weak signals, common in thorough genuine prospects too:',
            '- many_subjects: many questions on unrelated subjects (the product, infrastructure, the company, policies, implementation).',
            '- documented: asks what the documentation excerpts plainly answer.',
            '- expert_but_lost: technically sophisticated questions (ciphers, protocols, jurisdictions, logging) from someone who says they can\'t find basic published information.',
            '- widening: follow-ups widen the scope instead of narrowing it.',
            '- no_own_need: says nothing about a situation, problem, purchase or use of their own.',
            'Against research: someone describing their own situation (where they are, their network, devices, what they need it for, a problem they had) whose questions fit it; what they need to decide on buying (price, compatibility, refunds, a trial); an existing customer (customer context, earlier conversations) reporting a problem or giving feedback. One or two plain questions, technical ones too, are normal, and so are many detailed questions from a prospect working out whether it fits their own use.',
            'level: likely with two or more strong signals that their own situation doesn\'t explain; possible with one strong signal, or weak signals from someone who says nothing of their own situation; none otherwise: weak signals alone from someone with a situation of their own are a thorough prospect or customer, not research. Always none for fewer than '.Research::MIN_QUESTIONS.' questions, and for a customer asking about their own problem with the product.',
            'questions: how many separate questions the customer has asked in the conversation. subjects: how many unrelated subjects they span. documented: how many of them the documentation excerpts plainly answer (0 without documentation).',
            'sensitive: what the customer asks about that the documentation and the team\'s replies don\'t publish and that a business usually keeps internal: infrastructure, suppliers, security measures beyond what is published, staff, finances, internal processes, unannounced plans. Whoever asks, research or not. Each a few words naming the subject, not the question (e.g. "server hosting providers"), at most '.Research::MAX_SENSITIVE.'; empty when there is none. Questions about the customer\'s own account, prices, plans, features, compatibility or using the product are not sensitive.',
            'Write sensitive in this language: '.Settings::languageName($this->language).' ('.$this->language.').',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'level'      => $schema->string()->enum(Research::LEVELS)->description('Whether the conversation reads like research.')->required(),
            'signals'    => $schema->array()->items($schema->string()->enum(Research::SIGNALS))->description('The signals of research present.')->required(),
            'questions'  => $schema->integer()->description('Separate questions the customer has asked.')->required(),
            'subjects'   => $schema->integer()->description('Unrelated subjects they span.')->required(),
            'documented' => $schema->integer()->description('Questions the documentation excerpts plainly answer.')->required(),
            'sensitive'  => $schema->array()->items($schema->string())->description('Unpublished internal details asked for, a few words each.')->required(),
        ];
    }
}
