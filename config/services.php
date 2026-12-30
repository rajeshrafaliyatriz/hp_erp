<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'n8n' => [
        // Fired server-side when a task is created through the task-management
        // API. Blank disables the call entirely. The old frontend fired this
        // same webhook from the browser.
        'task_webhook' => env('N8N_TASK_WEBHOOK_URL', ''),
        // The old web route `PUT /task/{id}` (front_desk\taskController::update) posts the updated task here. It used to be an address written into the controller (S1, 30 Dec 2026).
        // Blank (the default) disables the call entirely.
        'task_update_webhook' => env('N8N_TASK_UPDATE_WEBHOOK_URL', ''),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
