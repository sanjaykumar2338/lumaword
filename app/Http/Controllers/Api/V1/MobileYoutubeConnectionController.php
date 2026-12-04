<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\YoutubeApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MobileYoutubeConnectionController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, YoutubeApiClient $youtube): JsonResponse
    {
        if (! $youtube->configured()) {
            return response()->json(['message' => 'YouTube connection is not configured.'], 503);
        }

        $state = 'mobile_'.Str::random(64);
        Cache::put('youtube_oauth:'.hash('sha256', $state), $request->user()->id, now()->addMinutes(10));

        return response()->json(['authorization_url' => $youtube->authorizationUrl($state)]);
    }
}
