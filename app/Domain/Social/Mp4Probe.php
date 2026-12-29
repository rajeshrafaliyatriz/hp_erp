<?php

namespace App\Domain\Social;

/**
 * Reads how long a video is and how big its picture is from the file's own header (MP4 and MOV share one box format), without ffmpeg and without loading the file:
 * it walks the top-level boxes by their sizes (seeking past the huge media box) and reads only the small "moov" box. Any file it cannot read answers nulls: the caller
 * then simply does not enforce a duration or size rule for that file (the platform still will).
 */
final class Mp4Probe
{
    /** A movie header bigger than this is not read (a real one is a few hundred KB even for a long video). */
    private const MAX_MOOV_BYTES = 33554432;

    /** @return array{duration_ms: ?int, width: ?int, height: ?int} */
    public static function probe(string $path): array
    {
        $found = ['duration_ms' => null, 'width' => null, 'height' => null];
        $size = @filesize($path);
        $handle = $size ? @fopen($path, 'rb') : false;
        if (! $handle) {
            return $found;
        }
        try {
            $offset = 0;
            for ($guard = 0; $guard < 2000 && $offset + 8 <= $size; $guard++) {
                fseek($handle, $offset);
                $head = (string) fread($handle, 16);
                if (strlen($head) < 8) {
                    break;
                }
                $length = self::u32($head, 0);
                $type = substr($head, 4, 4);
                $header = 8;
                if ($length === 1) {
                    if (strlen($head) < 16) {
                        break;
                    }
                    $length = (self::u32($head, 8) << 32) | self::u32($head, 12);
                    $header = 16;
                } elseif ($length === 0) {
                    $length = $size - $offset;
                }
                if ($length < $header) {
                    break;
                }
                if ($type === 'moov') {
                    if ($length - $header <= self::MAX_MOOV_BYTES) {
                        fseek($handle, $offset + $header);
                        self::movie((string) fread($handle, $length - $header), $found);
                    }
                    break;
                }
                $offset += $length;
            }
        } finally {
            fclose($handle);
        }

        return $found;
    }

    /** @param  array{duration_ms: ?int, width: ?int, height: ?int}  $found */
    private static function movie(string $moov, array &$found): void
    {
        foreach (self::boxes($moov) as [$type, $body]) {
            if ($type === 'mvhd') {
                [$scale, $duration] = self::movieHeader($body);
                if ($scale > 0 && $duration > 0) {
                    $found['duration_ms'] = (int) round($duration * 1000 / $scale);
                }
            } elseif ($type === 'trak' && $found['width'] === null) {
                foreach (self::boxes($body) as [$childType, $childBody]) {
                    if ($childType === 'tkhd') {
                        [$width, $height] = self::trackSize($childBody);
                        if ($width > 0 && $height > 0) {
                            [$found['width'], $found['height']] = [$width, $height];
                        }
                    }
                }
            }
        }
    }

    /** @return list<array{0: string, 1: string}> the boxes laid end to end in a container's body */
    private static function boxes(string $data): array
    {
        $boxes = [];
        $offset = 0;
        $end = strlen($data);
        while ($offset + 8 <= $end && count($boxes) < 500) {
            $length = self::u32($data, $offset);
            $header = 8;
            if ($length === 1 && $offset + 16 <= $end) {
                $length = (self::u32($data, $offset + 8) << 32) | self::u32($data, $offset + 12);
                $header = 16;
            } elseif ($length === 0) {
                $length = $end - $offset;
            }
            if ($length < $header || $offset + $length > $end) {
                break;
            }
            $boxes[] = [substr($data, $offset + 4, 4), substr($data, $offset + $header, $length - $header)];
            $offset += $length;
        }

        return $boxes;
    }

    /** @return array{0: int, 1: int} time units per second, length in those units */
    private static function movieHeader(string $body): array
    {
        if ($body === '') {
            return [0, 0];
        }
        if (ord($body[0]) === 1) {
            return strlen($body) >= 32 ? [self::u32($body, 20), (self::u32($body, 24) << 32) | self::u32($body, 28)] : [0, 0];
        }

        return strlen($body) >= 20 ? [self::u32($body, 12), self::u32($body, 16)] : [0, 0];
    }

    /** @return array{0: int, 1: int} width, height in pixels as the picture is shown (a quarter turn swaps them); 0 for a track with no picture (sound) */
    private static function trackSize(string $body): array
    {
        $version = $body === '' ? 0 : ord($body[0]);
        $matrix = $version === 1 ? 52 : 40;
        $width = $matrix + 36;
        if (strlen($body) < $width + 8) {
            return [0, 0];
        }
        $w = self::u32($body, $width) >> 16;
        $h = self::u32($body, $width + 4) >> 16;
        // The 3 x 3 matrix: a (first) and d (fifth) are 0 when the picture is turned a quarter.
        if (self::u32($body, $matrix) === 0 && self::u32($body, $matrix + 16) === 0) {
            return [$h, $w];
        }

        return [$w, $h];
    }

    private static function u32(string $data, int $offset): int
    {
        return (int) (unpack('N', substr($data, $offset, 4))[1] ?? 0);
    }
}
