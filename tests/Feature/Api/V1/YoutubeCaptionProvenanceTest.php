<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\ProcessSermon;
use App\Models\Sermon;
use App\Models\User;
use App\SermonProcessingStatus;
use App\TranscriptSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class YoutubeCaptionProvenanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_supplied_transcript_replaces_retrieved_caption_and_queues_ai(): void
    {
        Queue::fake([ProcessSermon::class]);
        config(['services.youtube.caption_ai_processing_enabled' => false]);
        $user = User::factory()->create();
        $retrievedAt = now()->subDays(5);
        $sermon = Sermon::factory()->for($user)->create([
            'source_provider' => 'youtube',
            'transcript_source' => TranscriptSource::Provider,
            'provider_caption_id' => 'caption-123',
            'provider_retrieved_at' => $retrievedAt,
        ]);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/transcript", [
            'transcript' => str_repeat('Edited caption text. ', 20),
            'process' => true,
        ])->assertOk()
            ->assertJsonPath('data.transcript_source', 'pasted')
            ->assertJsonPath('message', 'Transcript saved and queued for processing.');

        $sermon->refresh();
        $this->assertNull($sermon->provider_caption_id);
        $this->assertNull($sermon->provider_retrieved_at);
        $this->assertSame(SermonProcessingStatus::Queued, $sermon->processing_status);
        Queue::assertPushed(ProcessSermon::class);
    }
}
