<?php

namespace Tests\Feature\Api\V1;

use App\Contracts\DevotionalGenerator;
use App\Models\Sermon;
use App\Models\SermonNote;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SermonDevotionalControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_another_user_cannot_generate_a_sermon_devotional(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $sermon = Sermon::factory()->for($owner)->completed()->create();

        $this->actingAs($otherUser)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertForbidden();
    }

    public function test_completed_owned_sermon_creates_a_grounded_devotional(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        SermonNote::factory()->for($sermon)->create(['scripture_references' => ['Nehemiah 1:1-3']]);
        $generator = $this->mock(DevotionalGenerator::class);
        $generator->shouldReceive('generate')->once()->withArgs(fn (array $scripture, ?Sermon $source): bool => $source?->is($sermon)
            && $scripture['reference'] === 'Nehemiah 1:1-3')->andReturn([
                'title' => 'A Faithful Prayer',
                'reflection' => 'Reflect on prayerful faithfulness in a difficult season.',
                'application' => 'Set aside ten minutes to pray for your community.',
                'prayer' => 'Lord, teach us to seek you faithfully. Amen.',
                'provider' => 'test',
                'model' => 'test-model',
                'prompt_version' => 'test',
            ]);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertCreated()
            ->assertJsonPath('data.sermon_id', $sermon->id)
            ->assertJsonPath('data.scripture_reference', 'Nehemiah 1:1-3');

        $this->assertDatabaseHas('devotionals', ['user_id' => $user->id, 'sermon_id' => $sermon->id]);
    }

    public function test_repeated_sermon_devotional_request_reuses_history_without_another_generation(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
        SermonNote::factory()->for($sermon)->create(['scripture_references' => ['John 3:16']]);
        $user->devotionals()->create([
            'sermon_id' => $sermon->id, 'source_type' => 'sermon', 'title' => 'Existing',
            'scripture_key' => 'bible:WEB:JHN:3:16:16', 'scripture_reference' => 'John 3:16',
            'translation' => 'WEB', 'scripture_text' => 'For God so loved the world.',
            'reflection' => 'Existing reflection.', 'application' => 'Existing application.',
            'prayer' => 'Existing prayer.', 'ai_provider' => 'test', 'ai_model' => 'test',
            'prompt_version' => 'test', 'generated_at' => now(),
        ]);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertOk()->assertJsonPath('meta.reused', true);
        $this->assertDatabaseCount('devotionals', 1);
    }

    public function test_existing_sermon_devotional_is_reused_after_daily_generation_throttle_is_exhausted(): void
    {
        config(['devotionals.daily_generation_per_user' => 1]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        SermonNote::factory()->for($sermon)->create(['scripture_references' => ['John 3:16']]);
        $this->mock(DevotionalGenerator::class)->shouldReceive('generate')->never();
        $user->devotionals()->create([
            'sermon_id' => $sermon->id, 'source_type' => 'sermon', 'title' => 'Existing',
            'scripture_key' => 'bible:WEB:JHN:3:16:16', 'scripture_reference' => 'John 3:16',
            'translation' => 'WEB', 'scripture_text' => 'For God so loved the world.',
            'reflection' => 'Existing reflection.', 'application' => 'Existing application.',
            'prayer' => 'Existing prayer.', 'ai_provider' => 'test', 'ai_model' => 'test',
            'prompt_version' => 'test', 'generated_at' => now(),
        ]);
        RateLimiter::hit(md5('devotional-generation'.$user->id), 86400);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertOk()->assertJsonPath('meta.reused', true);
        $this->assertDatabaseCount('devotionals', 1);
        RateLimiter::clear(md5('devotional-generation'.$user->id));
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
    }

    public function test_sermon_devotional_burst_limit_returns_retry_information(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
        SermonNote::factory()->for($sermon)->create(['scripture_references' => ['John 3:16']]);
        $user->devotionals()->create([
            'sermon_id' => $sermon->id, 'source_type' => 'sermon', 'title' => 'Existing',
            'scripture_key' => 'bible:WEB:JHN:3:16:16', 'scripture_reference' => 'John 3:16',
            'translation' => 'WEB', 'scripture_text' => 'For God so loved the world.',
            'reflection' => 'Existing reflection.', 'application' => 'Existing application.',
            'prayer' => 'Existing prayer.', 'ai_provider' => 'test', 'ai_model' => 'test',
            'prompt_version' => 'test', 'generated_at' => now(),
        ]);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")->assertOk();
        }

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertTooManyRequests()->assertJsonPath('message', 'Too many sermon devotional requests. Please retry when the request limit resets.')
            ->assertJsonStructure(['retry_after'])->assertHeader('Retry-After');
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
    }

    public function test_new_sermon_devotional_still_obeys_daily_generation_limit(): void
    {
        config(['devotionals.daily_generation_per_user' => 1]);
        $user = User::factory()->create();
        $sermon = Sermon::factory()->for($user)->completed()->create();
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
        RateLimiter::hit(md5('devotional-generation'.$user->id), 86400);

        $this->actingAs($user)->postJson("/api/v1/sermons/{$sermon->id}/devotional")
            ->assertTooManyRequests()->assertJsonPath('message', 'Your daily devotional generation limit has been reached. Please retry after it resets.')
            ->assertJsonStructure(['retry_after'])->assertHeader('Retry-After');
        $this->assertDatabaseCount('devotionals', 0);
        RateLimiter::clear(md5('devotional-generation'.$user->id));
        RateLimiter::clear(md5('sermon-devotional'.$user->id));
    }
}
