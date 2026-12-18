<?php

namespace Tests\Feature\Commands;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Cashier\Subscription;
use Tests\TestCase;

class SetAiUsageOverrideTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_command_requires_premium_when_requested_and_persists_override(): void
    {
        $user = User::factory()->create(['email' => 'rcmays10@gmail.com']);
        Subscription::query()->create([
            'user_id' => $user->id,
            'type' => 'premium',
            'stripe_id' => 'sub_test',
            'stripe_status' => 'active',
            'stripe_price' => 'price_test',
            'quantity' => 1,
        ]);

        $this->artisan('app:set-ai-usage-override', [
            'email' => $user->email,
            'dailyLimit' => 100,
            'monthlyLimit' => 3000,
            '--require-premium' => true,
            '--execute' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('ai_usage_overrides', ['user_id' => $user->id, 'daily_limit' => 100, 'monthly_limit' => 3000]);
    }

    public function test_command_does_not_persist_for_non_premium_user_when_required(): void
    {
        $user = User::factory()->create();

        $this->artisan('app:set-ai-usage-override', [
            'email' => $user->email,
            'dailyLimit' => 100,
            'monthlyLimit' => 3000,
            '--require-premium' => true,
            '--execute' => true,
        ])->assertFailed();

        $this->assertDatabaseMissing('ai_usage_overrides', ['user_id' => $user->id]);
    }
}
