<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TikTokBusinessAuthorization extends Model
{
    use HasUuids;

    protected $table = 'tiktok_business_authorizations';

    protected $fillable = ['user_id', 'status', 'access_token', 'advertiser_ids'];

    protected $hidden = ['access_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'advertiser_ids' => 'array',
    ];
}
