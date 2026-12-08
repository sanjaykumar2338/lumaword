<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StartYoutubeConnectionRequest;
use App\Services\YoutubeApiClient;
use App\Services\YoutubeDataLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class YoutubeConnectionController extends Controller
{
    public function show(Request $request, YoutubeApiClient $youtube): JsonResponse
    {
        $connection = $request->user()->youtubeConnection()->first();

        return response()->json([
            'configured' => $youtube->configured(),
            'caption_ai_processing_enabled' => (bool) config('services.youtube.caption_ai_processing_enabled'),
            'connected' => $connection !== null,
            'channel' => $connection ? [
                'id' => $connection->channel_id,
                'title' => $connection->channel_title,
            ] : null,
        ]);
    }

    public function store(StartYoutubeConnectionRequest $request, YoutubeApiClient $youtube): JsonResponse
    {
        if (! $youtube->configured()) {
            return response()->json([
                'message' => 'YouTube connection is not configured for this Luma installation.',
            ], 503);
        }

        $request->user()->forceFill(['youtube_privacy_accepted_at' => now()])->save();
        $state = Str::random(64);
        $request->session()->put('youtube_oauth_state', $state);

        return response()->json(['authorization_url' => $youtube->authorizationUrl($state)]);
    }

    public function destroy(Request $request, YoutubeApiClient $youtube, YoutubeDataLifecycle $lifecycle): JsonResponse
    {
        $user = $request->user();
        $connection = $user->youtubeConnection()->first();

        if ($connection !== null) {
            $youtube->revoke($connection);
        }

        if ($connection !== null) {
            $lifecycle->forgetConnection($connection);
        } else {
            $lifecycle->forgetUserCaptionStudies($user);
        }

        return response()->json(['message' => 'YouTube channel disconnected and retrieved caption studies deleted.']);
    }
}
