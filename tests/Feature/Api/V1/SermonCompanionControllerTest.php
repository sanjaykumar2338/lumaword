<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionDevotionalDay;
use App\Models\SermonCompanionProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SermonCompanionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_authenticated_user_can_create_update_and_reload_a_companion(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson('/api/v1/sermon-companions', ['title' => 'Faithful prayer', 'speaker' => 'Pastor A', 'personal_notes' => 'Prayer is a daily practice.', 'scripture_references' => ['John 3:16']]);
        $response->assertCreated()->assertJsonPath('data.status', 'awaiting_review');
        $companion = SermonCompanion::query()->sole();
        $this->actingAs($user)->patchJson("/api/v1/sermon-companions/{$companion->id}", ['confirmed_notes' => 'Prayer is a daily practice.'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->actingAs($user)->getJson("/api/v1/sermon-companions/{$companion->id}")->assertOk()->assertJsonPath('data.confirmed_notes', 'Prayer is a daily practice.');
    }

    public function test_journal_autosave_is_private_and_idempotent(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Private notes', 'status' => 'ready']);
        $payload = ['entry_type' => 'journal', 'client_key' => 'draft-1', 'content' => 'First answer'];
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/journal", $payload)->assertCreated();
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/journal", [...$payload, 'content' => 'Updated answer'])->assertOk();
        $this->assertDatabaseCount('sermon_companion_journal_entries', 1);
        $this->assertDatabaseHas('sermon_companion_journal_entries', ['content' => 'Updated answer']);
        $this->actingAs($otherUser)->getJson("/api/v1/sermon-companions/{$companion->id}/journal")->assertForbidden();
    }

    public function test_note_upload_is_validated_and_stored_on_private_disk(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Handwritten notes', 'status' => 'draft']);
        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", ['kind' => 'image', 'file' => UploadedFile::fake()->create('notes.png', 10, 'image/png')], ['Accept' => 'application/json'])->assertOk();
        $attachment = $companion->attachments()->sole();
        $this->assertDatabaseHas('sermon_companion_attachments', ['sermon_companion_id' => $companion->id, 'kind' => 'image', 'status' => 'queued']);
        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_document_upload_is_stored_privately_and_queued(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Document notes', 'status' => 'draft']);

        $response = $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('data.attachments.0.kind', 'document');
        $attachment = $companion->attachments()->sole();
        $this->assertSame('queued', $attachment->status);
        Storage::disk('local')->assertExists($attachment->path);
        Queue::assertPushed(ProcessSermonCompanionAttachment::class, fn (ProcessSermonCompanionAttachment $job): bool => $job->attachmentId === $attachment->id);
    }

    public function test_docx_upload_uses_the_mobile_multipart_contract(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'DOCX notes', 'status' => 'draft']);

        $response = $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.docx', $this->docxPackage()),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('data.attachments.0.original_name', 'notes.docx');
        $attachment = $companion->attachments()->sole();
        $this->assertDatabaseHas('sermon_companion_attachments', ['sermon_companion_id' => $companion->id, 'kind' => 'document', 'original_name' => 'notes.docx', 'status' => 'queued']);
    }

    public function test_docx_upload_rejects_an_archive_missing_required_ooxml_entries(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Invalid DOCX', 'status' => 'draft']);

        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.docx', $this->zipPackage(['word/document.xml' => '<w:document/>'])),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('sermon_companion_attachments', 0);
    }

    public function test_docx_upload_rejects_archive_path_traversal(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Malicious DOCX', 'status' => 'draft']);

        $entries = $this->docxEntries();
        $entries['../outside.txt'] = 'must not be accepted';

        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.docx', $this->zipPackage($entries)),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('sermon_companion_attachments', 0);
    }

    public function test_docx_upload_preserves_the_configured_size_limit(): void
    {
        config(['sermon_companion.upload.max_kb' => 1]);
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Large DOCX', 'status' => 'draft']);
        $entries = $this->docxEntries();
        $entries['word/media/attachment.bin'] = random_bytes(2048);

        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.docx', $this->zipPackage($entries)),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('sermon_companion_attachments', 0);
    }

    public function test_mobile_confirmation_marks_extracted_attachments_as_reviewed(): void
    {
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Document notes', 'status' => 'awaiting_review']);
        $attachment = $companion->attachments()->create([
            'kind' => 'document',
            'path' => 'notes.pdf',
            'original_name' => 'notes.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 20,
            'status' => 'awaiting_review',
            'extracted_text' => 'The Lord is my shepherd.',
        ]);

        $response = $this->actingAs($user)->patchJson("/api/v1/sermon-companions/{$companion->id}", [
            'confirmed_notes' => 'The Lord is my shepherd.',
        ]);

        $response->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertSame('reviewed', $attachment->refresh()->status);
        $this->assertNotNull($companion->refresh()->reviewed_at);
    }

    public function test_legacy_document_upload_is_rejected(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Legacy notes', 'status' => 'draft']);

        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->create('notes.doc', 10, 'application/msword'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('sermon_companion_attachments', 0);
    }

    public function test_other_user_cannot_upload_a_companion_attachment(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $companion = $owner->sermonCompanions()->create(['title' => 'Private notes', 'status' => 'draft']);

        $this->actingAs($other)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ], ['Accept' => 'application/json'])->assertForbidden();

        Storage::disk('local')->assertDirectoryEmpty('sermon-companions');
    }

    public function test_attachment_language_must_be_two_lowercase_letters_when_supplied(): void
    {
        Queue::fake();
        Storage::fake('local');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Audio note', 'status' => 'draft']);

        $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", ['kind' => 'image', 'language' => 'English', 'file' => UploadedFile::fake()->create('notes.png', 10, 'image/png')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('language');
        $this->assertDatabaseCount('sermon_companion_attachments', 0);
    }

    public function test_devotional_completion_updates_resume_progress_and_midweek_check_in(): void
    {
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Progress', 'status' => 'completed']);
        $plan = $companion->devotionalPlans()->create(['user_id' => $user->id, 'days_count' => 5, 'status' => 'completed']);
        $days = collect(range(1, 5))->map(fn (int $day): SermonCompanionDevotionalDay => $plan->days()->create(['day_number' => $day, 'title' => "Day {$day}", 'theme' => 'Theme', 'scripture_reference' => 'John 3:16', 'translation' => 'WEB', 'scripture_text' => 'For God so loved the world.', 'reflection' => 'Reflection', 'reflection_question' => 'Question?', 'practical_application' => 'Application', 'prayer' => 'Prayer']));
        SermonCompanionProgress::query()->create(['sermon_companion_devotional_plan_id' => $plan->id, 'user_id' => $user->id, 'current_day' => 1, 'completed_days' => [], 'last_activity_at' => now()]);
        $this->actingAs($user)->postJson("/api/v1/sermon-companion-days/{$days[0]->id}/complete")->assertOk();
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/journal", ['entry_type' => 'midweek_check_in', 'content' => 'I am encouraged.'])->assertCreated();
        $progress = $plan->progress()->firstOrFail();
        $this->assertSame([1], $progress->completed_days);
        $this->assertSame(20, $progress->completion_percentage);
        $this->assertNotNull($progress->midweek_check_in);
    }

    public function test_other_user_cannot_view_or_complete_devotional_days(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $companion = $owner->sermonCompanions()->create(['title' => 'Private plan', 'status' => 'completed']);
        $plan = $companion->devotionalPlans()->create(['user_id' => $owner->id, 'days_count' => 5, 'status' => 'completed']);
        $day = $plan->days()->create(['day_number' => 1, 'title' => 'Day one', 'theme' => 'Faith', 'scripture_reference' => 'John 3:16', 'translation' => 'WEB', 'scripture_text' => 'For God so loved the world.', 'reflection' => 'Reflect', 'reflection_question' => 'Question?', 'practical_application' => 'Act', 'prayer' => 'Pray']);

        $this->actingAs($other)->getJson("/api/v1/sermon-companion-plans/{$plan->id}/days")->assertForbidden();
        $this->actingAs($other)->postJson("/api/v1/sermon-companion-days/{$day->id}/complete")->assertForbidden();
        $this->assertNull($day->refresh()->completed_at);
    }

    private function docxPackage(): string
    {
        return $this->zipPackage($this->docxEntries());
    }

    /** @return array<string, string> */
    private function docxEntries(): array
    {
        return [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Faithful Word notes.</w:t></w:r></w:p></w:body></w:document>',
        ];
    }

    /** @param array<string, string> $entries */
    private function zipPackage(array $entries): string
    {
        $local = '';
        $central = '';

        foreach ($entries as $name => $contents) {
            $compressed = gzdeflate($contents);
            $crc = crc32($contents);
            $localOffset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($contents), strlen($name), 0).$name.$compressed;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 8, 0, 0, $crc, strlen($compressed), strlen($contents), strlen($name), 0, 0, 0, 0, 0, $localOffset).$name;
        }

        return $local.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);
    }
}
