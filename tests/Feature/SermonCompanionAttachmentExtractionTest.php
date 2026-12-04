<?php

namespace Tests\Feature;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionAttachment;
use App\Models\User;
use App\SermonCompanionAttachmentProcessor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SermonCompanionAttachmentExtractionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_image_language_name_is_normalized_and_extracted_text_is_returned_by_api(): void
    {
        [$user, $companion, $attachment] = $this->attachment('image');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => json_encode(['extracted_text' => 'Love your neighbor.', 'is_unclear' => false, 'language' => 'English'])]]]]])]);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'extracted_text' => 'Love your neighbor.', 'language' => 'en', 'status' => 'awaiting_review']);
        $this->actingAs($user)->getJson("/api/v1/sermon-companions/{$companion->id}")->assertOk()
            ->assertJsonPath('data.attachments.0.extracted_text', 'Love your neighbor.')
            ->assertJsonPath('data.attachments.0.language', 'en');
        Http::assertSentCount(1);
    }

    public function test_unknown_image_language_is_null_without_losing_extracted_text(): void
    {
        [$user, $companion, $attachment] = $this->attachment('image');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['output' => [['content' => [['type' => 'output_text', 'text' => json_encode(['extracted_text' => 'A clear note.', 'is_unclear' => false, 'language' => 'Unknown language'])]]]]])]);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'extracted_text' => 'A clear note.', 'language' => null]);
        $this->actingAs($user)->getJson("/api/v1/sermon-companions/{$companion->id}")->assertOk()
            ->assertJsonPath('data.attachments.0.extracted_text', 'A clear note.')
            ->assertJsonPath('data.attachments.0.language', null);
    }

    public function test_audio_language_name_is_normalized_and_extracted_text_is_returned_by_api(): void
    {
        [$user, $companion, $attachment] = $this->attachment('audio');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Keep the faith.', 'language' => 'English'])]);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'extracted_text' => 'Keep the faith.', 'language' => 'en', 'status' => 'awaiting_review']);
        $this->actingAs($user)->getJson("/api/v1/sermon-companions/{$companion->id}")->assertOk()
            ->assertJsonPath('data.attachments.0.extracted_text', 'Keep the faith.')
            ->assertJsonPath('data.attachments.0.language', 'en');
        Http::assertSentCount(1);
    }

    public function test_unknown_audio_language_preserves_selected_code(): void
    {
        [$user, $companion, $attachment] = $this->attachment('audio', 'es');
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Mantengan la fe.', 'language' => 'unrecognized'])]);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'extracted_text' => 'Mantengan la fe.', 'language' => 'es']);
        $this->actingAs($user)->getJson("/api/v1/sermon-companions/{$companion->id}")->assertOk()
            ->assertJsonPath('data.attachments.0.extracted_text', 'Mantengan la fe.')
            ->assertJsonPath('data.attachments.0.language', 'es');
    }

    /** @return array{User, SermonCompanion, SermonCompanionAttachment} */
    private function attachment(string $kind, ?string $language = null): array
    {
        config(['services.openai.key' => 'test-key']);
        Storage::fake('local');
        $path = $kind === 'image' ? 'notes.png' : 'notes.wav';
        Storage::disk('local')->put($path, 'private attachment');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Notes', 'status' => 'extracting_notes']);
        $attachment = $companion->attachments()->create(['kind' => $kind, 'path' => $path, 'original_name' => $path, 'mime_type' => $kind === 'image' ? 'image/png' : 'audio/wav', 'size_bytes' => 18, 'language' => $language, 'status' => 'queued']);

        return [$user, $companion, $attachment];
    }
}
