<?php

namespace App\Domain\Social;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Takes the ONE file of a post (a JPEG / PNG image or an MP4 / MOV video), checks it is really what its name says, reads its size and, for a video, its length and picture
 * size from the file's own header, and stores it on the public disk under a new random name (so replacing a file never changes what an earlier approval points at).
 * The file is streamed to the disk, never read into memory: a video may be hundreds of megabytes.
 */
final class SocialMediaStore
{
    private const TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime'];

    /** What a server's file-type detection may call the same thing. */
    private const ALIASES = ['image/pjpeg' => 'image/jpeg', 'video/x-m4v' => 'video/mp4', 'video/x-quicktime' => 'video/quicktime'];

    private const IMAGE_TYPE_CODES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG];

    /** @return array{media_path: string, media_url: string, media_mime: string, media_hash: string, media_kind: string, media_size: int, media_width: ?int, media_height: ?int, media_duration_ms: ?int} */
    public function store(UploadedFile $file, int $tenant): array
    {
        if (! $file->isValid()) {
            throw new SocialPostRefused(422, 'upload_incomplete', $this->uploadError($file->getError()));
        }
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $expected = self::TYPES[$extension] ?? null;
        if ($expected === null) {
            throw new SocialPostRefused(422, 'file_type', 'Use a JPEG or PNG image, or an MP4 or MOV video.');
        }
        // The type comes from the file's own bytes, never from what the browser or the file name claims.
        $detected = $this->detect((string) $file->getRealPath()) ?? (string) $file->getMimeType();
        $mime = self::ALIASES[$detected] ?? $detected;
        if ($mime !== $expected) {
            throw new SocialPostRefused(422, 'file_type', 'This file is not really a ' . strtoupper($extension) . ' file. Save it again as a JPEG, PNG, MP4 or MOV and try again.');
        }
        $kind = str_starts_with($mime, 'video/') ? 'video' : 'image';
        $bytes = (int) $file->getSize();
        $path = (string) $file->getRealPath();
        if ($bytes <= 0 || $path === '') {
            throw new SocialPostRefused(422, 'file_empty', 'The file is empty.');
        }
        $limitKb = (int) config($kind === 'video' ? 'social_publishing.max_video_kb' : 'social_publishing.max_image_kb');
        if ($bytes > $limitKb * 1024) {
            throw new SocialPostRefused(422, 'file_too_large', 'The ' . $kind . ' is ' . $this->megabytes($bytes) . '; the most allowed is ' . $this->megabytes($limitKb * 1024) . '.');
        }

        [$width, $height, $duration] = $kind === 'image' ? $this->image($path, $mime) : $this->video($path);
        $name = Str::random(40) . '.' . match ($mime) { 'image/png' => 'png', 'video/mp4' => 'mp4', 'video/quicktime' => 'mov', default => 'jpg' };
        $target = trim((string) config('social_publishing.path'), '/') . "/{$tenant}/" . $name;
        $disk = Storage::disk(config('social_publishing.disk'));
        $stream = fopen($path, 'rb');
        try {
            $stored = $disk->put($target, $stream, 'public');
        } catch (\Throwable $e) {
            report($e);
            $stored = false;
        } finally {
            is_resource($stream) && fclose($stream);
        }
        if ($stored === false) {
            throw new SocialPostRefused(502, 'upload_failed', 'The ' . $kind . ' could not be stored. Please try again.');
        }

        return [
            'media_path' => $target, 'media_url' => $disk->url($target), 'media_mime' => $mime, 'media_hash' => (string) hash_file('sha256', $path),
            'media_kind' => $kind, 'media_size' => $bytes, 'media_width' => $width, 'media_height' => $height, 'media_duration_ms' => $duration,
        ];
    }

    /** @return array{0: ?int, 1: ?int, 2: null} */
    private function image(string $path, string $mime): array
    {
        $info = @getimagesize($path);
        if ($info === false || ($info[2] ?? null) !== self::IMAGE_TYPE_CODES[$mime]) {
            throw new SocialPostRefused(422, 'file_type', 'This image could not be read. Save it again as a JPEG or PNG and try again.');
        }

        return [(int) $info[0] ?: null, (int) $info[1] ?: null, null];
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int} */
    private function video(string $path): array
    {
        $probe = Mp4Probe::probe($path);

        return [$probe['width'], $probe['height'], $probe['duration_ms']];
    }

    private function detect(string $path): ?string
    {
        if ($path === '' || ! class_exists(\finfo::class)) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($type) && $type !== '' ? $type : null;
    }

    private function megabytes(int $bytes): string
    {
        return round($bytes / (1024 * 1024), 1) . ' MB';
    }

    private function uploadError(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts. Choose a smaller file.',
            UPLOAD_ERR_PARTIAL => 'The upload was cut short. Please try again.',
            default => 'The file could not be uploaded. Please try again.',
        };
    }
}
