<?php

/*
 * Social agent: writes a post, makes its picture (and optionally a short video), and either leaves it for a person or, only when allowed, schedules it.
 * Brief: docs/agentic-crm/briefs/SOCIAL-AGENT-CONTRACT.md. Keys come from the environment (never from the repo); a missing key only switches that one step off.
 */
return [

    /* Master switch for the whole agent (the screen's "Let the agent write it" and the daily tick). */
    'enabled' => filter_var(env('SOCIAL_AGENT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /* The daily agents only run while this is true; an agent can also be paused one by one. */
    'daily_enabled' => filter_var(env('SOCIAL_AGENT_DAILY', true), FILTER_VALIDATE_BOOLEAN),

    /* Posts the agents of one organisation may prepare in one local day (manual runs and daily runs together). */
    'max_runs_per_tenant_day' => (int) env('SOCIAL_AGENT_MAX_PER_DAY', 12),

    /* A daily agent prepares its post this many minutes BEFORE its post time, so a person can still approve it. */
    'lead_minutes' => (int) env('SOCIAL_AGENT_LEAD_MINUTES', 30),

    /* A run still working after this many minutes is marked failed by the tick. */
    'stale_minutes' => (int) env('SOCIAL_AGENT_STALE_MINUTES', 15),

    /* Start phase B (picture, video) as a detached `php artisan social:agent-work` right after phase A. Off = the minute tick picks it up (up to a minute later). Needs proc_open. */
    'spawn' => filter_var(env('SOCIAL_AGENT_SPAWN', true), FILTER_VALIDATE_BOOLEAN),

    /* The web request that started a run also does phase B (picture, video) once its answer has been sent. A host where the detached worker or the clock cannot start (no proc_open, no
       scheduler yet) still finishes the run; the claim lets only one worker run it. */
    'after_response' => filter_var(env('SOCIAL_AGENT_AFTER_RESPONSE', true), FILTER_VALIDATE_BOOLEAN),

    /* The minute clock finishes a stalled run in its own process (at most 2 per minute) instead of starting a detached worker for it. */
    'tick_inline' => filter_var(env('SOCIAL_AGENT_TICK_INLINE', true), FILTER_VALIDATE_BOOLEAN),

    /* Seconds a worker owns a run before the tick may start it again. */
    'claim_seconds' => (int) env('SOCIAL_AGENT_CLAIM_SECONDS', 300),

    /* A daily agent may still prepare its post up to this many minutes AFTER its post time (the machine was down at the time); later than that it waits for the next day. */
    'grace_minutes' => (int) env('SOCIAL_AGENT_GRACE_MINUTES', 120),

    'llm' => [
        /* The post itself is about 500 tokens of JSON; the rest is room, in case a model thinks first (thinking is switched off for DeepSeek, see SocialAgentAi). */
        'max_tokens' => (int) env('SOCIAL_AGENT_LLM_TOKENS', 2500),
        'temperature' => (float) env('SOCIAL_AGENT_LLM_TEMPERATURE', 0.7),
        /* How many recent post texts of the same product go into the prompt so the agent does not repeat itself. */
        'recent_posts' => (int) env('SOCIAL_AGENT_RECENT_POSTS', 10),
    ],

    'picture' => [
        /* Order of the sources. `card` is the designed template and always works; a source without a key is skipped. Cloudflare is first: it answers in seconds and its free allowance is a day's worth;
           Hugging Face's free credit is small and its models can take a minute to wake up. */
        'order' => array_values(array_filter(array_map('trim', explode(',', (string) env('SOCIAL_AGENT_PICTURE_ORDER', 'cloudflare,huggingface,pollinations,card'))))),
        /* Seconds one source may take before the next one is tried (the whole chain, worst case, is a few of these, then the card). */
        'timeout' => (int) env('SOCIAL_AGENT_PICTURE_TIMEOUT', 25),
        /* Square, pixels. Instagram needs JPEG, so every picture is JPEG. */
        'size' => (int) env('SOCIAL_AGENT_PICTURE_SIZE', 1080),
        'jpeg_quality' => 90,
        /* A source that says its credit is finished is not asked again for this many minutes. */
        'park_minutes' => (int) env('SOCIAL_AGENT_PARK_MINUTES', 360),
        /* BE-MEDIA additions. Anything smaller than this many bytes is not a real picture (an error page, a placeholder). */
        'min_bytes' => 8192,
        /* The picture prompt (with the "no text" sentence) is cut to this many characters. */
        'prompt_max' => 600,
        /* A source whose key is refused (401/403) is not asked again for this many minutes. */
        'rejected_park_minutes' => 60,
        /* A source that answers 429 (too many requests) rests this many minutes. */
        'rate_park_minutes' => 5,
        /* Folder for the temporary pictures, cards and videos the agent makes before the caller moves them away. Empty = the system temp folder. */
        'tmp_dir' => env('SOCIAL_AGENT_TMP_DIR'),
    ],

    'hf' => [
        'token' => env('HF_API_TOKEN'),
        /* Tried in this order; a model that answers 404/410 (removed) moves on to the next. */
        'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('HF_IMAGE_MODELS', 'black-forest-labs/FLUX.1-schnell'))))),
        'base' => env('HF_BASE_URL', 'https://router.huggingface.co/hf-inference/models'),
        'steps' => 4,
    ],

    'cf' => [
        'account' => env('CLOUDFLARE_ACCOUNT_ID'),
        'token' => env('CLOUDFLARE_API_TOKEN'),
        /* Proven in g2gv0 scripts/client-presentation/generate-tour-art.mjs: body is only {prompt, steps}; a `seed` field is refused with HTTP 400. */
        'model' => env('CLOUDFLARE_IMAGE_MODEL', '@cf/black-forest-labs/flux-1-schnell'),
        'base' => env('CLOUDFLARE_BASE_URL', 'https://api.cloudflare.com/client/v4'),
        'steps' => 6,
    ],

    'pollinations' => [
        'enabled' => filter_var(env('POLLINATIONS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base' => env('POLLINATIONS_BASE_URL', 'https://image.pollinations.ai'),
    ],

    /* The designed card: used when asked for, and when no picture source works. */
    'card' => [
        'fonts' => resource_path('social-agent/fonts'),
        /* Palette is the product's own (config/poster.php), so a card matches the careers poster. */
        'logo_max_bytes' => 1048576,
        /* BE-MEDIA additions. The card is drawn at `scale` times its size and shrunk, so edges are smooth. */
        'size' => 1080,
        'scale' => 2,
        'jpeg_quality' => 92,
    ],

    /* Offline video: ffmpeg only (no AI video service). The K12 Remotion engine is not run on the web server. */
    'video' => [
        'enabled' => filter_var(env('SOCIAL_AGENT_VIDEO', true), FILTER_VALIDATE_BOOLEAN),
        'ffmpeg' => env('FFMPEG_PATH', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_PATH', 'ffprobe'),
        'seconds' => (int) env('SOCIAL_AGENT_VIDEO_SECONDS', 12),
        'size' => 1080,
        'fps' => 30,
        'timeout' => (int) env('SOCIAL_AGENT_VIDEO_TIMEOUT', 240),
        /* BE-MEDIA additions. H.264 quality like the K12 engine (crf 20, preset medium); xfade = seconds of each crossfade; threads = ffmpeg CPU threads (0 = all). */
        'crf' => 20,
        'preset' => 'medium',
        'xfade_seconds' => 0.8,
        'threads' => (int) env('SOCIAL_AGENT_VIDEO_THREADS', 2),
        /* A finished file shorter or longer than this is refused. */
        'min_seconds' => 3,
        'max_seconds' => 60,
    ],
];
