<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\SermonCompanionDevotionalDayResource;
use App\Http\Resources\V1\SermonCompanionDevotionalPlanResource;
use App\Jobs\GenerateSermonCompanionDevotional;
use App\Models\SermonCompanion;
use App\Models\SermonCompanionDevotionalDay;
use App\Models\SermonCompanionDevotionalPlan;
use App\Services\AiUsageService;
use App\Services\SermonCompanionScriptureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SermonCompanionDevotionalController extends Controller
{
    public function store(Request $request, SermonCompanion $sermonCompanion, SermonCompanionScriptureService $scriptures, AiUsageService $usage): JsonResponse
    {
        abort_unless($sermonCompanion->user_id === $request->user()->id, 403);
        $this->ensureGenerationReady($sermonCompanion);
        $days = $request->validate(['days_count' => ['required', 'in:5,7']])['days_count'];
        $plan = $sermonCompanion->devotionalPlans()->where('days_count', $days)->first();
        if ($plan?->status === 'completed') {
            return (new SermonCompanionDevotionalPlanResource($plan->load(['days', 'progress'])))->response();
        }
        $scriptures->forCompanion($sermonCompanion);
        try {
            $reservation = $usage->reserve($request->user(), 'sermon_companion', $request->header('Idempotency-Key') ?: 'companion:'.$sermonCompanion->id.':devotional:'.$days.':'.config('sermon_companion.ai.prompt_version'));
        } catch (HttpException $exception) {
            if ($plan !== null) {
                $plan->update(['status' => 'failed', 'processing_error' => $exception->getMessage()]);
            }

            throw $exception;
        }
        $plan ??= $sermonCompanion->devotionalPlans()->create(['user_id' => $request->user()->id, 'days_count' => $days, 'status' => 'queued']);
        $plan->update(['status' => 'queued', 'processing_error' => null]);
        GenerateSermonCompanionDevotional::dispatch($plan->id, $reservation->id);

        return (new SermonCompanionDevotionalPlanResource($plan->refresh()->load(['days', 'progress'])))->additional(['message' => "{$days}-day devotional generation queued."])->response()->setStatusCode(202);
    }

    public function days(Request $request, SermonCompanionDevotionalPlan $plan): SermonCompanionDevotionalDayResource|AnonymousResourceCollection
    {
        abort_unless($plan->user_id === $request->user()->id, 403);

        return SermonCompanionDevotionalDayResource::collection($plan->days()->orderBy('day_number')->get());
    }

    public function complete(Request $request, SermonCompanionDevotionalDay $day): SermonCompanionDevotionalDayResource
    {
        $plan = $day->plan;
        abort_unless($plan->user_id === $request->user()->id, 403);
        $day->update(['completed_at' => now()]);
        $completed = $plan->days()->whereNotNull('completed_at')->pluck('day_number')->sort()->values()->all();
        $progress = $plan->progress()->firstOrCreate(['user_id' => $request->user()->id], ['completed_days' => []]);
        $progress->update(['completed_days' => $completed, 'current_day' => min($plan->days_count, count($completed) + 1), 'completion_percentage' => (int) round(count($completed) / $plan->days_count * 100), 'last_activity_at' => now(), 'completed_at' => count($completed) === $plan->days_count ? now() : null]);

        return new SermonCompanionDevotionalDayResource($day->refresh());
    }

    private function ensureGenerationReady(SermonCompanion $sermonCompanion): void
    {
        if (! filled($sermonCompanion->confirmed_notes)) {
            throw ValidationException::withMessages([
                'confirmed_notes' => 'Save confirmed notes before generating companion content.',
            ]);
        }

        if (in_array($sermonCompanion->status, ['awaiting_review', 'extracting_notes'], true)
            || $sermonCompanion->attachments()->whereIn('status', ['queued', 'processing', 'awaiting_review'])->exists()) {
            throw ValidationException::withMessages([
                'attachments' => 'Review the extracted attachment text and save confirmed notes before generating companion content.',
            ]);
        }
    }
}
