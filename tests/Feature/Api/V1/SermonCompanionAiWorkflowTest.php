<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\GenerateSermonCompanionDevotional;
use App\Jobs\GenerateSermonCompanionRecap;
use App\Jobs\ProcessSermonCompanionAttachment;
use App\Models\AiUsageOverride;
use App\Models\AiUsageReservation;
use App\Models\User;
use App\SermonCompanionAttachmentProcessor;
use App\Services\SermonCompanionScriptureService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SermonCompanionAiWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_note_only_companion_uses_verified_local_scripture_suggestions(): void
    {
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create([
            'title' => 'Shepherding hope',
            'status' => 'ready',
            'confirmed_notes' => 'The Lord is my shepherd. He leads me beside still waters.',
        ]);

        $scriptures = app(SermonCompanionScriptureService::class)->forCompanion($companion);

        $this->assertNotEmpty($scriptures);
        $this->assertSame('WEB', $scriptures[0]['translation']);
        $this->assertStringContainsString('Psalms 23:', $scriptures[0]['reference']);
        $this->assertNotEmpty($scriptures[0]['text']);
    }

    public function test_recap_queues_and_persists_openai_recap_and_verified_memory_card(): void
    {
        config(['services.openai.key' => 'test-key']);
        Queue::fake([GenerateSermonCompanionRecap::class]);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Grace', 'status' => 'ready', 'confirmed_notes' => 'Grace changes how we live.', 'scripture_references' => ['John 3:16']]);
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap", [], ['Idempotency-Key' => 'recap-1'])->assertStatus(202)->assertJsonPath('data.status', 'generating_recap');
        $reservation = AiUsageReservation::query()->sole();
        Queue::assertPushed(GenerateSermonCompanionRecap::class);
        Http::fakeSequence()->push($this->openAiResponse(['main_idea' => 'Grace is received and lived out.', 'summary' => 'A concise recap.', 'supporting_points' => ['Grace changes our response.'], 'key_takeaways' => ['Receive grace.'], 'applications' => ['Practice grace.'], 'reflection_questions' => ['Where can I show grace?']]))->push($this->openAiResponse(['cards' => [['reference' => 'John 3:16', 'blank_words' => ['God', 'For']]]]));
        (new GenerateSermonCompanionRecap($companion->id, $reservation->id))->handle(app('App\Services\OpenAiSermonCompanionGenerator'), app('App\Services\SermonCompanionScriptureService'), app('App\Services\AiUsageService'));
        $this->assertSame('completed', $companion->refresh()->status);
        $this->assertSame('Grace is received and lived out.', $companion->recap['main_idea']);
        $this->assertDatabaseHas('sermon_companion_memory_cards', ['sermon_companion_id' => $companion->id, 'reference' => 'John 3:16']);
        $this->assertSame(['For', 'God'], $companion->memoryCards()->sole()->correct_answers);
        $this->assertSame('completed', $reservation->refresh()->status);
    }

    public function test_recap_requires_reviewing_extracted_attachment_text(): void
    {
        Queue::fake([GenerateSermonCompanionRecap::class]);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Document notes', 'status' => 'awaiting_review', 'confirmed_notes' => 'Pending review.']);
        $companion->attachments()->create(['kind' => 'document', 'path' => 'notes.txt', 'original_name' => 'notes.txt', 'mime_type' => 'text/plain', 'size_bytes' => 20, 'status' => 'awaiting_review', 'extracted_text' => 'The Lord is my shepherd.']);

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap")
            ->assertUnprocessable()
            ->assertJsonPath('errors.attachments.0', 'Review the extracted attachment text and save confirmed notes before generating companion content.');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_usage_reservations', 0);
    }

    public function test_generation_requires_confirmed_notes_even_when_companion_is_ready(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Unreviewed notes', 'status' => 'ready', 'personal_notes' => 'Private draft notes.']);

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmed_notes');
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/devotional-plans", ['days_count' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmed_notes');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_usage_reservations', 0);
        $this->assertDatabaseCount('sermon_companion_devotional_plans', 0);
    }

    public function test_companion_recap_and_devotional_use_the_users_monthly_override(): void
    {
        Queue::fake([GenerateSermonCompanionRecap::class, GenerateSermonCompanionDevotional::class]);
        $user = User::factory()->create();
        AiUsageOverride::query()->create(['user_id' => $user->id, 'daily_limit' => 100, 'monthly_limit' => 0]);
        $companion = $user->sermonCompanions()->create([
            'title' => 'Allowance test',
            'status' => 'ready',
            'confirmed_notes' => 'Grace changes how we live.',
            'scripture_references' => ['John 3:16'],
        ]);

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap")
            ->assertTooManyRequests();
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/devotional-plans", ['days_count' => 5])
            ->assertTooManyRequests();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_usage_reservations', 0);
    }

    public function test_pdf_review_flow_allows_recap_and_devotional_generation_after_mobile_confirmation(): void
    {
        Queue::fake([ProcessSermonCompanionAttachment::class, GenerateSermonCompanionRecap::class, GenerateSermonCompanionDevotional::class]);
        Storage::fake('local');
        $user = User::factory()->create();

        $companion = $user->sermonCompanions()->create(['title' => 'PDF notes', 'status' => 'awaiting_review']);
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Length 45 >>\nstream\nBT /F1 12 Tf (Faithful PDF notes.) Tj ET\nendstream\nendobj\n%%EOF";
        $upload = $this->actingAs($user)->post("/api/v1/sermon-companions/{$companion->id}/attachments", [
            'kind' => 'document',
            'file' => UploadedFile::fake()->createWithContent('notes.pdf', $pdf),
        ], ['Accept' => 'application/json']);

        $upload->assertOk();
        $attachment = $companion->attachments()->sole();
        (new ProcessSermonCompanionAttachment($attachment->id))->handle(app(SermonCompanionAttachmentProcessor::class));
        $this->assertSame('awaiting_review', $attachment->refresh()->status);
        $this->assertSame('Faithful PDF notes.', $attachment->extracted_text);

        $this->actingAs($user)->patchJson("/api/v1/sermon-companions/{$companion->id}", [
            'confirmed_notes' => 'Faithful PDF notes.',
            'scripture_references' => ['John 3:16'],
        ])->assertOk()->assertJsonPath('data.status', 'ready');

        $this->assertSame('reviewed', $attachment->refresh()->status);

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap", [], ['Idempotency-Key' => 'pdf-recap'])->assertAccepted();
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/devotional-plans", ['days_count' => 5], ['Idempotency-Key' => 'pdf-devotional'])->assertAccepted();

        Queue::assertPushed(GenerateSermonCompanionRecap::class);
        Queue::assertPushed(GenerateSermonCompanionDevotional::class);
    }

    public function test_mobile_confirmation_does_not_bypass_pending_attachment_processing(): void
    {
        Queue::fake([GenerateSermonCompanionRecap::class]);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Pending notes', 'status' => 'extracting_notes']);
        $companion->attachments()->create([
            'kind' => 'document',
            'path' => 'notes.pdf',
            'original_name' => 'notes.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 20,
            'status' => 'queued',
        ]);

        $this->actingAs($user)->patchJson("/api/v1/sermon-companions/{$companion->id}", [
            'confirmed_notes' => 'Notes entered before extraction finished.',
        ])->assertOk()->assertJsonPath('data.status', 'ready');

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/recap")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attachments');
        Queue::assertNothingPushed();
    }

    public function test_devotional_job_generates_exactly_five_days_with_verified_bible_text(): void
    {
        config(['services.openai.key' => 'test-key']);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Hope', 'status' => 'ready', 'confirmed_notes' => 'Hope in Christ.', 'scripture_references' => ['John 3:16']]);
        $plan = $companion->devotionalPlans()->create(['user_id' => $user->id, 'days_count' => 5, 'status' => 'queued']);
        $reservation = AiUsageReservation::factory()->for($user)->create(['feature' => 'sermon_companion', 'idempotency_key' => 'devotional-5']);
        $days = array_map(fn (int $day): array => ['title' => "Day {$day}", 'theme' => 'Hope', 'reflection' => 'A grounded reflection on hope.', 'reflection_question' => 'How will you practice hope?', 'practical_application' => 'Encourage someone today.', 'prayer' => 'God, strengthen my hope.'], range(1, 5));
        Http::fake(['https://api.openai.com/v1/responses' => Http::response($this->openAiResponse(['days' => $days]))]);
        (new GenerateSermonCompanionDevotional($plan->id, $reservation->id))->handle(app('App\Services\OpenAiSermonCompanionGenerator'), app('App\Services\SermonCompanionScriptureService'), app('App\Services\AiUsageService'));
        $expectedText = app('App\Services\SermonCompanionScriptureService')->forCompanion($companion)[0]['text'];
        $this->assertSame('completed', $plan->refresh()->status);
        $this->assertCount(5, $plan->days);
        foreach ($plan->days as $index => $day) {
            $this->assertSame($index + 1, $day->day_number);
            $this->assertSame('John 3:16', $day->scripture_reference);
            $this->assertSame($expectedText, $day->scripture_text);
            $this->assertNotEmpty($day->reflection);
            $this->assertNotEmpty($day->reflection_question);
            $this->assertNotEmpty($day->practical_application);
            $this->assertNotEmpty($day->prayer);
            $this->actingAs($user)->postJson("/api/v1/sermon-companion-days/{$day->id}/complete")->assertOk();
        }
        $this->assertSame(range(1, 5), $plan->progress->refresh()->completed_days);
        $this->assertSame(100, $plan->progress->completion_percentage);
        $this->assertSame('completed', $reservation->refresh()->status);
    }

    public function test_devotional_job_generates_exactly_seven_days(): void
    {
        config(['services.openai.key' => 'test-key']);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Trust', 'status' => 'ready', 'scripture_references' => ['John 3:16']]);
        $plan = $companion->devotionalPlans()->create(['user_id' => $user->id, 'days_count' => 7, 'status' => 'queued']);
        $reservation = AiUsageReservation::factory()->for($user)->create(['feature' => 'sermon_companion', 'idempotency_key' => 'devotional-7']);
        $days = array_map(fn (int $day): array => ['title' => "Day {$day}", 'theme' => 'Trust', 'reflection' => 'A grounded reflection on trust.', 'reflection_question' => 'Where can you practice trust?', 'practical_application' => 'Take one faithful step.', 'prayer' => 'God, strengthen my trust.'], range(1, 7));
        Http::fake(['https://api.openai.com/v1/responses' => Http::response($this->openAiResponse(['days' => $days]))]);
        (new GenerateSermonCompanionDevotional($plan->id, $reservation->id))->handle(app('App\Services\OpenAiSermonCompanionGenerator'), app('App\Services\SermonCompanionScriptureService'), app('App\Services\AiUsageService'));
        $this->assertCount(7, $plan->refresh()->days);
        $expectedText = app('App\Services\SermonCompanionScriptureService')->forCompanion($companion)[0]['text'];
        foreach ($plan->days as $index => $day) {
            $this->assertSame($index + 1, $day->day_number);
            $this->assertSame('John 3:16', $day->scripture_reference);
            $this->assertSame($expectedText, $day->scripture_text);
            $this->assertNotEmpty($day->reflection);
            $this->assertNotEmpty($day->reflection_question);
            $this->assertNotEmpty($day->practical_application);
            $this->assertNotEmpty($day->prayer);
            $this->actingAs($user)->postJson("/api/v1/sermon-companion-days/{$day->id}/complete")->assertOk();
        }
        $this->assertSame(range(1, 7), $plan->progress->refresh()->completed_days);
        $this->assertSame(100, $plan->progress->completion_percentage);
    }

    public function test_invalid_scripture_reference_is_rejected_before_ai_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Invalid', 'status' => 'ready', 'confirmed_notes' => 'A note with an invalid reference.', 'scripture_references' => ['NotABook 99:99']]);
        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/devotional-plans", ['days_count' => 7])->assertUnprocessable()->assertJsonValidationErrors('scripture_references');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('sermon_companion_devotional_plans', 0);
    }

    public function test_devotional_usage_limit_does_not_leave_a_queued_plan(): void
    {
        config(['ai_usage.limits.free.sermon_companion' => 0]);
        Queue::fake([GenerateSermonCompanionDevotional::class]);
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Limited', 'status' => 'ready', 'confirmed_notes' => 'Grace changes how we live.', 'scripture_references' => ['John 3:16']]);
        $plan = $companion->devotionalPlans()->create(['user_id' => $user->id, 'days_count' => 5, 'status' => 'queued']);

        $this->actingAs($user)->postJson("/api/v1/sermon-companions/{$companion->id}/devotional-plans", ['days_count' => 5])
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'You have reached this month’s AI allowance. Upgrade to Premium or try again after your allowance resets.');

        $this->assertSame('failed', $plan->refresh()->status);
        $this->assertStringContainsString('AI allowance', (string) $plan->processing_error);
        Queue::assertNothingPushed();
    }

    public function test_recap_rejects_note_without_verifiable_scripture_before_reserving_ai(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Unverifiable', 'status' => 'ready', 'confirmed_notes' => 'A completely ordinary note without a biblical theme.', 'scripture_references' => ['NotABook 99:99']]);

        $this->actingAs($user)
            ->postJson("/api/v1/sermon-companions/{$companion->id}/recap")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scripture_references');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('ai_usage_reservations', 0);
    }

    public function test_recap_validation_failure_marks_job_failed_and_releases_reservation(): void
    {
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Unverifiable', 'status' => 'ready', 'scripture_references' => ['NotABook 99:99']]);
        $reservation = AiUsageReservation::factory()->for($user)->create(['feature' => 'sermon_companion', 'idempotency_key' => 'recap-invalid']);

        (new GenerateSermonCompanionRecap($companion->id, $reservation->id))->handle(app('App\Services\OpenAiSermonCompanionGenerator'), app(SermonCompanionScriptureService::class), app('App\Services\AiUsageService'));

        $this->assertSame('failed', $companion->refresh()->status);
        $this->assertStringContainsString('No supplied Scripture references could be verified', (string) $companion->processing_error);
        $this->assertSame('released', $reservation->refresh()->status);
    }

    public function test_devotional_validation_failure_marks_plan_failed_and_releases_reservation(): void
    {
        $user = User::factory()->create();
        $companion = $user->sermonCompanions()->create(['title' => 'Unverifiable', 'status' => 'ready', 'scripture_references' => ['NotABook 99:99']]);
        $plan = $companion->devotionalPlans()->create(['user_id' => $user->id, 'days_count' => 5, 'status' => 'queued']);
        $reservation = AiUsageReservation::factory()->for($user)->create(['feature' => 'sermon_companion', 'idempotency_key' => 'devotional-invalid']);

        (new GenerateSermonCompanionDevotional($plan->id, $reservation->id))->handle(app('App\Services\OpenAiSermonCompanionGenerator'), app(SermonCompanionScriptureService::class), app('App\Services\AiUsageService'));

        $this->assertSame('failed', $plan->refresh()->status);
        $this->assertStringContainsString('No supplied Scripture references could be verified', (string) $plan->processing_error);
        $this->assertSame('released', $reservation->refresh()->status);
    }

    /** @param array<string, mixed> $content */
    private function openAiResponse(array $content): array
    {
        return ['id' => 'resp-companion', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($content, JSON_THROW_ON_ERROR)]]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 20]];
    }
}
