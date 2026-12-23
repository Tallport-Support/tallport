<?php

namespace Tests\Browser;

use App\Attachment;
use App\Misc\AttachmentImages;
use App\Thread;
use Tests\BrowserTestCase;
use Tests\Concerns\BrowsesInbox;

/**
 * The files of a conversation: their thumbnails, and the viewer they open in.
 */
class AttachmentsTest extends BrowserTestCase
{
    use BrowsesInbox;

    public function test_long_subjects_and_file_names_fit_the_customer_inspector()
    {
        $subject = 'Order-'.str_repeat('1234567890', 5);
        $this->receiveEmail($this->mailbox, $this->makeEmail(['from' => 'photos@customer.example.org', 'to' => $this->mailbox->email, 'subject' => $subject]));
        $name = 'diagnostics-'.str_repeat('abcdefghij', 4).'.txt';
        $this->openFiles([$name => ['text/plain', 'Logs']]);
        $this->waitForElement('#app-inspector .attachments-list a');
        $this->waitForElement('#app-inspector .conv-sidebar-block:not(.attachments-block) a');

        $this->js('document.querySelector(".app-workspace").style.setProperty("--f-inspector-width", "220px")');
        $text = $this->js('document.querySelector("#app-inspector").innerText');
        $this->assertStringContainsString($subject, $text);
        $this->assertStringContainsString($name, $text);
        $this->assertTrue($this->js('Array.from(document.querySelectorAll("#app-inspector .sidebar-block-list a")).every(link => link.scrollWidth <= link.clientWidth)'));
    }

    /**
     * Open a conversation with a customer's message that has these files (name => [type, content]).
     */
    protected function openFiles(array $files, $html = null)
    {
        [$conversation] = $this->receiveEmails('Photos');
        $thread = $conversation->threads()->where('type', Thread::TYPE_CUSTOMER)->first();
        foreach ($files as $name => [$type, $content]) {
            Attachment::create($name, $type, null, $content, null, false, $thread->id);
        }
        $thread->has_attachments = true;
        if ($html) {
            $thread->body = $html;
        }
        $thread->save();
        $conversation->has_attachments = true;
        $conversation->save();
        $this->signIn($this->user);
        $this->open('/mailbox/support/unassigned/'.$conversation->number);
        $this->waitForElement('.f-message');

        return $conversation;
    }

    protected function picture($width, $height)
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, 0, 90, 200));
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    /**
     * Wait until the viewer shows this file.
     */
    protected function waitForViewer($title, $content)
    {
        $this->waitFor('(dialog => dialog && dialog.querySelector("h2").textContent.trim() === "'.$title.'" && !!dialog.querySelector('.json_encode($content).'))(document.querySelector("dialog[open]"))', 'The viewer shows '.$title.'.');
    }

    public function test_files_open_in_the_viewer_one_after_another()
    {
        $this->openFiles([
            'front.png'  => ['image/png', $this->picture(600, 400)],
            'notes.txt'  => ['text/plain', 'The notes.'],
            'order.eml'  => ['message/rfc822', $this->makeEmail(['from' => 'other@example.org', 'to' => 'casey@example.org', 'subject' => 'Order', 'body' => 'The order.'])],
            'voice.mp3'  => ['audio/mpeg', 'ID3'],
            'data.zip'   => ['application/zip', 'PK'],
            'back.png'   => ['image/png', $this->picture(400, 600)],
        ]);

        // A thumbnail, and its file in the viewer.
        $this->waitFor('document.querySelector(".f-message .attachment-thumbnail img")?.naturalWidth > 0', 'The picture has a thumbnail.');
        $this->click('.f-message .attachment-link');
        $this->waitForViewer('front.png', '.attachment-viewer img');
        $this->waitFor('document.querySelector(".attachment-viewer img").naturalWidth === 600', 'The whole picture shows.');
        $this->assertStringContainsString('front.png', $this->js('document.querySelector("dialog[open] a[download]").href'));
        // Saved under its own name (a bare download attribute is saved as "true").
        $this->assertSame('front.png', $this->js('document.querySelector("dialog[open] a[download]").getAttribute("download")'));

        // The next ones, in their order; what it can't show is left out.
        $this->click('dialog[open] button', 'Next');
        $this->waitForViewer('notes.txt', '.attachment-viewer iframe');
        $this->press('ArrowRight');
        $this->waitForViewer('order.eml', '.attachment-viewer iframe[sandbox="allow-popups allow-downloads"]');
        $this->press('ArrowRight');
        $this->waitForViewer('voice.mp3', '.attachment-viewer audio[controls]');
        $this->click('dialog[open] button', 'Next');
        $this->waitForViewer('back.png', '.attachment-viewer img');
        // The last one: nothing after it.
        $this->press('ArrowRight');
        $this->waitForViewer('back.png', '.attachment-viewer img');
        $this->press('ArrowLeft');
        $this->waitForViewer('voice.mp3', '.attachment-viewer audio');

        $this->press('Escape');
        $this->waitForNoElement('dialog[open]');
        $this->page_errors = array_values(array_filter($this->page_errors, fn ($error) => !str_contains($error, 'voice.mp3')));
    }

    public function test_a_picture_in_a_message_and_the_list_beside_it_open_in_the_viewer()
    {
        $conversation = $this->openFiles(['front.png' => ['image/png', $this->picture(600, 400)]], '<p>See:</p><img src="/img/logo-300.png" alt="Our sign">');

        $this->click('.f-message__image');
        $this->waitForViewer('Our sign', '.attachment-viewer img[alt="Our sign"]');
        // The message's own file after it, once: the list beside the conversation has it too.
        $this->click('dialog[open] button', 'Next');
        $this->waitForViewer('front.png', '.attachment-viewer img');
        $this->press('ArrowRight');
        $this->waitForViewer('front.png', '.attachment-viewer img');
        // A click outside closes it.
        $this->devtools('Input.dispatchMouseEvent', ['type' => 'mousePressed', 'x' => 5, 'y' => 5, 'button' => 'left', 'clickCount' => 1]);
        $this->devtools('Input.dispatchMouseEvent', ['type' => 'mouseReleased', 'x' => 5, 'y' => 5, 'button' => 'left', 'clickCount' => 1]);
        $this->waitForNoElement('dialog[open]');
    }

    public function test_an_iphone_photo_the_server_cant_convert_is_shown_by_the_browser()
    {
        \Cache::put(AttachmentImages::CONVERTER_CACHE, '', now()->addDay());
        $this->openFiles([
            'IMG_1.HEIC' => ['image/heic', file_get_contents(base_path('tests/Fixtures/images/tiny.heic'))],
            'IMG_2.HEIC' => ['image/heic', 'Not a photo.'],
        ]);

        $this->waitFor('document.querySelector(".f-message .attachment-thumbnail img")?.src.startsWith("data:image/jpeg")', 'Its thumbnail is drawn.');
        $this->waitFor('[...document.querySelectorAll(".f-message .attachment-thumbnail")][1].querySelector(".attachment-thumbnail__icon")?.checkVisibility() === true', 'A paperclip for one that can\'t be read.');
        $this->assertFalse($this->js('[...document.querySelectorAll(".f-message .attachment-thumbnail")][0].querySelector(".attachment-thumbnail__icon")?.checkVisibility() === true'));
        $this->click('.f-message .attachment-link');
        $this->waitForViewer('IMG_1.HEIC', '.attachment-viewer img');
        $this->waitFor('document.querySelector(".attachment-viewer img").src.startsWith("data:image/jpeg") && document.querySelector(".attachment-viewer img").naturalWidth > 0', 'The photo shows.');
        $this->click('dialog[open] button', 'Next');
        $this->waitFor('document.querySelector("dialog[open] .attachment-viewer")?.innerText.includes("Error occurred")', 'One that can\'t be read says so.');
    }
}
