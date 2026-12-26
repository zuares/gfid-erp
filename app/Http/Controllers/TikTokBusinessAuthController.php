<?php

namespace App\Http\Controllers;

use App\Jobs\ExchangeTikTokBusinessAuthorization;
use App\Models\TikTokBusinessAuthorization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TikTokBusinessAuthController extends Controller
{
    public function status(Request $request)
    {
        if ($redirect = $this->canonicalRedirect($request, '/tiktok/ads-connection')) {
            return $redirect;
        }

        $authorization = TikTokBusinessAuthorization::where('user_id', $request->user()->id)
            ->latest()->first();

        return response()->view('marketplace.tiktok-business-connection', compact('authorization'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function redirect(Request $request)
    {
        if ($redirect = $this->canonicalRedirect($request, '/tiktok/connect')) {
            return $redirect;
        }

        if (! config('tiktok_business.app_id') || ! config('tiktok_business.app_secret')) {
            return redirect()->route('tiktok.business.status')
                ->with('error', 'Isi App ID dan App Secret TikTok Business di server terlebih dahulu.');
        }

        $state = Str::random(64);
        $request->session()->put('tiktok_business_oauth_state', $state);

        return redirect()->away('https://business-api.tiktok.com/portal/auth?'.http_build_query([
            'app_id' => config('tiktok_business.app_id'),
            'state' => $state,
            'redirect_uri' => config('tiktok_business.redirect_uri'),
        ]))->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request)
    {
        $expected = $request->session()->get('tiktok_business_oauth_state');
        $state = $request->query('state');
        if (! is_string($expected) || ! is_string($state) || ! hash_equals($expected, $state)) {
            Log::warning('TikTok Business OAuth state rejected', [
                'has_session_state' => is_string($expected),
                'has_returned_state' => is_string($state) && $state !== '',
                'host' => $request->getHost(),
            ]);

            return redirect()->route('tiktok.business.status')
                ->with('error', 'State OAuth tidak valid. Mulai koneksi ulang dari GFID.');
        }
        $request->session()->forget('tiktok_business_oauth_state');

        $code = $request->query('auth_code');
        if (! is_string($code) || $code === '') {
            return redirect()->route('tiktok.business.status')
                ->with('error', 'Kode otorisasi tidak diterima. Silakan hubungkan ulang.');
        }

        if (! config('tiktok_business.app_id') || ! config('tiktok_business.app_secret')) {
            return redirect()->route('tiktok.business.status')
                ->with('error', 'Konfigurasi TikTok Business belum lengkap.');
        }

        $authorization = TikTokBusinessAuthorization::create([
            'user_id' => $request->user()->id,
            'status' => 'pending',
        ]);

        try {
            // Herd on macOS can fail during outbound DNS from PHP-FPM.
            // Production Linux hosts can exchange the code in the callback.
            if (PHP_OS_FAMILY === 'Darwin' && ! app()->environment('testing')) {
                ExchangeTikTokBusinessAuthorization::dispatch($authorization->id, $code);
            } else {
                ExchangeTikTokBusinessAuthorization::dispatchSync($authorization->id, $code);
            }
        } catch (Throwable) {
            $authorization->update(['status' => 'failed']);

            return redirect()->route('tiktok.business.status')
                ->with('error', 'Antrean koneksi gagal. Periksa konfigurasi queue.');
        }

        return redirect()->route('tiktok.business.status');
    }

    private function canonicalRedirect(Request $request, string $path)
    {
        $uri = parse_url((string) config('tiktok_business.redirect_uri'));
        if (! is_array($uri) || empty($uri['host']) || empty($uri['scheme'])
            || strtolower($request->getHost()) === strtolower($uri['host'])) {
            return null;
        }

        $origin = $uri['scheme'].'://'.$uri['host'].(isset($uri['port']) ? ':'.$uri['port'] : '');

        return redirect()->away($origin.$path);
    }
}
