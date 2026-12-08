<?php

namespace Tests\Feature\Commands;

use App\Models\Devotional;
use App\Models\Sermon;
use App\Models\SermonConversation;
use App\Models\SermonNote;
use App\Models\User;
use App\Models\YoutubeConnection;
use App\SermonProcessingStatus;
use App\TranscriptSource;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MaintainYoutubeDataTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_expired_caption_studies_and_dependents_are_deleted_while_user_content_remains(): void
    {
        $this->travelTo('2026-12-04 12:00:00 UTC');
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $expired = Sermon::factory()->for($user)->create([
            'transcript_source' => TranscriptSource::Provider,
            'provider_retrieved_at' => now()->subDays(30),
        ]);
        $fresh = Sermon::factory()->for($user)->create([
            'transcript_source' => TranscriptSource::Provider,
            'provider_retrieved_at' => now()->subDays(10),
        ]);
        $undatedLegacy = Sermon::factory()->for($user)->create([
            'transcript_source' => TranscriptSource::Provider,
            'provider_retrieved_at' => null,
        ]);
        $pasted = Sermon::factory()->for($user)->create();
        $notes = SermonNote::factory()->for($expired)->create();
        $devotional = Devotional::factory()->for($user)->create(['sermon_id' => $expired->id]);

        $this->artisan('youtube:data-maintain')->assertExitCode(0);

        $this->assertModelMissing($expired);
        $this->assertModelMissing($undatedLegacy);
        $this->assertModelMissing($notes);
        $this->assertModelMissing($devotional);
        $this->assertModelExists($fresh);
        $this->assertModelExists($pasted);
        Http::assertNothingSent();
    }

    public function test_external_google_revocation_deletes_connection_and_caption_studies(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $user = User::factory()->create();
        $connection = YoutubeConnection::factory()->for($user)->create(['refresh_token' => 'revoked-token']);
        $provider = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider, 'provider_retrieved_at' => now()]);
        $pasted = Sermon::factory()->for($user)->create();

        $this->artisan('youtube:data-maintain')->assertExitCode(0);

        $this->assertModelMissing($connection);
        $this->assertModelMissing($provider);
        $this->assertModelExists($pasted);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['refresh_token'] === 'revoked-token');
        Http::assertSentCount(1);
    }

    public function test_existing_ai_results_from_fresh_captions_are_removed_while_caption_remains(): void
    {
        Http::preventStrayRequests();
        config(['services.youtube.caption_ai_processing_enabled' => false]);
        $user = User::factory()->create();
        $provider = Sermon::factory()->for($user)->create([
            'transcript_source' => TranscriptSource::Provider,
            'provider_retrieved_at' => now(),
        ]);
        $notes = SermonNote::factory()->for($provider)->create();
        $conversation = SermonConversation::factory()->for($user)->for($provider)->create();
        $devotional = Devotional::factory()->for($user)->create(['sermon_id' => $provider->id]);

        $this->artisan('youtube:data-maintain')->assertExitCode(0);

        $this->assertModelExists($provider);
        $this->assertSame(SermonProcessingStatus::TranscriptReady, $provider->refresh()->processing_status);
        $this->assertModelMissing($notes);
        $this->assertModelMissing($conversation);
        $this->assertModelMissing($devotional);
        Http::assertNothingSent();
    }

    public function test_transient_google_failure_preserves_connection_and_data_for_retry(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'server_error'], 503)]);
        Log::spy();
        $user = User::factory()->create();
        $connection = YoutubeConnection::factory()->for($user)->create();
        $provider = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider, 'provider_retrieved_at' => now()]);

        $this->artisan('youtube:data-maintain')->assertExitCode(1);

        $this->assertModelExists($connection);
        $this->assertModelExists($provider);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'YouTube authorization reconfirmation failed.'
            && $context['connection_id'] === $connection->id)->once();
        Http::assertSentCount(1);
    }

    public function test_valid_authorization_is_refreshed_without_deleting_studies(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'new-access-token',
            'expires_in' => 3600,
        ])]);
        $user = User::factory()->create();
        $connection = YoutubeConnection::factory()->for($user)->create(['access_token' => 'old-access-token']);
        $provider = Sermon::factory()->for($user)->create(['transcript_source' => TranscriptSource::Provider, 'provider_retrieved_at' => now()]);

        $this->artisan('youtube:data-maintain')->assertExitCode(0);

        $this->assertSame('new-access-token', $connection->refresh()->access_token);
        $this->assertModelExists($provider);
        Http::assertSentCount(1);
    }

    public function test_maintenance_is_scheduled_daily_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains($event->getSummaryForDisplay(), 'youtube:data-maintain'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
