<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StartYoutubeConnectionRequest;
use App\Services\YoutubeApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MobileYoutubeConnectionController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(StartYoutubeConnectionRequest $request, YoutubeApiClient $youtube): JsonResponse
    {
        if (! $youtube->configured()) {
            return response()->json(['message' => 'YouTube connection is not configured.'], 503);
        }

        $request->user()->forceFill(['youtube_privacy_accepted_at' => now()])->save();
        $state = 'mobile_'.Str::random(64);
        Cache::put('youtube_oauth:'.hash('sha256', $state), $request->user()->id, now()->addMinutes(10));

        return response()->json(['authorization_url' => $youtube->authorizationUrl($state)]);
    }
}
