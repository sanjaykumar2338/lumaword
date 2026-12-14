<?php

namespace App;

use App\Models\Sermon;
use App\Models\SermonConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SermonDeletionService
{
    public function delete(Sermon $sermon): void
    {
        DB::transaction(function () use ($sermon): void {
            $mediaPath = $sermon->media_path;

            if (is_string($mediaPath) && $mediaPath !== '' && Storage::disk('local')->exists($mediaPath)
                && ! Storage::disk('local')->delete($mediaPath)) {
                throw new RuntimeException('The private sermon media file could not be deleted.');
            }

            $sermon->notes()->delete();
            $sermon->conversations()->each(function (SermonConversation $conversation): void {
                $conversation->messages()->delete();
                $conversation->delete();
            });
            $sermon->devotionals()->delete();
            $sermon->delete();
        });
    }
}
