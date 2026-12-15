<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSermonCompanionRequest;
use App\Http\Requests\Api\V1\UpdateSermonCompanionRequest;
use App\Http\Resources\V1\SermonCompanionResource;
use App\Jobs\GenerateSermonCompanionRecap;
use App\Models\SermonCompanion;
use App\Services\AiUsageService;
use App\Services\SermonCompanionScriptureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class SermonCompanionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return SermonCompanionResource::collection($request->user()->sermonCompanions()->with('attachments')->latest()->paginate(12));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreSermonCompanionRequest $request): JsonResponse
    {
        $companion = $request->user()->sermonCompanions()->create($request->validated() + ['status' => 'awaiting_review']);

        return (new SermonCompanionResource($companion))->response()->setStatusCode(201);
    }

    /**
     * Display the specified resource.
     */
    public function show(SermonCompanion $sermonCompanion): SermonCompanionResource
    {
        abort_unless($sermonCompanion->user_id === request()->user()->id, 403);

        return new SermonCompanionResource($sermonCompanion->load(['attachments', 'devotionalPlans.progress']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateSermonCompanionRequest $request, SermonCompanion $sermonCompanion): SermonCompanionResource
    {
        $validated = $request->validated();
        $hasConfirmedNotes = filled($validated['confirmed_notes'] ?? null);

        $sermonCompanion->update($validated + ($hasConfirmedNotes ? ['reviewed_at' => now(), 'status' => 'ready'] : []));

        if ($hasConfirmedNotes) {
            $sermonCompanion->attachments()->where('status', 'awaiting_review')->update(['status' => 'reviewed']);
        }

        return new SermonCompanionResource($sermonCompanion->refresh()->load('attachments'));
    }

    public function recap(Request $request, SermonCompanion $sermonCompanion, SermonCompanionScriptureService $scriptures, AiUsageService $usage): JsonResponse
    {
        abort_unless($sermonCompanion->user_id === $request->user()->id, 403);
        $this->ensureGenerationReady($sermonCompanion);
        if ($sermonCompanion->status === 'generating_recap') {
            return (new SermonCompanionResource($sermonCompanion))->response()->setStatusCode(202);
        }
        $scriptures->forCompanion($sermonCompanion);
        $idempotencyKey = $request->header('Idempotency-Key') ?: 'companion:'.$sermonCompanion->id.':'.config('sermon_companion.ai.prompt_version');
        $reservation = $usage->reserve($request->user(), 'sermon_companion', $idempotencyKey);
        $sermonCompanion->update(['status' => 'generating_recap', 'processing_error' => null]);
        GenerateSermonCompanionRecap::dispatch($sermonCompanion->id, $reservation->id);

        return (new SermonCompanionResource($sermonCompanion->refresh()))->additional(['message' => 'Sunday in One Page recap queued for generation.'])->response()->setStatusCode(202);
    }

    private function ensureAttachmentReviewComplete(SermonCompanion $sermonCompanion): void
    {
        if (in_array($sermonCompanion->status, ['awaiting_review', 'extracting_notes'], true)
            || $sermonCompanion->attachments()->whereIn('status', ['queued', 'processing', 'awaiting_review'])->exists()) {
            throw ValidationException::withMessages([
                'attachments' => 'Review the extracted attachment text and save confirmed notes before generating companion content.',
            ]);
        }
    }

    private function ensureGenerationReady(SermonCompanion $sermonCompanion): void
    {
        if (! filled($sermonCompanion->confirmed_notes)) {
            throw ValidationException::withMessages([
                'confirmed_notes' => 'Save confirmed notes before generating companion content.',
            ]);
        }

        $this->ensureAttachmentReviewComplete($sermonCompanion);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(SermonCompanion $sermonCompanion): JsonResponse
    {
        abort_unless($sermonCompanion->user_id === request()->user()->id, 403);
        $sermonCompanion->delete();

        return response()->json(status: 204);
    }
}
