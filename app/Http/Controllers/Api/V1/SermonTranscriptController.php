<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSermonTranscriptRequest;
use App\Http\Resources\V1\SermonResource;
use App\Models\Sermon;
use App\SermonProcessingStatus;
use App\Services\SermonProcessingDispatcher;
use App\TranscriptSource;

class SermonTranscriptController extends Controller
{
    public function __invoke(
        StoreSermonTranscriptRequest $request,
        Sermon $sermon,
        SermonProcessingDispatcher $dispatcher,
    ): SermonResource {
        $isProviderCaption = $sermon->transcript_source === TranscriptSource::Provider;
        $sermon->notes()->delete();
        $sermon->conversations()->delete();
        $sermon->update([
            'transcript' => $request->validated('transcript'),
            'transcript_source' => $isProviderCaption ? TranscriptSource::Provider : TranscriptSource::Pasted,
            'transcript_language' => $request->validated('transcript_language'),
            'provider_caption_id' => $isProviderCaption ? $sermon->provider_caption_id : null,
            'provider_retrieved_at' => $isProviderCaption ? $sermon->provider_retrieved_at : null,
            'processing_status' => SermonProcessingStatus::TranscriptReady,
            'processing_error' => null,
            'processed_at' => null,
        ]);

        $shouldProcess = $request->boolean('process', true)
            && (! $isProviderCaption || config('services.youtube.caption_ai_processing_enabled'));

        if ($shouldProcess) {
            $dispatcher->dispatch($sermon, $request->user());
            $sermon->refresh();
        }

        return (new SermonResource($sermon->load('notes')))
            ->additional(['message' => $shouldProcess
                ? 'Transcript saved and queued for processing.'
                : ($isProviderCaption && ! config('services.youtube.caption_ai_processing_enabled')
                    ? 'Caption edits saved. AI processing remains paused pending policy review.'
                    : 'Transcript saved.')]);
    }
}
