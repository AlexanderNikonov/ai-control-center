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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'host_agent' => [
        'socket' => env('HOST_AGENT_SOCKET', '/run/host-agent/agent.sock'),
        'timeout' => (float) env('HOST_AGENT_TIMEOUT', 7.0),
    ],

    'llama_router' => [
        'url' => env('LLAMA_ROUTER_URL', 'http://172.17.0.1:8080'),
        'vision_url' => env('VISION_ROUTER_URL', 'http://172.17.0.1:8083'),
        'timeout' => (float) env('LLAMA_ROUTER_TIMEOUT', 2.0),
    ],

];
