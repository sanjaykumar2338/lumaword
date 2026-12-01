<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSermonCompanionMemoryPracticeRequest;
use App\Http\Resources\V1\SermonCompanionMemoryCardResource;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionMemoryCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SermonCompanionMemoryController extends Controller
{
    public function index(Request $request, SermonCompanion $sermonCompanion): AnonymousResourceCollection
    {
        abort_unless($sermonCompanion->user_id === $request->user()->id, 403);

        return SermonCompanionMemoryCardResource::collection($sermonCompanion->memoryCards()->with('practice')->get());
    }

    public function practice(StoreSermonCompanionMemoryPracticeRequest $request, SermonCompanionMemoryCard $memoryCard): JsonResponse
    {
        $submitted = $request->validated('answers');
        $expected = $memoryCard->correct_answers;
        $results = [];
        foreach ($expected as $index => $answer) {
            $normalize = fn (string $value): string => Str::of($value)->lower()->replaceMatches('/[^\pL\pN\s]/u', '')->squish()->toString();
            $results[] = $normalize($submitted[$index]) === $normalize($answer);
        }
        $correct = ! in_array(false, $results, true);
        $practice = DB::transaction(function () use ($memoryCard, $request, $correct) {
            $card = SermonCompanionMemoryCard::query()->lockForUpdate()->findOrFail($memoryCard->id);
            $practice = $card->practice()->firstOrCreate(['user_id' => $request->user()->id], ['completed' => false, 'attempts' => 0]);
            $practice->update(['completed' => $practice->completed || $correct, 'attempts' => $practice->attempts + 1, 'last_practiced_at' => now()]);

            return $practice;
        });

        return response()->json(['data' => ['correct' => $correct, 'blank_results' => $results, 'attempts' => $practice->attempts, 'completed' => $practice->completed]]);
    }
}
