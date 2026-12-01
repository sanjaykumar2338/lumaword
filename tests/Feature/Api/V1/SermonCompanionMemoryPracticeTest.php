<?php

namespace Tests\Feature\Api\V1;

use App\Models\SermonCompanionMemoryCard;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SermonCompanionMemoryPracticeTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_answer_submission_requires_authentication_and_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $card = $this->card($owner);

        $this->postJson("/api/v1/sermon-companion-memory-cards/{$card->id}/answers", ['answers' => ['For', 'God']])->assertUnauthorized();
        $this->actingAs($other)->postJson("/api/v1/sermon-companion-memory-cards/{$card->id}/answers", ['answers' => ['For', 'God']])->assertForbidden();
        $this->assertDatabaseCount('sermon_companion_memory_practices', 0);
    }

    public function test_wrong_then_correct_answers_count_attempts_and_only_correct_answer_completes(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user);
        $url = "/api/v1/sermon-companion-memory-cards/{$card->id}/answers";

        $this->actingAs($user)->postJson($url, ['answers' => ['Other', 'God']])
            ->assertOk()->assertJsonPath('data.correct', false)->assertJsonPath('data.blank_results', [false, true])
            ->assertJsonPath('data.attempts', 1)->assertJsonPath('data.completed', false)
            ->assertJsonMissing(['correct_answers' => ['For', 'God']]);
        $this->assertDatabaseHas('sermon_companion_memory_practices', ['sermon_companion_memory_card_id' => $card->id, 'attempts' => 1, 'completed' => false]);

        $this->actingAs($user)->postJson($url, ['answers' => [' FOR! ', ' god. ']])
            ->assertOk()->assertJsonPath('data.correct', true)->assertJsonPath('data.blank_results', [true, true])
            ->assertJsonPath('data.attempts', 2)->assertJsonPath('data.completed', true);
        $this->assertDatabaseHas('sermon_companion_memory_practices', ['sermon_companion_memory_card_id' => $card->id, 'attempts' => 2, 'completed' => true]);

        $this->actingAs($user)->postJson($url, ['answers' => ['wrong', 'wrong']])
            ->assertOk()->assertJsonPath('data.attempts', 3)->assertJsonPath('data.completed', true);
    }

    public function test_missing_and_malformed_answers_cannot_complete_or_count_as_attempts(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user);
        $url = "/api/v1/sermon-companion-memory-cards/{$card->id}/answers";

        $this->actingAs($user)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('answers');
        $this->actingAs($user)->postJson($url, ['answers' => ['For']])->assertUnprocessable()->assertJsonValidationErrors('answers');
        $this->actingAs($user)->postJson($url, ['answers' => ['For', '']])->assertUnprocessable()->assertJsonValidationErrors('answers.1');
        $this->actingAs($user)->postJson($url, ['answers' => ['first' => 'For', 'second' => 'God']])->assertUnprocessable()->assertJsonValidationErrors('answers');
        $this->actingAs($user)->postJson($url, ['answers' => ['For', str_repeat('x', 101)]])->assertUnprocessable()->assertJsonValidationErrors('answers.1');
        $this->assertDatabaseCount('sermon_companion_memory_practices', 0);
    }

    public function test_card_listing_hides_answers_and_verse_until_completed(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user);
        $url = "/api/v1/sermon-companions/{$card->sermon_companion_id}/memory-cards";

        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.0.verse_text', null)
            ->assertJsonMissingPath('data.0.correct_answers');
        $this->actingAs($user)->postJson("/api/v1/sermon-companion-memory-cards/{$card->id}/answers", ['answers' => ['For', 'God']])->assertOk();
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonPath('data.0.verse_text', 'For God so loved the world.');
    }

    public function test_legacy_checkbox_cannot_mark_a_card_complete(): void
    {
        $user = User::factory()->create();
        $card = $this->card($user);

        $this->actingAs($user)->postJson("/api/v1/sermon-companion-memory-cards/{$card->id}/practice", ['completed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('answers');
        $this->assertDatabaseCount('sermon_companion_memory_practices', 0);
    }

    private function card(User $user): SermonCompanionMemoryCard
    {
        $companion = $user->sermonCompanions()->create(['title' => 'Love', 'status' => 'ready', 'scripture_references' => ['John 3:16']]);

        return $companion->memoryCards()->create(['reference' => 'John 3:16', 'translation' => 'WEB', 'verse_text' => 'For God so loved the world.', 'fill_in_blank' => ['text' => '____ ____ so loved the world.'], 'correct_answers' => ['For', 'God']]);
    }
}
