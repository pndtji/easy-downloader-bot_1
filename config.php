<?php
// Bot configuration
return [
    'BOT_TOKEN' => getenv('BOT_TOKEN') ?: 'YOUR_BOT_TOKEN_HERE',
    'API_URL' => 'https://api.telegram.org/bot',
    'DOWNLOADS_DIR' => __DIR__ . '/downloads/',
    'MAX_FILE_SIZE' => 50 * 1024 * 1024, // 50MB
    'SUPPORTED_DOMAINS' => [
        'youtube.com',
        'youtu.be',
        'tiktok.com',
        'instagram.com',
        'twitter.com'
    ]
];