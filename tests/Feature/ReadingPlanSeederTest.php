<?php

namespace Tests\Feature;

use App\Models\ReadingPlan;
use Database\Seeders\ReadingPlanSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Tests\TestCase;

class ReadingPlanSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_repeated_runs_keep_one_copy_of_each_plan_and_day(): void
    {
        $this->seed(ReadingPlanSeeder::class);
        $this->seed(ReadingPlanSeeder::class);

        $this->assertDatabaseCount('reading_plans', 5);
        $this->assertDatabaseCount('reading_plan_days', 596);
        $this->assertDatabaseHas('reading_plans', ['slug' => 'the-bible-in-thirty-days', 'is_published' => false]);
        $this->assertDatabaseHas('reading_plan_days', ['day_number' => 30, 'scripture_key' => 'john-20-24-31', 'scripture_reference' => 'John 20:24-31']);
    }

    public function test_missing_scripture_fails_with_the_catalog_key_before_writing_plans(): void
    {
        Config::set('scripture.passages.john-3-16-21', null);

        try {
            $this->seed(ReadingPlanSeeder::class);
            $this->fail('The seeder did not reject a missing Scripture catalog entry.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Scripture passage [john-3-16-21] is not defined in the catalog.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('reading_plans', 0);
        $this->assertDatabaseCount('reading_plan_days', 0);
    }

    public function test_bible_in_thirty_days_assigns_each_canon_chapter_once(): void
    {
        $this->seed(ReadingPlanSeeder::class);
        $plan = ReadingPlan::query()->where('slug', 'the-bible-in-thirty-days')->firstOrFail();
        $assignments = $plan->days()->get()->flatMap(fn ($day) => $day->chapter_assignments)->map(
            fn (array $chapter): string => $chapter['book_id'].':'.$chapter['chapter'],
        );

        $this->assertCount(1189, $assignments);
        $this->assertCount(1189, $assignments->unique());
    }

    public function test_six_month_and_one_year_plans_assign_the_complete_canon_once_with_balanced_days(): void
    {
        $this->seed(ReadingPlanSeeder::class);

        foreach ([
            'the-bible-in-six-months' => 180,
            'the-bible-in-one-year' => 365,
        ] as $slug => $duration) {
            $plan = ReadingPlan::query()->where('slug', $slug)->firstOrFail();
            $days = $plan->days()->get();
            $assignments = $days->flatMap(fn ($day) => $day->chapter_assignments);

            $this->assertTrue($plan->is_published);
            $this->assertSame($duration, $plan->duration_days);
            $this->assertCount($duration, $days);
            $this->assertCount(1189, $assignments);
            $this->assertCount(1189, $assignments->unique(fn (array $chapter): string => $chapter['book_id'].':'.$chapter['chapter']));
            $this->assertCount(66, $assignments->pluck('book_id')->unique());
            $this->assertLessThanOrEqual(1, $days->map(fn ($day): int => count($day->chapter_assignments))->max() - $days->map(fn ($day): int => count($day->chapter_assignments))->min());
            $this->assertSame(range(1, $duration), $days->pluck('day_number')->all());
        }
    }
}
