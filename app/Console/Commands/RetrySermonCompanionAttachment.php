<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanionAttachment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('app:retry-sermon-companion-attachment {attachmentId : Attachment ID} {--execute : Queue the retry after inspection}')]
#[Description('Inspect and selectively retry a failed or stale Sermon Companion attachment')]
class RetrySermonCompanionAttachment extends Command
{
    public function handle(): int
    {
        $attachment = SermonCompanionAttachment::query()->find($this->argument('attachmentId'));
        $isStale = $attachment?->status === 'processing' && $attachment->updated_at?->lte(now()->subMinutes(5));

        if ($attachment === null || (! in_array($attachment->status, ['failed', 'processing'], true) || ($attachment->status === 'processing' && ! $isStale)) || $attachment->extracted_text !== null) {
            $this->components->error('Only an existing failed or stale processing attachment without extracted text can be retried.');

            return self::FAILURE;
        }

        if (! Storage::disk('local')->exists($attachment->path)) {
            $this->components->error('The private attachment file is missing.');

            return self::FAILURE;
        }

        if (! $this->option('execute')) {
            $this->components->info("Attachment {$attachment->id} ({$attachment->kind}) is eligible. Re-run with --execute to queue it.");

            return self::SUCCESS;
        }

        $query = SermonCompanionAttachment::query()->whereKey($attachment->id)->whereNull('extracted_text')->where(function ($query) use ($isStale): void {
            $query->where('status', 'failed');

            if ($isStale) {
                $query->orWhere(function ($query): void {
                    $query->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(5));
                });
            }
        });
        $updated = $query->update(['status' => 'queued', 'processing_error' => null]);
        if ($updated !== 1) {
            $this->components->error('The attachment changed before it could be queued.');

            return self::FAILURE;
        }

        $attachment->companion()->update(['status' => 'extracting_notes', 'processing_error' => null]);
        ProcessSermonCompanionAttachment::dispatch($attachment->id);
        $this->components->info("Queued attachment {$attachment->id} for extraction.");

        return self::SUCCESS;
    }
}
