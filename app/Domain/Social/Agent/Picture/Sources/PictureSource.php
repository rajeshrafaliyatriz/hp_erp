<?php

namespace App\Domain\Social\Agent\Picture\Sources;

/**
 * One place a picture can come from. A source only fetches raw image bytes; the chain turns them into the square JPEG.
 *
 * generate() throws one of three things and never anything else the chain has to know about:
 *  - SourceCreditFinished  the free credit is used up: park the source, move on
 *  - SourceUnavailable     it did not work this time (down, slow, not a picture): move on now, ask again next time
 *  - SourceRejected        the key was refused: treat the source as not set up
 */
interface PictureSource
{
    /** huggingface | cloudflare | pollinations (the word used in config('social_agent.picture.order')). */
    public function name(): string;

    /** False when the source has no key (or is switched off): it is skipped without a request. */
    public function configured(): bool;

    /**
     * @return string the image bytes exactly as the service sent them
     *
     * @throws SourceCreditFinished
     * @throws SourceUnavailable
     * @throws SourceRejected
     */
    public function generate(string $prompt, int $size, int $timeoutSeconds): string;
}
