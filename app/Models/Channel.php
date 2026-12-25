<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Channel extends Model
{
    protected $fillable = ['code', 'name', 'status', 'meta'];

    protected $casts = [
        'meta' => 'array',
    ];

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    public function scopeForMarketplacePlatform(Builder $query, string $platform): Builder
    {
        $platform = strtolower(trim($platform));
        $aliases = match ($platform) {
            'shopee', 'shp' => ['shopee', 'shp'],
            'tiktok', 'ttk', 'tkt', 'tt', 'tiktok shop' => ['tiktok', 'ttk', 'tkt', 'tt', 'tiktok shop'],
            default => [$platform],
        };

        return $query->where(function (Builder $channelQuery) use ($aliases) {
            $channelQuery->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(code))'), $aliases)
                ->orWhereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(name))'), $aliases);
        });
    }
}
