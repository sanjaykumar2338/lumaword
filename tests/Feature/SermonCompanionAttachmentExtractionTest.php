<?php

namespace Tests\Feature;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionAttachment;
use App\Models\User;
use App\SermonCompanionAttachmentProcessor;
use App\SermonCompanionDocumentExtractor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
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

    public function test_txt_document_text_is_extracted_for_review(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;

        $this->assertSame('Review these notes before generating a recap.', $extractor->extract("\xEF\xBB\xBFReview these notes before generating a recap.\n", 'notes.txt'));
    }

    public function test_docx_document_text_is_extracted_for_review(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;

        $this->assertSame('Faithful notes from DOCX.', $extractor->extract($this->docx('Faithful notes from DOCX.'), 'notes.docx'));
    }

    public function test_pdf_document_text_is_extracted_for_review(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Length 45 >>\nstream\nBT /F1 12 Tf (Faithful PDF notes.) Tj ET\nendstream\nendobj\n%%EOF";

        $this->assertSame('Faithful PDF notes.', $extractor->extract($pdf, 'notes.pdf'));
    }

    public function test_pdf_document_text_is_normalized_to_valid_utf8_before_persistence(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;
        $pdf = "%PDF-1.4\nstream\nBT (God, what do I do now? \xDE nd) Tj ET\nendstream\n%%EOF";

        $text = $extractor->extract($pdf, 'notes.pdf');

        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        $this->assertStringContainsString('God, what do I do now?', $text);
    }

    public function test_pdf_tounicode_font_mapping_preserves_ligatures(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;
        $cmap = "beginbfchar\n<0001> <0066>\n<0002> <0069>\nendbfchar";
        $pdf = "%PDF-1.4\nstream\n{$cmap}\nendstream\nstream\nBT <00010002> Tj ET\nendstream\n%%EOF";

        $this->assertSame('fi', $extractor->extract($pdf, 'notes.pdf'));
    }

    public function test_document_job_persists_extracted_text_for_mobile_review(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Document review', 'status' => 'extracting_notes']);
        Storage::disk('local')->put('notes.txt', 'Review this extracted sermon note.');
        $attachment = $companion->attachments()->create(['kind' => 'document', 'path' => 'notes.txt', 'original_name' => 'notes.txt', 'mime_type' => 'text/plain', 'size_bytes' => 34, 'status' => 'queued']);

        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'status' => 'awaiting_review', 'extracted_text' => 'Review this extracted sermon note.']);
        $this->assertSame('awaiting_review', $companion->refresh()->status);
    }

    public function test_unreadable_document_returns_a_safe_extraction_error(): void
    {
        $extractor = new SermonCompanionDocumentExtractor;

        $this->expectExceptionMessage('Document text could not be extracted. Upload a text-based PDF, DOCX, or TXT file.');
        $extractor->extract('%PDF-1.4 without text', 'notes.pdf');
    }

    public function test_job_marks_processing_failure_without_retaining_extracted_text(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Failed document', 'status' => 'extracting_notes']);
        Storage::disk('local')->put('notes.txt', 'private attachment');
        $attachment = $companion->attachments()->create(['kind' => 'document', 'path' => 'notes.txt', 'original_name' => 'notes.txt', 'mime_type' => 'text/plain', 'size_bytes' => 18, 'status' => 'queued']);
        $processor = $this->mock(SermonCompanionAttachmentProcessor::class);
        $processor->shouldReceive('process')->once()->andThrow(new RuntimeException('private extracted content must not be logged'));

        (new ProcessSermonCompanionAttachment($attachment->id))->handle($processor);

        $this->assertDatabaseHas('sermon_companion_attachments', ['id' => $attachment->id, 'status' => 'failed', 'extracted_text' => null, 'processing_error' => 'Attachment processing failed. Please retry.']);
        $this->assertSame('failed', $companion->refresh()->status);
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

    private function docx(string $text): string
    {
        $name = 'word/document.xml';
        $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>';
        $compressed = gzdeflate($xml);
        $crc = crc32($xml);
        $local = pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($xml), strlen($name), 0).$name.$compressed;
        $central = pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($xml), strlen($name), 0, 0, 0, 0, 0, 0).$name;
        $end = pack('VvvvvVVv', 0x06054B50, 0, 0, 1, 1, strlen($central), strlen($local), 0);

        return $local.$central.$end;
    }
}
