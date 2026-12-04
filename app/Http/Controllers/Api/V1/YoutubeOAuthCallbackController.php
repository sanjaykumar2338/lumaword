<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\YoutubeAuthorizationException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\YoutubeApiClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class YoutubeOAuthCallbackController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, YoutubeApiClient $youtube): RedirectResponse
    {
        $state = $request->string('state')->toString();
        $mobile = str_starts_with($state, 'mobile_');

        if ($mobile) {
            $userId = Cache::pull('youtube_oauth:'.hash('sha256', $state));
            $user = is_numeric($userId) ? User::find($userId) : null;
            $validState = $user !== null;
        } else {
            $expectedState = $request->session()->pull('youtube_oauth_state');
            $user = $request->user('web');
            $validState = $user !== null && is_string($expectedState) && $state !== '' && hash_equals($expectedState, $state);
        }

        if ($request->filled('error') || ! $validState) {
            return $this->resultRedirect($mobile, false);
        }

        $code = $request->string('code')->toString();

        if ($code === '') {
            return $this->resultRedirect($mobile, false);
        }

        try {
            $tokens = $youtube->exchangeCode($code);
            $channel = $youtube->channel($tokens['access_token']);
            $existingConnection = $user->youtubeConnection()->first();
            $refreshToken = $tokens['refresh_token'] ?: ($existingConnection?->channel_id === $channel['id'] ? $existingConnection->refresh_token : null);

            if (blank($refreshToken) || ! in_array(YoutubeApiClient::SCOPE, preg_split('/\s+/', trim($tokens['scope'])) ?: [], true)) {
                throw new YoutubeAuthorizationException('YouTube did not grant the required offline caption access.');
            }

            $user->youtubeConnection()->updateOrCreate([], [
                'channel_id' => $channel['id'],
                'channel_title' => $channel['title'],
                'access_token' => $tokens['access_token'],
                'refresh_token' => $refreshToken,
                'token_expires_at' => now()->addSeconds($tokens['expires_in']),
                'scopes' => preg_split('/\s+/', trim($tokens['scope'])),
            ]);
        } catch (Throwable) {
            return $this->resultRedirect($mobile, false);
        }

        return $this->resultRedirect($mobile, true);
    }

    private function resultRedirect(bool $mobile, bool $connected): RedirectResponse
    {
        if ($mobile) {
            return redirect()->away('luma://youtube-connection?result='.($connected ? 'connected' : 'connection_failed'));
        }

        return redirect('/sermons/new?youtube='.($connected ? 'connected' : 'connection_failed'));
    }
}
