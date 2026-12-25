<?php

namespace Hojabbr\Social\Contracts;

use Hojabbr\Social\Enums\MediaReplacement;
use Hojabbr\Social\Values\Account;
use Hojabbr\Social\Values\PublishRequest;

/**
 * A network whose already-published object can carry NEW media in place: the
 * same post, the same link, the same place in the feed, a different file.
 * Optional, and the absence carries the meaning, exactly as with
 * {@see SupportsDeletion} and {@see SupportsCoverUpdate}. Instagram does not
 * implement it: a Reel's video is fixed when its container is created.
 */
interface SupportsMediaReplacement
{
    /**
     * Replace one published object's media with the request's first media item,
     * and its caption with the request's body. The body is sent again because
     * the networks that can do this clear the caption when a replacement omits
     * it.
     *
     * Never throws, for the same reason delete() does not: a caller walking
     * several posts has to be able to continue past one failure. `Missing`
     * means the network confirmed the object is gone; `Failed` means it may
     * still be live, and a replacement is idempotent, so a caller may try
     * again.
     */
    public function replaceMedia(Account $account, int|string $externalId, PublishRequest $request): MediaReplacement;
}
