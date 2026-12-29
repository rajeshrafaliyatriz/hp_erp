<?php

namespace App\Domain\Social\Agent\Picture;

use App\Domain\Social\Agent\AgentDraft;

interface PictureMaker
{
    /**
     * Make the picture for a post.
     *
     * @param  string  $mode  'card' = the designed card only (no network); 'photo' = AI picture sources only, throws PictureFailed when none works;
     *                        'auto' = AI picture sources, then the card (never fails, the note says why the card was used)
     *
     * @throws PictureFailed
     */
    public function make(AgentDraft $draft, string $mode, int $tenant): PictureResult;
}
