<?php

return [
    'pull_chat' => env('CHAT_PUSH_PULL', false),
    'credentials' => env('FCM_CREDENTIALS', base_path('config/googleCredentials.json')),
    'webhook_secret' => env('CHAT_PUSH_SECRET'),
    'group_seconds' => max(1, (int) env('POST_PUSH_GROUP_SECONDS', 300)),
];
