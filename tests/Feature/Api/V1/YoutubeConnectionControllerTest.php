<?php

namespace Tests\Feature\Api\V1;

use App\Models\Sermon;
use App\Models\User;
use App\Models\YoutubeConnection;
use App\Services\YoutubeApiClient;
use App\TranscriptSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class YoutubeConnectionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unauthenticated_user_cannot_read_connection_status(): void
    {
        $this->getJson('/api/v1/youtube/connection')->assertUnauthorized();
    }

    public function test_connection_status_exposes_channel_but_not_tokens(): void
    {
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.caption_ai_processing_enabled' => false,
        ]);
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create(['channel_title' => 'Grace Church']);

        $response = $this->actingAs($user)->getJson('/api/v1/youtube/connection');

        $response
            ->assertOk()
            ->assertJsonPath('configured', true)
            ->assertJsonPath('caption_ai_processing_enabled', false)
            ->assertJsonPath('connected', true)
            ->assertJsonPath('channel.title', 'Grace Church')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('refresh_token');
    }

    public function test_connection_status_reports_the_effective_caption_ai_flag(): void
    {
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.caption_ai_processing_enabled' => true,
        ]);
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/youtube/connection')
            ->assertOk()
            ->assertJsonPath('caption_ai_processing_enabled', true);
    }

    public function test_connection_start_returns_google_authorization_url_and_stores_state(): void
    {
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.redirect_uri' => 'https://luma.test/api/v1/youtube/callback',
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/youtube/connection', ['privacy_policy_accepted' => true]);

        $response->assertOk()->assertSessionHas('youtube_oauth_state');
        $authorizationUrl = $response->json('authorization_url');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $authorizationUrl);
        $this->assertStringContainsString(rawurlencode(YoutubeApiClient::SCOPE), $authorizationUrl);
        $this->assertStringContainsString('prompt=select_account%20consent', $authorizationUrl);
        $this->assertNotNull($user->refresh()->youtube_privacy_accepted_at);
    }

    public function test_connection_start_requires_privacy_policy_consent_before_contacting_google(): void
    {
        Http::preventStrayRequests();
        config(['services.youtube.client_id' => 'client-id', 'services.youtube.client_secret' => 'client-secret']);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/youtube/connection')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['privacy_policy_accepted']);

        $this->assertNull($user->refresh()->youtube_privacy_accepted_at);
        Http::assertNothingSent();
    }

    public function test_callback_stores_encrypted_tokens_for_the_authorized_channel(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'plain-access-token',
                'refresh_token' => 'plain-refresh-token',
                'expires_in' => 3600,
                'scope' => YoutubeApiClient::SCOPE,
            ]),
            'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
                'items' => [['id' => 'UC-owned-channel', 'snippet' => ['title' => 'Owned Church Channel']]],
            ]),
        ]);
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.redirect_uri' => 'https://luma.test/api/v1/youtube/callback',
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['youtube_oauth_state' => 'expected-state'])
            ->get('/api/v1/youtube/callback?state=expected-state&code=authorization-code');

        $response->assertRedirect('/sermons/new?youtube=connected');
        $connection = YoutubeConnection::query()->sole();
        $this->assertSame('UC-owned-channel', $connection->channel_id);
        $this->assertSame('plain-access-token', $connection->access_token);
        $this->assertNotSame('plain-access-token', DB::table('youtube_connections')->value('access_token'));
        Http::assertSentCount(2);
    }

    public function test_callback_rejects_invalid_state_without_contacting_google(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['youtube_oauth_state' => 'expected-state'])
            ->get('/api/v1/youtube/callback?state=wrong-state&code=authorization-code');

        $response->assertRedirect('/sermons/new?youtube=connection_failed');
        $this->assertDatabaseCount('youtube_connections', 0);
        Http::assertNothingSent();
    }

    public function test_callback_does_not_reuse_another_channels_refresh_token(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'new-access-token',
                'expires_in' => 3600,
                'scope' => YoutubeApiClient::SCOPE,
            ]),
            'https://www.googleapis.com/youtube/v3/channels*' => Http::response([
                'items' => [['id' => 'UC-new-channel', 'snippet' => ['title' => 'New Channel']]],
            ]),
        ]);
        config(['services.youtube.client_id' => 'client-id', 'services.youtube.client_secret' => 'client-secret']);
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create(['channel_id' => 'UC-old-channel', 'refresh_token' => 'old-refresh-token']);

        $this->actingAs($user)->withSession(['youtube_oauth_state' => 'expected-state'])
            ->get('/api/v1/youtube/callback?state=expected-state&code=authorization-code')
            ->assertRedirect('/sermons/new?youtube=connection_failed');

        $connection = $user->youtubeConnection()->firstOrFail();
        $this->assertSame('UC-old-channel', $connection->channel_id);
        $this->assertSame('old-refresh-token', $connection->refresh_token);
    }

    public function test_disconnect_removes_only_the_authenticated_users_connection(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response('', 200)]);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create(['refresh_token' => 'disconnect-refresh-token']);
        $otherConnection = YoutubeConnection::factory()->for($otherUser)->create();
        $providerSermon = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider]);
        $pastedSermon = Sermon::factory()->for($user)->create();

        $response = $this->actingAs($user)->deleteJson('/api/v1/youtube/connection');

        $response->assertOk()->assertJsonPath('message', 'YouTube channel disconnected and retrieved caption studies deleted.');
        $this->assertDatabaseMissing('youtube_connections', ['user_id' => $user->id]);
        $this->assertModelExists($otherConnection);
        $this->assertModelMissing($providerSermon);
        $this->assertModelExists($pastedSermon);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke'
            && $request['token'] === 'disconnect-refresh-token');
        Http::assertSentCount(1);
    }

    public function test_disconnect_cleans_up_legacy_caption_data_without_a_connection(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $providerSermon = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider]);

        $this->actingAs($user)->deleteJson('/api/v1/youtube/connection')->assertOk();

        $this->assertModelMissing($providerSermon);
        Http::assertNothingSent();
    }

    public function test_failed_google_revocation_keeps_tokens_and_caption_data(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response(['error' => 'server_error'], 503)]);
        $user = User::factory()->create();
        $connection = YoutubeConnection::factory()->for($user)->create();
        $providerSermon = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider]);

        $this->actingAs($user)->deleteJson('/api/v1/youtube/connection')->assertServerError();

        $this->assertModelExists($connection);
        $this->assertModelExists($providerSermon);
        Http::assertSentCount(1);
    }
}
