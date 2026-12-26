<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureModuleAccess;
use App\Models\TikTokBusinessAuthorization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TikTokBusinessOAuthTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureModuleAccess::class);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });
        DB::table('users')->insert(['id' => 1]);
        (require database_path('migrations/2026_12_26_230000_create_tiktok_business_authorizations_table.php'))->up();
        $this->user = new User;
        $this->user->id = 1;
        $this->user->exists = true;
        config([
            'tiktok_business.app_id' => '123',
            'tiktok_business.app_secret' => 'test-secret',
            'tiktok_business.redirect_uri' => 'http://localhost/tiktok/callback',
            'queue.default' => 'sync',
        ]);
    }

    public function test_connect_generates_session_bound_state(): void
    {
        $response = $this->actingAs($this->user)->get('http://localhost/tiktok/connect');
        $response->assertRedirect();
        $response->assertSessionHas('tiktok_business_oauth_state');
        $this->assertStringStartsWith('https://business-api.tiktok.com/portal/auth?', $response->headers->get('Location'));
    }

    public function test_connect_and_status_use_the_callback_host(): void
    {
        config(['tiktok_business.redirect_uri' => 'https://www.greatfit.id/tiktok/callback']);
        $this->actingAs($this->user)->get('https://greatfit.id/tiktok/connect')
            ->assertRedirect('https://www.greatfit.id/tiktok/connect')
            ->assertSessionMissing('tiktok_business_oauth_state');
        $this->get('https://greatfit.id/tiktok/ads-connection')
            ->assertRedirect('https://www.greatfit.id/tiktok/ads-connection');
        $this->get('https://www.greatfit.id/tiktok/connect')
            ->assertRedirect()->assertSessionHas('tiktok_business_oauth_state');
    }

    public function test_callback_rejects_mismatched_state_without_exchanging(): void
    {
        Http::fake();
        $this->actingAs($this->user)->withSession(['tiktok_business_oauth_state' => 'expected'])
            ->get('/tiktok/callback?state=wrong&auth_code=code')
            ->assertRedirect(route('tiktok.business.status'))->assertSessionHas('error');
        Http::assertNothingSent();
        $this->assertSame(0, TikTokBusinessAuthorization::count());
    }

    public function test_callback_exchanges_code_and_encrypts_token(): void
    {
        Http::fake([
            'business-api.tiktok.com/*' => Http::response([
                'code' => 0,
                'data' => ['access_token' => 'test-token', 'advertiser_ids' => ['456']],
            ]),
        ]);
        $this->actingAs($this->user)->withSession(['tiktok_business_oauth_state' => 'expected'])
            ->get('/tiktok/callback?state=expected&auth_code=code')
            ->assertRedirect(route('tiktok.business.status'));
        $authorization = TikTokBusinessAuthorization::firstOrFail();
        $this->assertSame('connected', $authorization->status);
        $this->assertSame('test-token', $authorization->access_token);
        $this->assertSame(['456'], $authorization->advertiser_ids);
        $this->assertNotSame('test-token', DB::table('tiktok_business_authorizations')->value('access_token'));
        Http::assertSentCount(1);
        $this->get('/tiktok/callback?state=expected&auth_code=code')->assertSessionHas('error');
        Http::assertSentCount(1);
    }

    public function test_failed_exchange_does_not_store_token(): void
    {
        Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 40001], 200)]);
        $this->actingAs($this->user)->withSession(['tiktok_business_oauth_state' => 'expected'])
            ->get('/tiktok/callback?state=expected&auth_code=code');
        $authorization = TikTokBusinessAuthorization::firstOrFail();
        $this->assertSame('failed', $authorization->status);
        $this->assertNull($authorization->access_token);
    }
}
