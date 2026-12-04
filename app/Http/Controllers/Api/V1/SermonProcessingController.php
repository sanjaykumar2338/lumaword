<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\SermonResource;
use App\Models\Sermon;
use App\Services\SermonProcessingDispatcher;
use App\Services\YoutubeTranscriptDispatcher;
use App\TranscriptSource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SermonProcessingController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        Request $request,
        Sermon $sermon,
        SermonProcessingDispatcher $dispatcher,
        YoutubeTranscriptDispatcher $youtubeDispatcher,
    ): SermonResource {
        Gate::authorize('update', $sermon);
        if ($sermon->transcript_source === TranscriptSource::Provider
            && filled($sermon->transcript)
            && mb_strlen($sermon->transcript) < (int) config('sermons.limits.minimum_transcript_characters')) {
            throw ValidationException::withMessages([
                'sermon' => 'The retrieved YouTube caption is too short to create reliable notes. Paste a fuller transcript or upload authorized media.',
            ]);
        }

        $dispatched = $sermon->source_provider === 'youtube' && blank($sermon->transcript) && blank($sermon->media_path)
            ? $youtubeDispatcher->dispatch($sermon, $request->user())
            : $dispatcher->dispatch($sermon, $request->user());

        return (new SermonResource($sermon->refresh()->load('notes')))
            ->additional(['message' => $dispatched ? 'Sermon queued for processing.' : 'Sermon processing is already active.']);
    }
}
