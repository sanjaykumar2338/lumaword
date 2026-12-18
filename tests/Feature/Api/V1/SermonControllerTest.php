<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\FetchYoutubeTranscript;
use App\Jobs\ProcessSermon;
use App\Models\AiUsageOverride;
use App\Models\Devotional;
use App\Models\Sermon;
use App\Models\SermonConversation;
use App\Models\SermonMessage;
use App\Models\SermonNote;
use App\Models\User;
use App\Models\YoutubeConnection;
use App\SermonProcessingStatus;
use App\SermonSourceType;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SermonControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_when_user_is_unauthenticated(): void
    {
        $this->getJson('/api/v1/sermons')->assertUnauthorized();
    }

    public function test_valid_transcript_creates_sermon_queues_processing_and_returns_201(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();
        $transcript = str_repeat('Jesus teaches faithful prayer and trust. ', 10);

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'transcript',
            'title' => 'A Life of Prayer',
            'transcript' => $transcript,
        ]);

        $response->assertCreated()->assertJsonPath('data.processing_status', 'queued');
        $sermon = Sermon::query()->sole();
        $this->assertSame($user->id, $sermon->user_id);
        $this->assertSame(trim($transcript), $sermon->transcript);
        Queue::assertPushed(ProcessSermon::class, fn (ProcessSermon $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_private_network_url_returns_422_and_creates_nothing(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'url',
            'source_url' => 'http://127.0.0.1/private-sermon',
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('source_url');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_public_url_is_saved_as_awaiting_transcript_without_queueing_processing(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'url',
            'source_url' => 'https://8.8.8.8/sermons/sunday-message',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.processing_status', 'awaiting_transcript')
            ->assertJsonPath('data.has_transcript', false)
            ->assertJsonPath('message', 'Sermon link saved. Add an authorized transcript or media file to continue.');
        Queue::assertNothingPushed();
    }

    public function test_connected_owner_channel_queues_authorized_youtube_caption_retrieval(): void
    {
        Queue::fake([FetchYoutubeTranscript::class]);
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'url',
            'source_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.processing_status', 'retrieving_transcript')
            ->assertJsonPath('data.provider_video_id', 'dQw4w9WgXcQ');
        $sermon = Sermon::query()->sole();
        Queue::assertPushed(FetchYoutubeTranscript::class, fn (FetchYoutubeTranscript $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_existing_youtube_sermon_can_be_retried_after_connection(): void
    {
        Queue::fake([FetchYoutubeTranscript::class]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->create([
            'source_type' => SermonSourceType::Url,
            'source_url' => 'https://youtu.be/7RPZ1cDsX5k',
            'source_provider' => 'youtube',
            'provider_video_id' => '7RPZ1cDsX5k',
            'transcript' => null,
            'processing_status' => SermonProcessingStatus::AwaitingTranscript,
        ]);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")
            ->assertUnprocessable()->assertJsonValidationErrors('sermon');

        YoutubeConnection::factory()->for($user)->create();

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")
            ->assertOk()->assertJsonPath('data.processing_status', 'retrieving_transcript')
            ->assertJsonPath('data.processing_error', null);
        Queue::assertPushed(FetchYoutubeTranscript::class, fn (FetchYoutubeTranscript $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_youtube_submission_without_connection_explains_how_to_continue(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'url',
            'source_url' => 'https://youtu.be/7RPZ1cDsX5k',
        ])->assertCreated()
            ->assertJsonPath('data.processing_status', 'awaiting_transcript')
            ->assertJsonPath('data.processing_error', 'Connect the YouTube channel that owns this video, then retry this sermon. You can also paste a transcript or upload authorized media.');
    }

    public function test_youtube_channel_or_playlist_link_returns_422(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'url',
            'source_url' => 'https://www.youtube.com/playlist?list=PL123',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source_url');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_unsupported_upload_type_returns_422_and_stores_nothing(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/api/v1/sermons', [
            'source_type' => 'upload',
            'media' => UploadedFile::fake()->create('sermon.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        $response->assertUnprocessable()->assertJsonValidationErrors('media');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_authorized_media_upload_is_stored_privately_and_queued(): void
    {
        Queue::fake([ProcessSermon::class]);
        Storage::fake('local');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/api/v1/sermons', [
            'source_type' => 'upload',
            'title' => 'Uploaded sermon',
            'media' => UploadedFile::fake()->create('sermon.mp3', 512, 'audio/mpeg'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()->assertJsonPath('data.processing_status', 'queued');
        $sermon = Sermon::query()->sole();
        $this->assertNotNull($sermon->media_path);
        Storage::disk('local')->assertExists($sermon->media_path);
        Queue::assertPushed(ProcessSermon::class, fn (ProcessSermon $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_oversized_media_upload_returns_422_and_stores_nothing(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $maximumKilobytes = (int) config('sermons.limits.maximum_upload_kilobytes');

        $response = $this->actingAs($user)->post('/api/v1/sermons', [
            'source_type' => 'upload',
            'media' => UploadedFile::fake()->create('sermon.mp3', $maximumKilobytes + 1, 'audio/mpeg'),
        ], ['Accept' => 'application/json']);

        $response->assertUnprocessable()->assertJsonValidationErrors('media');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_oversized_transcript_returns_422_and_creates_nothing(): void
    {
        $user = User::factory()->create();
        $maximumCharacters = (int) config('sermons.limits.maximum_transcript_characters');

        $response = $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'transcript',
            'transcript' => str_repeat('x', $maximumCharacters + 1),
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('transcript');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_sermon_creation_rejects_invalid_transcription_language(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/sermons', [
            'source_type' => 'transcript',
            'transcript' => str_repeat('The sermon calls us to faithful practice. ', 8),
            'transcript_language' => 'English',
        ])->assertUnprocessable()->assertJsonValidationErrors('transcript_language');
        $this->assertDatabaseCount('sermons', 0);
    }

    public function test_user_cannot_view_another_users_sermon(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $sermon = Sermon::factory()->for($owner)->create();

        $this->actingAs($otherUser)->getJson("/api/v1/sermons/{$sermon->id}")->assertForbidden();
    }

    public function test_library_filters_only_the_authenticated_users_sermons(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        Sermon::factory()->for($user)->create([
            'title' => 'Grace in the Wilderness',
            'processing_status' => SermonProcessingStatus::Completed,
        ]);
        Sermon::factory()->for($user)->create(['title' => 'Unrelated Message']);
        Sermon::factory()->for($otherUser)->create([
            'title' => 'Grace in Another Account',
            'processing_status' => SermonProcessingStatus::Completed,
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/sermons?search=Grace&status=completed&per_page=10')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Grace in the Wilderness')
            ->assertJsonMissingPath('data.0.transcript');
    }

    public function test_owner_can_update_title_and_read_status_and_notes(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        $notes = SermonNote::factory()->for($sermon)->create();

        $this->actingAs($user)
            ->patchJson("/api/v1/sermons/{$sermon->id}", ['title' => 'Updated sermon title'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Updated sermon title');

        $this->actingAs($user)
            ->getJson("/api/v1/sermons/{$sermon->id}/status")
            ->assertOk()
            ->assertJsonPath('data.processing_status', 'completed');

        $this->actingAs($user)
            ->getJson("/api/v1/sermons/{$sermon->id}/notes")
            ->assertOk()
            ->assertJsonPath('data.id', $notes->id);
    }

    public function test_stale_processing_is_marked_failed_with_a_safe_retry_message(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->create([
            'processing_status' => SermonProcessingStatus::Analyzing,
            'processing_started_at' => now()->subSeconds((int) config('sermons.processing.stale_after_seconds') + 1),
        ]);

        $response = $this->actingAs($user)->getJson("/api/v1/sermons/{$sermon->id}");

        $response
            ->assertOk()
            ->assertJsonPath('data.processing_status', 'failed')
            ->assertJsonPath('data.processing_error', 'Processing took longer than expected. Please retry. If it continues, contact support.');
        $this->assertSame(SermonProcessingStatus::Failed, $sermon->refresh()->processing_status);
    }

    public function test_failed_sermon_can_be_retried_and_clears_the_previous_error(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->failed()->create();

        $response = $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process");

        $response
            ->assertOk()
            ->assertJsonPath('data.processing_status', 'queued')
            ->assertJsonPath('data.processing_error', null);
        Queue::assertPushed(ProcessSermon::class, fn (ProcessSermon $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_completed_sermon_without_analysis_can_be_retried(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create([
            'transcript' => str_repeat('The sermon teaches faithful prayer. ', 8),
        ]);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")
            ->assertOk()
            ->assertJsonPath('data.processing_status', 'queued')
            ->assertJsonPath('data.notes', null);

        Queue::assertPushed(ProcessSermon::class, fn (ProcessSermon $job): bool => $job->sermonId === $sermon->id);
    }

    public function test_transcript_submission_replaces_notes_and_queues_processing(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        SermonNote::factory()->for($sermon)->create();
        SermonConversation::factory()->for($user)->for($sermon)->create();
        $replacement = str_repeat('A replacement transcript grounded in the actual sermon. ', 8);

        $response = $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/transcript", [
            'transcript' => $replacement,
            'process' => true,
        ]);

        $response->assertOk()->assertJsonPath('data.processing_status', 'queued');
        $this->assertSame(trim($replacement), $sermon->refresh()->transcript);
        $this->assertDatabaseCount('sermon_notes', 0);
        $this->assertDatabaseCount('sermon_conversations', 0);
        Queue::assertPushed(ProcessSermon::class);
    }

    public function test_owner_can_delete_sermon_and_notes(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $path = 'sermons/'.$user->id.'/media/failed.wav';
        Storage::disk('local')->put($path, 'audio');
        $sermon = Sermon::factory()->for($user)->failed()->create(['media_path' => $path]);
        SermonNote::factory()->for($sermon)->create();
        $conversation = SermonConversation::factory()->for($user)->for($sermon)->create();
        SermonMessage::factory()->for($conversation, 'conversation')->create();
        Devotional::factory()->for($user)->create(['sermon_id' => $sermon->id]);

        $this->actingAs($user)->deleteJson("/api/v1/sermons/{$sermon->id}")->assertNoContent();

        $this->assertDatabaseCount('sermons', 0);
        $this->assertDatabaseCount('sermon_notes', 0);
        $this->assertDatabaseCount('sermon_conversations', 0);
        $this->assertDatabaseCount('sermon_messages', 0);
        $this->assertDatabaseCount('devotionals', 0);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_another_user_cannot_delete_sermon_or_media(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $path = 'sermons/demo/media/owned.wav';
        Storage::disk('local')->put($path, 'audio');
        $sermon = Sermon::factory()->for($owner)->create(['media_path' => $path]);

        $this->actingAs($other)->deleteJson("/api/v1/sermons/{$sermon->id}")->assertForbidden();

        $this->assertDatabaseHas('sermons', ['id' => $sermon->id]);
        Storage::disk('local')->assertExists($path);
    }

    public function test_sermon_processing_uses_the_users_daily_ai_override(): void
    {
        Queue::fake([ProcessSermon::class]);
        $user = User::factory()->create();
        AiUsageOverride::query()->create(['user_id' => $user->id, 'daily_limit' => 1, 'monthly_limit' => 100]);
        Sermon::factory()->for($user)->create(['processing_started_at' => now()]);
        $sermon = Sermon::factory()->for($user)->create();

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")
            ->assertUnprocessable()
            ->assertJsonPath('errors.sermon.0', 'Your configurable daily sermon-processing limit has been reached. Try again tomorrow.');
    }

    public function test_sixth_processing_request_returns_429(): void
    {
        Queue::fake([ProcessSermon::class]);
        RateLimiter::clear('');
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->create();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")->assertOk();
        }

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/process")->assertTooManyRequests();
    }
}
