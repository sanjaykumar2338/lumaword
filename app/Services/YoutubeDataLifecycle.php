<?php

namespace App\Services;

use App\Models\Sermon;
use App\Models\User;
use App\Models\YoutubeConnection;
use App\SermonProcessingStatus;
use App\TranscriptSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class YoutubeDataLifecycle
{
    public function forgetConnection(YoutubeConnection $connection): void
    {
        DB::transaction(function () use ($connection): void {
            $current = YoutubeConnection::query()->lockForUpdate()->find($connection->id);

            if ($current === null || $current->refresh_token !== $connection->refresh_token) {
                return;
            }

            $this->deleteUserCaptionStudies($current->user);
            $current->delete();
        });
    }

    public function forgetUserCaptionStudies(User $user): void
    {
        DB::transaction(fn () => $this->deleteUserCaptionStudies($user));
    }

    public function purgeExpiredCaptions(): int
    {
        $deleted = 0;

        Sermon::query()
            ->where('transcript_source', TranscriptSource::Provider->value)
            ->where(function (Builder $query): void {
                $query->whereNull('provider_retrieved_at')
                    ->orWhere('provider_retrieved_at', '<=', now()->subDays(29));
            })
            ->chunkById(100, function ($sermons) use (&$deleted): void {
                foreach ($sermons as $sermon) {
                    DB::transaction(fn () => $this->deleteProviderSermon($sermon));
                    $deleted++;
                }
            });

        return $deleted;
    }

    public function purgeUnapprovedAiDerivatives(): int
    {
        if (config('services.youtube.caption_ai_processing_enabled')) {
            return 0;
        }

        $cleaned = 0;
        Sermon::query()
            ->where('transcript_source', TranscriptSource::Provider->value)
            ->where(function (Builder $query): void {
                $query->whereHas('notes')->orWhereHas('conversations')->orWhereHas('devotionals');
            })
            ->chunkById(100, function ($sermons) use (&$cleaned): void {
                foreach ($sermons as $sermon) {
                    DB::transaction(function () use ($sermon): void {
                        $sermon->devotionals()->delete();
                        $sermon->conversations()->delete();
                        $sermon->notes()->delete();
                        $sermon->update([
                            'processing_status' => SermonProcessingStatus::TranscriptReady,
                            'processing_error' => 'AI processing of retrieved YouTube captions is paused pending policy review.',
                            'processed_at' => null,
                        ]);
                    });
                    $cleaned++;
                }
            });

        return $cleaned;
    }

    private function deleteProviderSermon(Sermon $sermon): void
    {
        $mediaPath = $sermon->media_path;
        $sermon->devotionals()->delete();
        $sermon->delete();

        if (is_string($mediaPath)) {
            Storage::disk('local')->delete($mediaPath);
        }
    }

    private function deleteUserCaptionStudies(User $user): void
    {
        $user->sermons()
            ->where('transcript_source', TranscriptSource::Provider->value)
            ->get()->each(fn (Sermon $sermon) => $this->deleteProviderSermon($sermon));
    }
}
