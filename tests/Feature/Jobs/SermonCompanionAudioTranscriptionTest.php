<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionAttachment;
use App\Models\User;
use App\SermonCompanionAttachmentProcessor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SermonCompanionAudioTranscriptionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_selected_language_is_sent_and_original_transcript_remains_reviewable(): void
    {
        config(['services.openai.key' => 'test-key']);
        [$user, $companion, $attachment] = $this->audioAttachment('en');
        $payload = [];
        Http::fake(function ($request) use (&$payload) {
            $payload = $request->data();

            return Http::response(['text' => 'Be doers of the word.', 'language' => 'en']);
        });

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertSame('en', collect($payload)->firstWhere('name', 'language')['contents'] ?? null);
        $this->assertSame('Be doers of the word.', $attachment->refresh()->extracted_text);
        $this->actingAs($user)->patchJson("/api/v1/sermon-companions/{$companion->id}", ['confirmed_notes' => 'Be doers of the word, James 1:22.'])->assertOk();
        $this->assertSame('Be doers of the word.', $attachment->refresh()->extracted_text);
        $this->assertSame('Be doers of the word, James 1:22.', $companion->refresh()->confirmed_notes);
    }

    public function test_empty_transcript_fails_with_actionable_error_without_retrying(): void
    {
        config(['services.openai.key' => 'test-key']);
        [, $companion, $attachment] = $this->audioAttachment();
        Http::fake(['https://api.openai.com/v1/audio/transcriptions' => Http::response(['text' => '  '])]);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertSame('failed', $attachment->refresh()->status);
        $this->assertTrue($attachment->is_unclear);
        $this->assertSame('No speech was detected. Review the recording, then record again in a quieter place.', $attachment->processing_error);
        $this->assertSame('failed', $companion->refresh()->status);
        Http::assertSentCount(1);
    }

    /** @return array{User, SermonCompanion, SermonCompanionAttachment} */
    private function audioAttachment(?string $language = null): array
    {
        Storage::fake('local');
        Storage::disk('local')->put('sample.wav', 'sample audio');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Audio note', 'status' => 'extracting_notes']);
        $attachment = $companion->attachments()->create(['kind' => 'audio', 'path' => 'sample.wav', 'original_name' => 'sample.wav', 'mime_type' => 'audio/wav', 'size_bytes' => 12, 'language' => $language, 'status' => 'queued']);

        return [$user, $companion, $attachment];
    }
}
