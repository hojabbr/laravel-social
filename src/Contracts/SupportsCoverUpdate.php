<?php

namespace Hojabbr\Social\Contracts;

use Hojabbr\Social\Values\Account;

/**
 * A network whose already-published object can be given a NEW cover image.
 * Instagram does not implement it: a Reel's cover is fixed at container
 * creation and there is no endpoint to change it afterwards, so a caller that
 * checks `instanceof` is forced to say "this one cannot be fixed in place"
 * rather than believing a no-op worked.
 *
 * This exists because a cover outlives the publish that carried it.
 */
interface SupportsCoverUpdate
{
    /**
     * Replace one published object's cover with the image at `$imagePath`.
     *
     * Returns false when the network refused or could not be reached — never
     * throws, for the same reason delete() does not: a caller walking several
     * posts has to be able to continue past one failure.
     */
    public function updateCover(Account $account, int|string $externalId, string $imagePath): bool;
}
