<?php

namespace App\Console\Commands;

use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\SermonCompanionAttachment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('app:retry-sermon-companion-attachment {attachmentId : Failed attachment ID} {--execute : Queue the retry after inspection}')]
#[Description('Inspect and selectively retry a failed Sermon Companion attachment')]
class RetrySermonCompanionAttachment extends Command
{
    public function handle(): int
    {
        $attachment = SermonCompanionAttachment::query()->find($this->argument('attachmentId'));
        if ($attachment === null || $attachment->status !== 'failed' || $attachment->extracted_text !== null) {
            $this->components->error('Only an existing failed attachment without extracted text can be retried.');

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

        $updated = SermonCompanionAttachment::query()->whereKey($attachment->id)->where('status', 'failed')->whereNull('extracted_text')->update(['status' => 'queued', 'processing_error' => null]);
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
