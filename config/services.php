<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'admin_chat_id' => env('TELEGRAM_ADMIN_CHAT_ID'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'username' => env('TELEGRAM_SUPPORT_USERNAME'),
        'channel' => env('TELEGRAM_CHANNEL_USERNAME', 'exereto'),
    ],

    'telegram_deals' => [
        'bot_token' => env('TELEGRAM_DEALS_BOT_TOKEN'),
        'channel' => env('TELEGRAM_DEALS_CHANNEL', '@exereto'),
        'enabled' => env('TELEGRAM_DEALS_ENABLED', false),
    ],

    'whatsapp' => [
        'phone' => env('WHATSAPP_SUPPORT_PHONE'),
    ],

    'messenger' => [
        'page' => env('FACEBOOK_SUPPORT_PAGE'),
        'mode' => env('MESSENGER_MODE', 'off'),
        'page_id' => env('MESSENGER_PAGE_ID'),
        'test_sender' => env('MESSENGER_TEST_PSID'),
        'verify_token' => env('MESSENGER_VERIFY_TOKEN'),
        'secret' => env('MESSENGER_APP_SECRET'),
        'token' => env('MESSENGER_PAGE_TOKEN'),
        'version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
    ],

    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-20b'),
        'fallback_models' => env('GROQ_FALLBACK_MODELS', ''),
        'model_ka' => env('GROQ_MODEL_KA'),
        'model_translate' => env('GROQ_MODEL_TRANSLATE'),
    ],

    'bestprice' => [
        'max_queries' => env('SEARCH_MAX_QUERIES', 1),
        'cache_ttl' => env('BESTPRICE_CACHE_TTL', 10800),
        'cooldown' => env('BESTPRICE_COOLDOWN', 20),
    ],

    'currency_rates' => ['USD' => 0.92, 'RUB' => 0.010, 'GEL' => 0.34], // ориентировочно, обновите

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'pilot_daily_limit' => (int) env('GEMINI_PILOT_DAILY_LIMIT', 350),
        'hionidis_auto' => env('GEMINI_HIONIDIS_AUTO', false),
        'georgian_titles' => env('GEORGIAN_PRODUCT_TITLES', false),
        'title_feeds' => trim((string) env('GEMINI_TITLE_FEEDS', '')),
        'model' => env('GEMINI_MODEL', 'gemini-3.1-flash-lite'),
        'cache_ttl' => env('GEMINI_CACHE_TTL', 10800),
    ],

    'serper' => [
        'api_key' => env('SERPER_API_KEY'),
    ],

    'tavily' => [
        'api_key' => env('TAVILY_API_KEY'),
    ],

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

    'facebook_deals' => [
        'page_id' => env('FACEBOOK_DEALS_PAGE_ID'),
        'token' => env('FACEBOOK_DEALS_PAGE_TOKEN'),
        'enabled' => env('FACEBOOK_DEALS_ENABLED', false),
        'version' => env('FACEBOOK_GRAPH_VERSION', 'v27.0'),
    ],

    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
    ],

    'webpush' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:support@exereto.com'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    'price_alerts' => [
        'min_drop_percent' => (float) env('PRICE_ALERT_MIN_DROP_PERCENT', 5.0),
        'min_drop_eur' => (float) env('PRICE_ALERT_MIN_DROP_EUR', 3.0),
        'cooldown_days' => (int) env('PRICE_ALERT_COOLDOWN_DAYS', 5),
    ],

];
