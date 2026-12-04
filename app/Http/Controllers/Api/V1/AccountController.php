<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DeleteAccountRequest;
use App\Services\YoutubeApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function destroy(DeleteAccountRequest $request, YoutubeApiClient $youtube): JsonResponse
    {
        $user = $request->user();
        if ($user->subscribed((string) config('billing.subscription_name'))) {
            throw ValidationException::withMessages([
                'subscription' => 'Cancel your active web subscription in Manage billing before deleting your account.',
            ]);
        }

        $connection = $user->youtubeConnection()->first();
        if ($connection !== null) {
            $youtube->revoke($connection);
        }

        $userId = $user->id;
        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->subscriptions()->delete();
            $user->delete();
        });

        Storage::disk('local')->deleteDirectory("sermons/{$userId}");
        Storage::disk('local')->deleteDirectory("sermon-companions/{$userId}");

        return response()->json(['message' => 'Account permanently deleted.']);
    }
}
