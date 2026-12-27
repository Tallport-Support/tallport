<?php

namespace App\Ai;

use App\Conversation;
use App\Thread;

/**
 * Quick translations, made on the server at once (App\Ai\Bergamot), shown until the AI's
 * translation is ready, and kept when the AI can't translate: a customer's message to English
 * (the AI's replaces it, App\Ai\Translations), and an English reply to the customer's language
 * in its preview (sent only when the AI can't translate it, public/js/app/composer.js). Only to
 * and from English, one model each way: other languages wait for the AI.
 *
 * The worker translates HTML: the markup goes where the words it was beside go. Links, email
 * addresses, @names, #tags and code get their text back afterwards, in an element of their own:
 * the model would change them, but reads them for the sense of the sentence. Emoji and code
 * blocks are in an element it doesn't read (emoji confuse it).
 */
class QuickTranslation
{
    /**
     * Tallport's languages (Settings::LANGUAGES) that Mozilla's models name otherwise; those with
     * none (Malay in Arabic script, polytonic Greek, Maltese, Kazakh) are left out by the catalogue.
     */
    const MODEL_LANGUAGES = ['ms-Latn' => 'ms', 'el-monoton' => 'el', 'no' => 'nb', 'pt-PT' => 'pt', 'pt-BR' => 'pt'];

    /**
     * What's kept as written: read by the model (first group), or not (second: emoji, flags, keycaps).
     */
    const KEEP = '/(```[\s\S]*?```|`[^`\n]*`|(?:https?:\/\/|nostr:)\S+|[\w.+-]+@[\w.-]+|[@#][\p{L}\p{M}\p{N}_.@-]+)|(\p{Regional_Indicator}{2}|[\p{Extended_Pictographic}\x{200d}\x{fe0f}\p{Emoji_Modifier}]+|\d\x{fe0f}?\x{20e3})/u';

    /**
     * A customer's messages translated together, at most this many (the latest).
     */
    const BATCH_MESSAGES = ChatTranslation::BATCH_MESSAGES;

    /**
     * A language as Mozilla's models name it, or null.
     */
    public static function modelLanguage($language)
    {
        $model = self::MODEL_LANGUAGES[$language] ?? $language;

        return $model === 'en' || Bergamot::has($model, 'en') ? $model : null;
    }

    /**
     * Whether there's a model from one language to another (Tallport's codes): to or from English.
     */
    public static function supports($from, $to)
    {
        $from = self::modelLanguage($from);
        $to = self::modelLanguage($to);

        return $from && $to && $from !== $to && in_array('en', [$from, $to]) && Bergamot::has($from, $to);
    }

    public static function installed($from, $to)
    {
        return self::supports($from, $to) && Bergamot::installed(self::modelLanguage($from), self::modelLanguage($to));
    }

    public static function install($from, $to)
    {
        Bergamot::install(self::modelLanguage($from), self::modelLanguage($to));
    }

    /**
     * Plain text translated, its lines and what's kept (KEEP) as they are.
     */
    public static function text($from, $to, $text)
    {
        $text = str_replace("\r\n", "\n", (string) $text);
        $segments = self::segments($text);
        if (!preg_match('/\p{L}/u', implode('', array_map(fn ($segment) => $segment[0] == 'text' ? $segment[1] : '', $segments)))) {
            return $text;
        }
        [$document, $root] = self::load('');
        $kept = [];
        foreach ($segments as [$kind, $value]) {
            if ($kind != 'text') {
                $root->appendChild(self::marker($document, $kept, $kind, $value));
                continue;
            }
            foreach (explode("\n", $value) as $i => $line) {
                if ($i) {
                    $root->appendChild($document->createElement('br'));
                }
                $root->appendChild($document->createTextNode($line));
            }
        }
        [$document, $root] = self::translateHtml($from, $to, self::inner($document, $root), $kept);
        foreach (iterator_to_array($root->getElementsByTagName('br')) as $br) {
            $br->parentNode->replaceChild($document->createTextNode("\n"), $br);
        }

        return trim($root->textContent);
    }

    /**
     * HTML translated, its markup and what's kept (KEEP, code) as they are.
     */
    public static function html($from, $to, $html)
    {
        [$document, $root] = self::load($html);
        $kept = [];
        foreach (iterator_to_array((new \DOMXPath($document))->query('.//text()', $root)) as $node) {
            $code = (new \DOMXPath($document))->query('ancestor::code|ancestor::pre', $node)->length > 0;
            $segments = $code ? [['unread', $node->data]] : self::segments($node->data);
            if (count($segments) == 1 && $segments[0][0] == 'text') {
                continue;
            }
            $fragment = $document->createDocumentFragment();
            foreach ($segments as [$kind, $value]) {
                $fragment->appendChild($kind == 'text' ? $document->createTextNode($value) : self::marker($document, $kept, $kind, $value));
            }
            $node->parentNode->replaceChild($fragment, $node);
        }
        [$document, $root] = self::translateHtml($from, $to, self::inner($document, $root), $kept);

        return self::inner($document, $root);
    }

    /**
     * A text's pieces: [kind, text], kind "text" (translated), "read" (kept, read by the model) or
     * "unread" (kept, not read by it).
     */
    protected static function segments($text)
    {
        $segments = [];
        $offset = 0;
        preg_match_all(self::KEEP, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            if ($match[0][1] > $offset) {
                $segments[] = ['text', substr($text, $offset, $match[0][1] - $offset)];
            }
            $segments[] = [$match[1][0] !== null ? 'read' : 'unread', $match[0][0]];
            $offset = $match[0][1] + strlen($match[0][0]);
        }
        if ($offset < strlen($text)) {
            $segments[] = ['text', substr($text, $offset)];
        }

        return $segments;
    }

    /**
     * A kept piece's element: one the model reads (span), or one it leaves as it is (kbd).
     */
    protected static function marker(\DOMDocument $document, array &$kept, $kind, $value)
    {
        $element = $document->createElement($kind == 'read' ? 'span' : 'kbd');
        $element->setAttribute('data-keep', (string) count($kept));
        $element->appendChild($document->createTextNode($value));
        $kept[] = [$kind, $value];

        return $element;
    }

    /**
     * HTML with kept pieces translated by the worker, the pieces' text back: in the copy of each
     * that's most like it (the model can repeat one); others lose their element. Throws when the
     * translation lost one.
     *
     * @return array the translation's document and its root element
     */
    protected static function translateHtml($from, $to, $html, array $kept)
    {
        [$translation] = Bergamot::translate(self::modelLanguage($from), self::modelLanguage($to), [$html]);
        [$document, $root] = self::load($translation);
        $xpath = new \DOMXPath($document);
        foreach ($kept as $id => [$kind, $value]) {
            $elements = iterator_to_array($xpath->query('.//*[@data-keep="'.$id.'"]', $root));
            if (!$elements) {
                throw new \RuntimeException('The translation left out a part kept as written.');
            }
            $likeness = array_map(function ($element) use ($value) {
                similar_text($element->textContent, $value, $percent);

                return $percent;
            }, $elements);
            $target = $elements[array_search(max($likeness), $likeness)];
            foreach ($elements as $element) {
                if ($element !== $target) {
                    while ($element->firstChild) {
                        $element->parentNode->insertBefore($element->firstChild, $element);
                    }
                    $element->parentNode->removeChild($element);
                    continue;
                }
                $text = $document->createTextNode($value);
                $element->parentNode->replaceChild($text, $element);
                // What the model doesn't read loses the space after it.
                if ($kind == 'unread' && $text->nextSibling instanceof \DOMText && preg_match('/^[\p{L}\p{N}]/u', $text->nextSibling->data)) {
                    $text->nextSibling->data = ' '.$text->nextSibling->data;
                }
            }
        }
        // Spaces the markup left doubled.
        foreach (iterator_to_array($xpath->query('.//text()[not(ancestor::pre)]', $root)) as $node) {
            $node->data = preg_replace('/ {2,}/', ' ', $node->data);
        }

        return [$document, $root];
    }

    protected static function load($html)
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><div id="tallport-quick">'.$html.'</div>', LIBXML_NONET);
        libxml_clear_errors();

        return [$document, $document->getElementById('tallport-quick')];
    }

    protected static function inner(\DOMDocument $document, \DOMElement $root)
    {
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $document->saveHTML($child);
        }

        return $html;
    }

    /**
     * Whether a customer's messages in a conversation may get quick translations into a language
     * now (App\Jobs\QuickTranslate): into English, from the customer's language, on a server
     * the worker runs on.
     */
    public static function applies(Thread $thread, $language)
    {
        $from = Translations::messageLanguage($thread);

        return $language === 'en' && $from && self::supports($from, $language)
            && !Translations::isQuick($thread, $language) && !Bergamot::unavailable();
    }

    /**
     * A customer's messages without a translation into a language: quick ones, from the language
     * each is in (as far as it's known), till the AI's replace them. The models are downloaded
     * when first needed, both ways (replies go back in that language).
     *
     * @return Thread[] the messages translated
     */
    public static function incoming(Conversation $conversation, $language)
    {
        $threads = $conversation->threads()
            ->where('type', Thread::TYPE_CUSTOMER)
            ->where('state', Thread::STATE_PUBLISHED)
            ->orderBy('id', 'desc')
            ->limit(self::BATCH_MESSAGES)
            ->get()
            ->filter(fn (Thread $thread) => Translations::isWanted($thread) && Translations::isMissing($thread, $language) && self::applies($thread, $language))
            ->reverse();
        $translated = [];
        $languages = [];
        foreach ($threads as $thread) {
            $from = Translations::messageLanguage($thread);
            $text = mb_substr(Summaries::text($thread), 0, Summaries::MAX_THREAD_CHARS);
            // Not one written in another script (an English customer whose browser is Japanese).
            if (trim($text) === '' || !ChatTranslation::mayBeIn($text, $from)) {
                continue;
            }
            try {
                self::install($from, $language);
                Translations::storeQuick($thread, $language, $from, self::text($from, $language, $text));
                $translated[] = $thread;
                $languages[$from] = true;
            } catch (\Throwable $e) {
                \Log::warning('Quick translation of thread '.$thread->id.' from '.$from.': '.$e->getMessage());
                break;
            }
        }
        foreach (array_keys($languages) as $from) {
            try {
                self::install($language, $from);
            } catch (\Throwable $e) {
                \Log::warning('Quick translation model to '.$from.': '.$e->getMessage());
            }
        }

        return $translated;
    }

    /**
     * An English reply (HTML) in the customer's language, for its preview while the AI translates
     * it, or null: none (another language, no model yet: it's downloaded for the next, the
     * worker failed). With "translated automatically" where the mailbox says so.
     */
    public static function reply(Conversation $conversation, $html, $user)
    {
        $from = ChatTranslation::agentLanguage($conversation, $user);
        $to = ChatTranslation::customerLanguage($conversation);
        if (!$to || !self::supports($from, $to) || Bergamot::unavailable()) {
            return null;
        }
        if (!self::installed($from, $to)) {
            \App\Jobs\QuickTranslationModel::dispatch($from, $to);

            return null;
        }
        try {
            $translation = self::html($from, $to, $html);
            if (Settings::translationNote($conversation->mailbox)) {
                $translation .= '<p><em>('.e(self::text($from, $to, 'Translated automatically')).')</em></p>';
            }

            return $translation;
        } catch (\Throwable $e) {
            \Log::warning('Quick translation of a reply in conversation '.$conversation->id.': '.$e->getMessage());

            return null;
        }
    }
}
