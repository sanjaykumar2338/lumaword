<?php

namespace Tests\Feature;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanionAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RetrySermonCompanionAttachmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_retry_requires_explicit_execute_and_queues_only_failed_attachment(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        $attachment = $this->failedAttachment();

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id])->assertSuccessful();
        $this->assertSame('failed', $attachment->refresh()->status);
        Queue::assertNotPushed(ProcessSermonCompanionAttachment::class);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertSuccessful();
        $this->assertSame('queued', $attachment->refresh()->status);
        $this->assertNull($attachment->processing_error);
        $this->assertSame('extracting_notes', $attachment->companion->refresh()->status);
        Queue::assertPushed(ProcessSermonCompanionAttachment::class, fn (ProcessSermonCompanionAttachment $job): bool => $job->attachmentId === $attachment->id);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertFailed();
        Queue::assertPushed(ProcessSermonCompanionAttachment::class, 1);
    }

    public function test_retry_rejects_missing_private_file(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        $attachment = $this->failedAttachment();
        Storage::disk('local')->delete($attachment->path);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertFailed();

        $this->assertSame('failed', $attachment->refresh()->status);
        Queue::assertNotPushed(ProcessSermonCompanionAttachment::class);
    }

    public function test_retry_does_not_overwrite_existing_extracted_text(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        $attachment = $this->failedAttachment();
        $attachment->update(['extracted_text' => 'Already recovered.']);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertFailed();

        $this->assertSame('Already recovered.', $attachment->refresh()->extracted_text);
        Queue::assertNotPushed(ProcessSermonCompanionAttachment::class);
    }

    public function test_retry_queues_a_stale_processing_attachment_once(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class]);
        $attachment = $this->failedAttachment();
        SermonCompanionAttachment::query()->whereKey($attachment->id)->update(['status' => 'processing', 'processing_error' => null, 'updated_at' => now()->subMinutes(6)]);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertSuccessful();
        $this->assertSame('queued', $attachment->refresh()->status);
        Queue::assertPushed(ProcessSermonCompanionAttachment::class, 1);

        $this->artisan('app:retry-sermon-companion-attachment', ['attachmentId' => $attachment->id, '--execute' => true])->assertFailed();
        Queue::assertPushed(ProcessSermonCompanionAttachment::class, 1);
    }

    private function failedAttachment(): SermonCompanionAttachment
    {
        Storage::fake('local');
        Storage::disk('local')->put('failed.png', 'private image');
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Failed notes', 'status' => 'failed', 'processing_error' => 'Attachment processing failed. Please retry.']);

        return $companion->attachments()->create(['kind' => 'image', 'path' => 'failed.png', 'original_name' => 'failed.png', 'mime_type' => 'image/png', 'size_bytes' => 13, 'status' => 'failed', 'processing_error' => 'Attachment processing failed. Please retry.']);
    }
}
