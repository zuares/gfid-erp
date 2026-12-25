<?php

return [
    // JSON keyed by local store ID. Each connection uses a TikTok Business
    // API token, advertiser ID and authorized GMV Max shop ID.
    'connections' => json_decode(env('TIKTOK_BUSINESS_ADS_CONNECTIONS', '{}'), true) ?: [],
];
