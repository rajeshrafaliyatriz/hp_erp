<?php

namespace App\Domain\Social;

/**
 * What each platform accepts, in one place: the accounts endpoint hands it to the screens (so the composer can warn while the person types) and the same numbers are
 * enforced on the server when a post is submitted or released. The numbers are the platforms' documented limits, narrowed where this module chooses to be stricter
 * (text is capped at 3,000 characters everywhere); change a number here and both sides follow.
 */
final class SocialPlatforms
{
    public const FACEBOOK = 'facebook_page';

    public const INSTAGRAM = 'instagram_business';

    public const LINKEDIN = 'linkedin';

    public const YOUTUBE = 'youtube';

    public const ALL = [self::FACEBOOK, self::INSTAGRAM, self::LINKEDIN, self::YOUTUBE];

    public const YOUTUBE_TITLE_MAX = 100;

    /** The longest text any post may have in this module (the screens and the server use the same number). */
    public const MAX_CHARS = 3000;

    public const IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const LABELS = [self::FACEBOOK => 'Facebook', self::INSTAGRAM => 'Instagram', self::LINKEDIN => 'LinkedIn', self::YOUTUBE => 'YouTube'];

    private const SHORT = [self::FACEBOOK => 'facebook', self::INSTAGRAM => 'instagram', self::LINKEDIN => 'linkedin', self::YOUTUBE => 'youtube'];

    /**
     * text: may be posted with no file. link: a link may be attached (Instagram has no clickable links, so there it only travels inside the caption).
     * Video seconds: null = no limit this module enforces.
     */
    private const RULES = [
        // Facebook: the one documented limit (40 minutes, 2 GB) is for the resumable upload; a video fetched from a link has none that could be read, so only the module's own size cap applies.
        self::FACEBOOK => ['text' => true, 'image' => true, 'video' => true, 'link' => true, 'max_chars' => 3000, 'image_types' => ['image/jpeg', 'image/png'], 'video_types' => ['video/mp4', 'video/quicktime'],
            'min_video_seconds' => null, 'max_video_seconds' => 2400, 'max_video_mb' => null],
        // Instagram Reels: MP4 or MOV, 3 seconds to 15 minutes, 300 MB.
        self::INSTAGRAM => ['text' => false, 'image' => true, 'video' => true, 'link' => false, 'max_chars' => 2200, 'image_types' => ['image/jpeg'], 'video_types' => ['video/mp4', 'video/quicktime'],
            'min_video_seconds' => 3, 'max_video_seconds' => 900, 'max_video_mb' => 300],
        // LinkedIn: MP4 only, 3 seconds to 30 minutes, 75 KB to 500 MB.
        self::LINKEDIN => ['text' => true, 'image' => true, 'video' => true, 'link' => true, 'max_chars' => 3000, 'image_types' => ['image/jpeg', 'image/png'], 'video_types' => ['video/mp4'],
            'min_video_seconds' => 3, 'max_video_seconds' => 1800, 'max_video_mb' => 500],
        // YouTube: a video (MP4) with a title and the "made for kids" answer YouTube asks of every video; the words are its description. Its own limits (12 hours, 256 GB) are far above this module's.
        self::YOUTUBE => ['text' => false, 'image' => false, 'video' => true, 'link' => true, 'max_chars' => 3000, 'image_types' => [], 'video_types' => ['video/mp4'],
            'min_video_seconds' => null, 'max_video_seconds' => null, 'max_video_mb' => null, 'title' => ['required' => true, 'max_chars' => self::YOUTUBE_TITLE_MAX], 'made_for_kids' => true],
    ];

    public static function known(string $platform): bool
    {
        return in_array($platform, self::ALL, true);
    }

    public static function label(string $platform): string
    {
        return self::LABELS[$platform] ?? $platform;
    }

    /** @return array{text: bool, image: bool, video: bool, link: bool, max_chars: int, image_types: list<string>, video_types: list<string>, min_video_seconds: ?int, max_video_seconds: ?int, max_video_mb: ?int, title: ?array{required: bool, max_chars: int}, made_for_kids: bool} */
    public static function capabilities(string $platform): array
    {
        $rules = self::RULES[$platform] ?? self::RULES[self::FACEBOOK];

        return ['text' => $rules['text'], 'image' => $rules['image'], 'video' => $rules['video'], 'link' => $rules['link'], 'max_chars' => $rules['max_chars'],
            'image_types' => $rules['image_types'], 'video_types' => $rules['video_types'], 'min_video_seconds' => $rules['min_video_seconds'],
            'max_video_seconds' => $rules['max_video_seconds'], 'max_video_mb' => $rules['max_video_mb'],
            'title' => $rules['title'] ?? null, 'made_for_kids' => (bool) ($rules['made_for_kids'] ?? false)];
    }

    /** The longest text any chosen platform allows, so one counter can serve a post that goes to several. */
    public static function shortestLimit(array $platforms): int
    {
        $limits = array_map(fn (string $p) => self::RULES[$p]['max_chars'] ?? self::MAX_CHARS, array_filter($platforms, fn (string $p) => self::known($p)));

        return $limits === [] ? self::MAX_CHARS : min($limits);
    }

    /**
     * Everything that would make a platform refuse this post, as readable sentences. Empty = fine to submit.
     *
     * @param  list<string>  $platforms  the platforms of the post's accounts
     * @return list<array{code: string, platform: string, message: string}>
     */
    public static function violations(SocialPost $post, array $platforms): array
    {
        $found = [];
        $kind = $post->mediaKind();
        $seconds = $post->media_duration_ms !== null ? $post->media_duration_ms / 1000 : null;
        foreach (array_values(array_unique($platforms)) as $platform) {
            if (! self::known($platform)) {
                continue;
            }
            $rules = self::RULES[$platform];
            $label = self::label($platform);
            $add = function (string $code, string $message) use (&$found, $platform) {
                $found[] = ['code' => $code, 'platform' => $platform, 'message' => $message];
            };
            $short = self::SHORT[$platform];
            if ($platform === self::YOUTUBE) {
                foreach (self::youtubeViolations($post, $kind) as [$code, $message]) {
                    $add($code, $message);
                }
            } elseif (! $rules['text'] && $kind === null) {
                $add("{$short}_needs_media", "{$label} needs an image or a video.");
            }
            if ($platform !== self::YOUTUBE && $kind === 'image' && ! in_array((string) $post->media_mime, $rules['image_types'], true)) {
                $add($platform === self::INSTAGRAM ? 'instagram_needs_jpeg' : "{$short}_image_type", $platform === self::INSTAGRAM ? 'Instagram needs a JPEG image.' : "{$label} accepts only JPEG or PNG images.");
            }
            if ($kind === 'video') {
                if (! $rules['video']) {
                    $add("{$short}_no_video", "{$label} does not take videos here.");
                } elseif (! in_array((string) $post->media_mime, $rules['video_types'], true)) {
                    $add("{$short}_video_type", "{$label} takes " . ($rules['video_types'] === ['video/mp4'] ? 'MP4 videos only.' : 'MP4 or MOV videos.') . ' Save the video as an MP4 and try again.');
                } elseif ($rules['max_video_mb'] !== null && (int) $post->media_size > $rules['max_video_mb'] * 1024 * 1024) {
                    $add("{$short}_video_big", "{$label} takes videos up to {$rules['max_video_mb']} MB. This one is " . round((int) $post->media_size / (1024 * 1024), 1) . ' MB.');
                } elseif ($seconds !== null && $rules['min_video_seconds'] !== null && $seconds < $rules['min_video_seconds']) {
                    $add("{$short}_video_short", "{$label} needs a video of at least {$rules['min_video_seconds']} seconds.");
                } elseif ($seconds !== null && $rules['max_video_seconds'] !== null && $seconds > $rules['max_video_seconds']) {
                    $add("{$short}_video_long", "{$label} takes videos up to " . self::duration($rules['max_video_seconds']) . '. This one is ' . self::duration((int) ceil($seconds)) . '.');
                }
            }
            $length = mb_strlen(self::text($post, $platform));
            if ($length > $rules['max_chars']) {
                $add($platform === self::INSTAGRAM ? 'caption_too_long' : "{$short}_text_long", "The text is {$length} characters; {$label} allows " . number_format($rules['max_chars']) . ($post->link_url ? ' (the link is part of it)' : '') . '.');
            }
        }

        return $found;
    }

    /** @return list<array{0: string, 1: string}> code and sentence, in the order a person fixes them */
    private static function youtubeViolations(SocialPost $post, ?string $kind): array
    {
        $found = [];
        if ($kind !== 'video') {
            $found[] = ['youtube_needs_video', 'YouTube needs a video.'];
        }
        $title = trim((string) $post->title);
        if ($title === '') {
            $found[] = ['youtube_title_required', 'YouTube needs a title.'];
        } elseif (mb_strlen($title) > self::YOUTUBE_TITLE_MAX) {
            $found[] = ['youtube_title_long', 'The YouTube title is ' . mb_strlen($title) . ' characters; YouTube allows ' . self::YOUTUBE_TITLE_MAX . '.'];
        }
        if (preg_match('/[<>]/', $title . ' ' . (string) $post->message . ' ' . (string) $post->link_url) === 1) {
            $found[] = ['youtube_bad_characters', 'YouTube does not accept < or > in the title or the description.'];
        }

        return $found;
    }

    /** The text as it is sent: where the platform has no link field (Instagram always, the others when a file is attached) the link goes at the end. */
    public static function text(SocialPost $post, string $platform): string
    {
        $text = trim((string) $post->message);
        if ($post->link_url && ($platform === self::INSTAGRAM || $platform === self::YOUTUBE || $post->mediaKind() !== null)) {
            $text .= "\n\n" . $post->link_url;
        }

        return $text;
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 120) {
            return $seconds . ' seconds';
        }
        $rest = $seconds % 60;

        return intdiv($seconds, 60) . ' minutes' . ($rest > 0 ? " {$rest} seconds" : '');
    }
}
