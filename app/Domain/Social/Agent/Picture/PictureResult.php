<?php

namespace App\Domain\Social\Agent\Picture;

/** One finished picture: a JPEG file on local disk (the caller moves it into the media store and deletes the temp file). */
final class PictureResult
{
    public function __construct(
        /** Absolute path of the JPEG. */
        public string $path,
        public string $mime = 'image/jpeg',
        /** Where it came from: huggingface | cloudflare | pollinations | card. */
        public string $provider = 'card',
        /** One plain sentence the screen can show ("Hugging Face credit is finished, so the card was used."), or null. */
        public ?string $note = null,
        public int $width = 1080,
        public int $height = 1080,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'note' => $this->note, 'width' => $this->width, 'height' => $this->height, 'mime' => $this->mime];
    }
}
