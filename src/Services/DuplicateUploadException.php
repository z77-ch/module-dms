<?php

namespace Z77\Module\Dms\Services;

/**
 * Upload dedupe (checksum): the target folder already holds a live document with the
 * same original name AND identical bytes — storing it again would only create a
 * duplicate. The caller surfaces this as an informational skip, never as an error.
 *
 * `$documentId` is the document that is there. It has passed no check for the person who uploads: a
 * caller that puts it into an answer judges it first (`Ui\MediaSlotTrait::pickExistingRefusal()`).
 */
final class DuplicateUploadException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $documentId)
    {
        parent::__construct($message);
    }
}
