<?php

namespace App\Domain\Social\Agent\Picture;

use App\Domain\Social\Agent\Picture\Sources\SourceUnavailable;

/**
 * Whatever a source sends (JPEG, PNG or WebP, any shape) becomes one square JPEG on local disk. Instagram refuses PNG and non-square crops
 * are the platform's call, not ours, so every picture is centre-cropped to a square and shrunk (or grown) to the same size.
 *
 * The bytes come from the internet, so nothing is decoded before it is known to fit: decoding a picture costs about 9 bytes per pixel, and a small
 * file can announce a huge size (a 6000 x 6000 PNG is 120 KB and needs about 300 MB). Running out of memory is a fatal error nobody can catch, so
 * the size is read from the header first, and a picture that is too big, or that would not leave room under memory_limit, is skipped.
 */
final class PictureNormalizer
{
    /** A picture with more pixels than this is refused (a real AI picture is about 1 megapixel). */
    private const MAX_PIXELS = 12000000;

    /** Memory a decode needs per source pixel: the decoded copy plus the format's own buffers, measured on PNG and WebP, rounded up. */
    private const BYTES_PER_PIXEL = 9;

    /** True when the bytes are big enough and start like a JPEG, a PNG or a WebP. Cheap: nothing is decoded. */
    public static function looksLikeImage(string $bytes, ?int $minBytes = null): bool
    {
        $minBytes ??= (int) config('social_agent.picture.min_bytes', 8192);
        if (strlen($bytes) < $minBytes) {
            return false;
        }

        return str_starts_with($bytes, "\xFF\xD8\xFF")
            || str_starts_with($bytes, "\x89PNG\r\n\x1A\n")
            || (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP');
    }

    /**
     * @param  int|null  $memoryLimit  bytes the script may use in all (null = the PHP memory_limit; 0 or less = no limit). Only tests pass this.
     * @return string absolute path of a new JPEG file in the temp folder (the caller deletes it)
     *
     * @throws SourceUnavailable the bytes are too small, not a picture, too big, or cannot be decoded
     */
    public static function toSquareJpeg(string $bytes, int $size = 1080, ?int $quality = null, ?int $minBytes = null, ?int $memoryLimit = null): string
    {
        $quality ??= (int) config('social_agent.picture.jpeg_quality', 90);
        $minBytes ??= (int) config('social_agent.picture.min_bytes', 8192);

        if (! self::looksLikeImage($bytes, $minBytes)) {
            throw new SourceUnavailable('The answer was not a picture (or was too small to be one).', 'unusable');
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new SourceUnavailable('The picture is not a JPEG, PNG or WebP.', 'unusable');
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 64 || $h < 64) {
            throw new SourceUnavailable('The picture has an unusable size.', 'unusable');
        }
        if ($w * $h > self::MAX_PIXELS) {
            throw new SourceUnavailable('The picture is too big to use.', 'unusable');
        }
        self::assertRoomToDecode($w, $h, $size, $memoryLimit);

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new SourceUnavailable('The picture could not be read.', 'unusable');
        }

        $side = min($w, $h);
        $target = imagecreatetruecolor($size, $size);
        imagefilledrectangle($target, 0, 0, $size - 1, $size - 1, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $size, $size, $side, $side);

        $path = self::tempPath('jpg');
        $written = imagejpeg($target, $path, max(60, min(100, $quality)));
        unset($source, $target);

        if (! $written || ! is_file($path) || filesize($path) < 1024) {
            @unlink($path);
            throw new SourceUnavailable('The picture could not be saved.', 'unusable');
        }

        return $path;
    }

    /** Refuse (instead of dying) when decoding this picture would not fit in what is left of memory_limit. */
    private static function assertRoomToDecode(int $w, int $h, int $size, ?int $memoryLimit): void
    {
        $limit = $memoryLimit ?? self::memoryLimit();
        if ($limit <= 0) {
            return;
        }

        $need = $w * $h * self::BYTES_PER_PIXEL + $size * $size * 4 + 8 * 1048576;
        if (memory_get_usage(true) + $need > $limit) {
            throw new SourceUnavailable('There is not enough memory on this server to open that picture.', 'unusable');
        }
    }

    /** PHP's memory_limit in bytes; 0 when there is none. */
    private static function memoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $n = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /**
     * A new, unpredictable file name in the temp folder (config social_agent.picture.tmp_dir, else the system temp folder). The caller owns the file.
     * The card renderer and the video maker use this too, so every file the agent makes in passing is named "social-agent-*" and lives in one place.
     */
    public static function tempPath(string $extension = 'jpg', string $prefix = 'social-agent-'): string
    {
        $dir = trim((string) config('social_agent.picture.tmp_dir', ''));
        if ($dir === '' || ! is_dir($dir) || ! is_writable($dir)) {
            $dir = sys_get_temp_dir();
        }

        return rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8)).'.'.$extension;
    }
}
