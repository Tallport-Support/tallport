<?php

namespace App\Jmap\Types;

use App\Jmap\Blobs;
use App\Jmap\MethodError;
use App\Jmap\Session;

/**
 * Images put in an editor outside a conversation (a signature, an auto reply, a saved reply, a
 * workflow's email, a knowledge base article): uploaded (blobId), then kept where anyone may load
 * them (EditorImage/upload, as SecureController's uploads were), answering their address.
 */
class EditorImages extends Type
{
    public function upload(array $arguments)
    {
        $file = Messages::uploaded($this->user, $arguments);
        try {
            $path = \Helper::uploadFile($file);
        } catch (\Exception $e) {
            $path = '';
        } finally {
            @unlink($file->getPathname());
        }
        if (!$path) {
            throw new MethodError('invalidArguments', __('Error occurred uploading file'));
        }
        Blobs::delete($this->user, $arguments['blobId']);

        return ['accountId' => Session::ACCOUNT_ID, 'url' => \Helper::uploadedFileUrl(basename($path))];
    }
}
