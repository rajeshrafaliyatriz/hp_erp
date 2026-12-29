<?php

namespace App\Domain\Social\Agent\Video;

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Picture\PictureResult;

interface VideoMaker
{
    /**
     * Whether a video can be made on this server right now (ffmpeg found and working). Cheap, cached for a minute.
     *
     * @return array{available: bool, reason: ?string}  reason is one plain sentence when not available
     */
    public function status(): array;

    /**
     * Make a short offline video from the picture and the draft's words.
     *
     * @throws VideoFailed
     */
    public function make(PictureResult $picture, AgentDraft $draft, int $tenant): VideoResult;
}
