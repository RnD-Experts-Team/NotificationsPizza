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
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    // Push notifications (Firebase Cloud Messaging HTTP v1) — see FirebaseService.
    'firebase' => [
        // The service-account key: a path to its JSON file, or the JSON itself.
        // Empty = push is off (nothing is sent; the in-app bell still works).
        'credentials' => env('FIREBASE_CREDENTIALS'),
        // Optional: taken from the JSON when empty.
        'project_id' => env('FIREBASE_PROJECT_ID'),
        // The dashboard's address (https://...). A click on a browser
        // notification opens {this}/push?..., a dashboard page that sends the
        // user on to the right place. Must be https (FCM's rule); empty or http = no click link.
        'web_push_click_base' => env('FIREBASE_WEB_PUSH_CLICK_BASE'),
        // Optional icon for browser notifications (absolute URL).
        'web_push_icon' => env('FIREBASE_WEB_PUSH_ICON'),
    ],

    // GIF picker for announcements/comments (WhatsApp-style trending/search
    // grid). Provider choice (Giphy here) is a decision that needs the
    // manager's confirmation — see docs/IMPLEMENTATION_TASKS_ANNOUNCEMENTS_MEDIA.md.
    'giphy' => [
        'key' => env('GIPHY_API_KEY'),
        'base_url' => env('GIPHY_BASE_URL', 'https://api.giphy.com/v1/gifs'),
    ],

    // Announcement media (image/GIF/video self-upload + chunked video).
    // Enforced WHILE chunks are arriving (see AnnouncementVideoChunkUploadService),
    // not only after the final merge, so an oversized upload is rejected and
    // its temp chunks deleted as soon as the running total crosses this
    // limit. Raising it later is just this one env var. Default 2 GB.
    // max_video_chunk_bytes is the largest single chunk this app accepts; the
    // effective cap is also bounded by PHP's upload_max_filesize/post_max_size
    // (the init endpoint tells the client the real chunk_size to use).
    'announcements' => [
        'max_video_bytes' => (int) env('ANNOUNCEMENTS_MAX_VIDEO_BYTES', 2 * 1024 ** 3),
        'max_video_chunk_bytes' => (int) env('ANNOUNCEMENTS_MAX_VIDEO_CHUNK_BYTES', 16 * 1024 * 1024),
        'max_image_kb' => (int) env('ANNOUNCEMENTS_MAX_IMAGE_KB', 10240),
        'max_document_kb' => (int) env('ANNOUNCEMENTS_MAX_DOCUMENT_KB', 25600),
        'comment_max_length' => (int) env('ANNOUNCEMENTS_COMMENT_MAX_LENGTH', 2000),
        // Channels a new/updated announcement notifies on: web (in-app bell),
        // push (browser push, needs Firebase), mobile (phone app).
        // A post can only turn the notification off (settings.notify_enabled).
        'default_notify_channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANNOUNCEMENTS_NOTIFY_CHANNELS', 'web,push'))))),

        // How long "Remind me later" keeps a post out of someone's popup (once per post).
        'snooze_minutes' => (int) env('ANNOUNCEMENTS_SNOOZE_MINUTES', 60),

        // Questions + polls on one post, together.
        'max_items' => (int) env('ANNOUNCEMENTS_MAX_ITEMS', 10),

        'poll' => [
            'max_options' => (int) env('ANNOUNCEMENTS_POLL_MAX_OPTIONS', 10),
            'option_max_length' => (int) env('ANNOUNCEMENTS_POLL_OPTION_MAX_LENGTH', 200),
        ],

        'mentions' => [
            'max_per_comment' => (int) env('ANNOUNCEMENTS_MENTIONS_MAX', 10),
            // all = anyone can be mentioned; same_store = only users who
            // share a store with the author (user_store_roles).
            'scope' => env('ANNOUNCEMENTS_MENTIONS_SCOPE', 'all'),
            // Also used by the comment bells (reply, new comment for the post's author).
            'notify_channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANNOUNCEMENTS_MENTIONS_CHANNELS', 'web,push'))))),
        ],

        'reports' => [
            'per_page' => (int) env('ANNOUNCEMENTS_REPORTS_PER_PAGE', 25),
        ],
    ],

    'auth_server' => [
        'base_url' => env('AUTH_SERVER_BASE_URL', 'http://auth-service.local'),
        'verify_path' => env('AUTH_SERVER_VERIFY_PATH', '/api/v1/auth/token-verify'),
        'service_name' => env('AUTH_SERVER_SERVICE_NAME', 'my-service'),
        'call_token' => env('AUTH_SERVER_CALL_TOKEN', ''),

        'timeout' => (int) env('AUTH_SERVER_TIMEOUT', 3),
        'retries' => (int) env('AUTH_SERVER_RETRIES', 1),
        'retry_ms' => (int) env('AUTH_SERVER_RETRY_MS', 100),

        // Redis caching on client side
        'cache_ttl' => (int) env('AUTH_SERVER_CACHE_TTL', 30),
    ],
];
