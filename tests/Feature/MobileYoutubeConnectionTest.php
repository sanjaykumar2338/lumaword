<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\YoutubeConnection;
use App\Services\YoutubeApiClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MobileYoutubeConnectionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_bearer_authenticated_mobile_flow_returns_to_app_and_consumes_state(): void
    {
        config([
            'cache.default' => 'array',
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.redirect_uri' => 'https://luma.test/api/v1/youtube/callback',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access-token',
                'refresh_token' => 'refresh-token',
                'expires_in' => 3600,
                'scope' => YoutubeApiClient::SCOPE,
            ]),
            'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
                'items' => [['id' => 'UC-owned', 'snippet' => ['title' => 'Owned Channel']]],
            ]),
        ]);
        $user = User::factory()->create();
        $token = $user->createToken('mobile-test')->plainTextToken;

        $start = $this->withToken($token)->postJson('/api/v1/mobile/youtube/connection', ['privacy_policy_accepted' => true]);
        $start->assertOk();
        parse_str((string) parse_url($start->json('authorization_url'), PHP_URL_QUERY), $parameters);
        $this->assertStringStartsWith('mobile_', $parameters['state']);

        $this->get('/api/v1/youtube/callback?'.http_build_query([
            'state' => $parameters['state'], 'code' => 'authorization-code',
        ]))->assertRedirect('luma://youtube-connection?result=connected');
        $this->assertSame('UC-owned', YoutubeConnection::query()->sole()->channel_id);
        $this->assertNotNull($user->refresh()->youtube_privacy_accepted_at);

        $this->get('/api/v1/youtube/callback?'.http_build_query([
            'state' => $parameters['state'], 'code' => 'authorization-code',
        ]))->assertRedirect('luma://youtube-connection?result=connection_failed');
        Http::assertSentCount(2);
    }

    public function test_mobile_start_requires_authentication_and_invalid_state_never_contacts_google(): void
    {
        Http::preventStrayRequests();
        $this->postJson('/api/v1/mobile/youtube/connection')->assertUnauthorized();
        $this->get('/api/v1/youtube/callback?state=mobile_invalid&code=authorization-code')
            ->assertRedirect('luma://youtube-connection?result=connection_failed');
        Http::assertNothingSent();
    }

    public function test_mobile_start_requires_privacy_policy_consent_before_contacting_google(): void
    {
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
        ]);
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $token = $user->createToken('mobile-test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/mobile/youtube/connection')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['privacy_policy_accepted']);

        $this->assertNull($user->refresh()->youtube_privacy_accepted_at);
        Http::assertNothingSent();
    }
}
