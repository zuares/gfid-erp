<?php

return [
    'app_id' => env('TIKTOK_BUSINESS_APP_ID'),
    'app_secret' => env('TIKTOK_BUSINESS_APP_SECRET'),
    'redirect_uri' => env('TIKTOK_BUSINESS_REDIRECT_URI', 'https://www.greatfit.id/tiktok/callback'),
    // JSON keyed by local store ID. Each connection uses a TikTok Business
    // API token, advertiser ID and authorized GMV Max shop ID.
    'connections' => json_decode(env('TIKTOK_BUSINESS_ADS_CONNECTIONS', '{}'), true) ?: [],
];
