<?php

namespace Tests\Feature\Jobs;

use App\Jobs\FetchYoutubeTranscript;
use App\Jobs\ProcessSermon;
use App\Models\Sermon;
use App\Models\User;
use App\Models\YoutubeConnection;
use App\SermonProcessingStatus;
use App\SermonSourceType;
use App\Services\SermonProcessingDispatcher;
use App\Services\YoutubeApiClient;
use App\Services\YoutubeCaptionParser;
use App\TranscriptSource;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class FetchYoutubeTranscriptTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_job_exits_when_sermon_was_deleted(): void
    {
        (new FetchYoutubeTranscript(999999))->handle(
            app(YoutubeApiClient::class),
            app(YoutubeCaptionParser::class),
            app(SermonProcessingDispatcher::class),
        );

        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_owned_video_caption_is_stored_and_notes_processing_is_queued(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        $this->fakeYoutubeResponses('UC-owned-channel');

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class),
            app(YoutubeCaptionParser::class),
            app(SermonProcessingDispatcher::class),
        );

        $sermon->refresh();
        $this->assertSame(SermonProcessingStatus::Queued, $sermon->processing_status);
        $this->assertSame(TranscriptSource::Provider, $sermon->transcript_source);
        $this->assertSame('caption-id', $sermon->provider_caption_id);
        $this->assertStringContainsString('God is faithful', $sermon->transcript);
        Queue::assertPushed(ProcessSermon::class, fn (ProcessSermon $job): bool => $job->sermonId === $sermon->id);
        Http::assertSentCount(3);
    }

    public function test_retrieved_caption_is_saved_without_openai_processing_while_policy_review_is_pending(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        config(['services.youtube.caption_ai_processing_enabled' => false]);
        $this->fakeYoutubeResponses('UC-owned-channel');

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class), app(YoutubeCaptionParser::class), app(SermonProcessingDispatcher::class),
        );

        $this->assertSame(SermonProcessingStatus::TranscriptReady, $sermon->refresh()->processing_status);
        $this->assertSame(TranscriptSource::Provider, $sermon->transcript_source);
        $this->assertStringContainsString('paused pending policy review', $sermon->processing_error);
        Queue::assertNotPushed(ProcessSermon::class);
        Http::assertSentCount(3);
    }

    public function test_video_from_another_channel_requires_a_user_supplied_transcript(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        Http::fake([
            'https://www.googleapis.com/youtube/v3/videos*' => Http::response([
                'items' => [['id' => 'dQw4w9WgXcQ', 'snippet' => ['channelId' => 'UC-someone-else']]],
            ]),
        ]);

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class),
            app(YoutubeCaptionParser::class),
            app(SermonProcessingDispatcher::class),
        );

        $sermon->refresh();
        $this->assertSame(SermonProcessingStatus::AwaitingTranscript, $sermon->processing_status);
        $this->assertNull($sermon->transcript);
        $this->assertStringContainsString('not owned by the connected YouTube channel', $sermon->processing_error);
        Queue::assertNotPushed(ProcessSermon::class);
        Http::assertSentCount(1);
    }

    public function test_video_without_downloadable_captions_requires_a_fallback(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        Http::fake([
            'https://www.googleapis.com/youtube/v3/videos*' => Http::response([
                'items' => [['id' => 'dQw4w9WgXcQ', 'snippet' => ['channelId' => 'UC-owned-channel']]],
            ]),
            'https://www.googleapis.com/youtube/v3/captions*' => Http::response(['items' => []]),
        ]);

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class),
            app(YoutubeCaptionParser::class),
            app(SermonProcessingDispatcher::class),
        );

        $sermon->refresh();
        $this->assertSame(SermonProcessingStatus::AwaitingTranscript, $sermon->processing_status);
        $this->assertStringContainsString('No downloadable caption track', $sermon->processing_error);
        Queue::assertNotPushed(ProcessSermon::class);
    }

    public function test_caption_download_forbidden_reports_permission_instead_of_expired_connection(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        $this->fakeYoutubeResponses('UC-owned-channel', Http::response([
            'error' => ['errors' => [['reason' => 'forbidden']]],
        ], 403));

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class), app(YoutubeCaptionParser::class), app(SermonProcessingDispatcher::class),
        );

        $this->assertSame(SermonProcessingStatus::AwaitingTranscript, $sermon->refresh()->processing_status);
        $this->assertStringContainsString('cannot download this caption', $sermon->processing_error);
        Queue::assertNotPushed(ProcessSermon::class);
    }

    public function test_short_caption_is_saved_but_notes_are_not_queued(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        $this->fakeYoutubeResponses('UC-owned-channel', Http::response("WEBVTT\n\n00:00:00.000 --> 00:00:11.000\nShort caption."));

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class), app(YoutubeCaptionParser::class), app(SermonProcessingDispatcher::class),
        );

        $this->assertSame(SermonProcessingStatus::AwaitingTranscript, $sermon->refresh()->processing_status);
        $this->assertSame('Short caption.', $sermon->transcript);
        $this->assertNotNull($sermon->provider_retrieved_at);
        Queue::assertNotPushed(ProcessSermon::class);

        $this->actingAs($sermon->user)->postJson("/api/v1/sermons/{$sermon->id}/process")
            ->assertUnprocessable()->assertJsonValidationErrors('sermon');
    }

    public function test_expired_access_token_is_refreshed_before_caption_retrieval(): void
    {
        Http::preventStrayRequests();
        Queue::fake([ProcessSermon::class]);
        $sermon = $this->youtubeSermon();
        $connection = $sermon->user->youtubeConnection;
        $connection->update(['token_expires_at' => now()->subMinute(), 'refresh_token' => 'refresh-token']);
        $this->fakeYoutubeResponses('UC-owned-channel');
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'refreshed-access-token',
            'expires_in' => 3600,
        ])]);

        (new FetchYoutubeTranscript($sermon->id))->handle(
            app(YoutubeApiClient::class), app(YoutubeCaptionParser::class), app(SermonProcessingDispatcher::class),
        );

        $this->assertSame(SermonProcessingStatus::Queued, $sermon->refresh()->processing_status);
        $this->assertSame('refreshed-access-token', $connection->refresh()->access_token);
        $this->assertSame('refresh-token', $connection->refresh_token);
        $this->assertSame([YoutubeApiClient::SCOPE], $connection->scopes);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'refresh_token');
        Queue::assertPushed(ProcessSermon::class);
    }

    public function test_terminal_provider_failure_records_a_safe_error_without_provider_details(): void
    {
        $sermon = $this->youtubeSermon();

        (new FetchYoutubeTranscript($sermon->id))->failed(new RuntimeException('private provider response'));

        $sermon->refresh();
        $this->assertSame(SermonProcessingStatus::Failed, $sermon->processing_status);
        $this->assertStringNotContainsString('private provider response', $sermon->processing_error);
    }

    private function youtubeSermon(): Sermon
    {
        config([
            'services.youtube.client_id' => 'client-id',
            'services.youtube.client_secret' => 'client-secret',
            'services.youtube.caption_ai_processing_enabled' => true,
        ]);
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create([
            'channel_id' => 'UC-owned-channel',
            'access_token' => 'access-token',
            'token_expires_at' => now()->addHour(),
        ]);

        return Sermon::factory()->for($user)->create([
            'source_type' => SermonSourceType::Url,
            'source_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'source_provider' => 'youtube',
            'provider_video_id' => 'dQw4w9WgXcQ',
            'processing_status' => SermonProcessingStatus::RetrievingTranscript,
            'transcript' => null,
            'transcript_source' => TranscriptSource::None,
            'processing_started_at' => now(),
        ]);
    }

    private function fakeYoutubeResponses(string $channelId, ?PromiseInterface $captionResponse = null): void
    {
        $caption = str_repeat('God is faithful in every season. ', 10);

        Http::fake([
            'https://www.googleapis.com/youtube/v3/videos*' => Http::response([
                'items' => [['id' => 'dQw4w9WgXcQ', 'snippet' => ['channelId' => $channelId]]],
            ]),
            'https://www.googleapis.com/youtube/v3/captions/caption-id*' => $captionResponse ?? Http::response("WEBVTT\n\n00:00:00.000 --> 00:01:00.000\n{$caption}"),
            'https://www.googleapis.com/youtube/v3/captions*' => Http::response([
                'items' => [[
                    'id' => 'caption-id',
                    'snippet' => ['language' => 'en', 'status' => 'serving', 'isDraft' => false, 'trackKind' => 'standard'],
                ]],
            ]),
        ]);
    }
}
