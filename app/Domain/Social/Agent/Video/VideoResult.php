<?php

namespace App\Domain\Social\Agent\Video;

/** One finished video: an MP4 (H.264 + AAC) on local disk. The caller moves it into the media store and deletes the temp file. */
final class VideoResult
{
    public function __construct(
        public string $path,
        public int $durationMs,
        public string $mime = 'video/mp4',
        public int $width = 1080,
        public int $height = 1080,
    ) {
    }
}
