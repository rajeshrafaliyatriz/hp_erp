<?php

return [
    // Where post images are kept. Meta fetches the image from this disk's public URL.
    'disk' => env('SOCIAL_MEDIA_DISK', 'digitalocean'),
    'path' => env('SOCIAL_MEDIA_PATH', 'public/g2g_social'),
    'max_image_kb' => (int) env('SOCIAL_MAX_IMAGE_KB', 8192),

    'max_video_mb' => (int) env('SOCIAL_MAX_VIDEO_MB', 200),
    // Longest one video upload to YouTube may take, in seconds.
    'youtube_upload_timeout' => (int) env('SOCIAL_YOUTUBE_UPLOAD_TIMEOUT', 3600),

    // true = the person who wrote a post cannot approve it.
    'require_second_approver' => filter_var(env('SOCIAL_REQUIRE_SECOND_APPROVER', false), FILTER_VALIDATE_BOOLEAN),

    // Attempts for failures where Meta certainly did NOT post (rate limit, image still processing). An unknown outcome is never retried.
    'max_attempts' => (int) env('SOCIAL_MAX_ATTEMPTS', 5),
    // A target left "publishing" this long belongs to a worker that died. Must be far longer than one publish takes.
    'stale_minutes' => (int) env('SOCIAL_STALE_MINUTES', 15),
    // How often to ask Instagram whether it has finished processing the image, before leaving it for the next run.
    'container_polls' => (int) env('SOCIAL_CONTAINER_POLLS', 5),
    'container_poll_seconds' => (int) env('SOCIAL_CONTAINER_POLL_SECONDS', 2),

    // "Facebook Login for Business" apps only: the Configuration that lists the publish permissions.
    'login_config_id' => env('META_PUBLISH_LOGIN_CONFIG_ID'),
];
