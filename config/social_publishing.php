<?php

return [
    // Where post images are kept. Meta fetches the image from this disk's public URL.
    'disk' => env('SOCIAL_MEDIA_DISK', 'digitalocean'),
    'path' => env('SOCIAL_MEDIA_PATH', 'public/g2g_social'),
    'max_image_kb' => (int) env('SOCIAL_MAX_IMAGE_KB', 8192),
    // One video per post (MP4 or MOV). It is sent through this server, so the web server's own upload limit (nginx client_max_body_size, PHP upload_max_filesize and post_max_size) must be at least this big.
    'max_video_kb' => (int) env('SOCIAL_MAX_VIDEO_KB', 204800),
    // Videos take the platform minutes to process, so a video target may wait for the next run more often than an image target before it is given up.
    'video_max_attempts' => (int) env('SOCIAL_VIDEO_MAX_ATTEMPTS', 20),
    // The screens warn when a publish permission ends within this many days.
    'token_warn_days' => (int) env('SOCIAL_TOKEN_WARN_DAYS', 7),
    // The organisation's own time zone, only a hint for the screens (times are stored and sent in UTC; each person sees them in their own zone).
    'display_timezone' => env('SOCIAL_DISPLAY_TIMEZONE', env('SIGNALS_TIMEZONE', 'Asia/Kolkata')),

    'max_video_mb' => (int) env('SOCIAL_MAX_VIDEO_MB', 200),
    // Longest one video upload to YouTube may take, in seconds.
    'youtube_upload_timeout' => (int) env('SOCIAL_YOUTUBE_UPLOAD_TIMEOUT', 3600),

    // true = the person who wrote a post cannot approve it.
    'require_second_approver' => filter_var(env('SOCIAL_REQUIRE_SECOND_APPROVER', false), FILTER_VALIDATE_BOOLEAN),

    // Attempts for failures where Meta certainly did NOT post (rate limit, image still processing). An unknown outcome is never retried.
    'max_attempts' => (int) env('SOCIAL_MAX_ATTEMPTS', 5),
    // A target left "publishing" this long belongs to a worker that died. Must be far longer than one publish takes.
    'stale_minutes' => (int) env('SOCIAL_STALE_MINUTES', 30),
    // How often to ask Instagram whether it has finished processing the image, before leaving it for the next run.
    'container_polls' => (int) env('SOCIAL_CONTAINER_POLLS', 5),
    'container_poll_seconds' => (int) env('SOCIAL_CONTAINER_POLL_SECONDS', 2),
    // How often one run asks about a VIDEO that is still processing (it takes minutes, so a run looks briefly and the next run looks again).
    'video_polls' => (int) env('SOCIAL_VIDEO_POLLS', 2),

    // Where the platforms' APIs live. Real installs never change these; they exist so a whole publish can be rehearsed against a stand-in server (nothing is posted to a real account).
    'meta_graph_base' => rtrim((string) env('SOCIAL_META_GRAPH_BASE', 'https://graph.facebook.com'), '/'),
    'linkedin_api_base' => rtrim((string) env('SOCIAL_LINKEDIN_API_BASE', 'https://api.linkedin.com'), '/'),
    // YouTube: the data API (the channel check at sign-in) and the resumable upload. Google's sign-in and token addresses are never changed.
    'youtube_api_base' => rtrim((string) env('SOCIAL_YOUTUBE_API_BASE', 'https://www.googleapis.com'), '/'),
    'youtube_upload_base' => rtrim((string) env('SOCIAL_YOUTUBE_UPLOAD_BASE', 'https://www.googleapis.com'), '/'),

    // "Facebook Login for Business" apps only: the Configuration that lists the publish permissions.
    'login_config_id' => env('META_PUBLISH_LOGIN_CONFIG_ID'),
];
