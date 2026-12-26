<?php

namespace App\Jobs;

use App\Models\TikTokBusinessAuthorization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Throwable;

class ExchangeTikTokBusinessAuthorization implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private string $authorizationId, private string $authCode) {}

    public function handle(): void
    {
        $authorization = TikTokBusinessAuthorization::find($this->authorizationId);
        if (! $authorization || $authorization->status !== 'pending') {
            return;
        }

        try {
            $response = Http::acceptJson()->asJson()->timeout(30)->post(
                'https://business-api.tiktok.com/open_api/v2.0/oauth2/access_token/',
                [
                    'app_id' => (string) config('tiktok_business.app_id'),
                    'secret' => (string) config('tiktok_business.app_secret'),
                    'auth_code' => $this->authCode,
                    'return_advertiser_ids' => true,
                ]
            );
            $body = $response->json();
            $token = data_get($body, 'data.access_token');
            if (! $response->successful() || (string) ($body['code'] ?? '') !== '0'
                || ! is_string($token) || $token === '') {
                $authorization->update(['status' => 'failed']);

                return;
            }

            $ids = data_get($body, 'data.advertiser_ids', []);
            $authorization->update([
                'status' => 'connected',
                'access_token' => $token,
                'advertiser_ids' => is_array($ids) ? array_values(array_filter($ids, 'is_scalar')) : [],
            ]);
        } catch (Throwable) {
            // Exceptions may contain request credentials. Never log the request or token.
            $authorization->update(['status' => 'failed']);
        }
    }

    public function failed(?Throwable $exception): void
    {
        TikTokBusinessAuthorization::whereKey($this->authorizationId)
            ->where('status', 'pending')->update(['status' => 'failed']);
    }
}
