<?php

namespace App\Jobs;

use App\Models\SermonCompanionAttachment;
use App\SermonCompanionAttachmentProcessor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;
use UnexpectedValueException;

class ProcessSermonCompanionAttachment implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    /**
     * Create a new job instance.
     */
    public function __construct(public readonly int $attachmentId)
    {
        //
    }

    public function uniqueId(): string
    {
        return (string) $this->attachmentId;
    }

    /**
     * Execute the job.
     */
    public function handle(SermonCompanionAttachmentProcessor $processor): void
    {
        $attachment = SermonCompanionAttachment::query()->findOrFail($this->attachmentId);
        $attachment->update(['status' => 'processing', 'processing_error' => null]);
        try {
            $result = $processor->process($attachment);
            $attachment->update([...$result, 'status' => 'awaiting_review', 'processed_at' => now()]);
            $attachment->companion()->update(['status' => 'awaiting_review']);
        } catch (UnexpectedValueException $exception) {
            $message = $attachment->kind === 'document'
                ? $exception->getMessage()
                : 'No speech was detected. Review the recording, then record again in a quieter place.';
            $this->markFailed($attachment, $message, $attachment->kind !== 'document');
        } catch (Throwable) {
            $this->markFailed($attachment, 'Attachment processing failed. Please retry.');
        }
    }

    private function markFailed(SermonCompanionAttachment $attachment, string $message, bool $isUnclear = false): void
    {
        $freshAttachment = $attachment->fresh();

        if ($freshAttachment === null) {
            return;
        }

        $freshAttachment->forceFill(['extracted_text' => null, 'status' => 'failed', 'is_unclear' => $isUnclear, 'processing_error' => $message])->saveQuietly();
        $freshAttachment->companion()->update(['status' => 'failed', 'processing_error' => $message]);
    }
}
