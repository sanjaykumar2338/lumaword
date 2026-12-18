<?php

namespace App\Console\Commands;

use App\Models\AiUsageOverride;
use App\Models\User;
use App\Services\AiUsageService;
use App\Services\EntitlementService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:set-ai-usage-override {email : User email} {dailyLimit : Daily AI request allowance} {monthlyLimit : Monthly AI request allowance} {--execute : Persist the override} {--require-premium : Refuse non-premium users}')]
#[Description('Inspect or set a per-user AI usage override')]
class SetAiUsageOverride extends Command
{
    public function handle(EntitlementService $entitlements, AiUsageService $usage): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $dailyLimit = (int) $this->argument('dailyLimit');
        $monthlyLimit = (int) $this->argument('monthlyLimit');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->components->error('No user exists with that email address.');

            return self::FAILURE;
        }

        if ($dailyLimit < 0 || $monthlyLimit < 0) {
            $this->components->error('Daily and monthly limits must be zero or greater.');

            return self::FAILURE;
        }

        $subscription = $entitlements->subscription($user);
        $this->table(['Field', 'Value'], [
            ['User ID', $user->id],
            ['Email', $user->email],
            ['Premium entitlement', $entitlements->isPremium($user) ? 'yes' : 'no'],
            ['Entitlement source', $subscription['source'] ?? 'none'],
            ['Current usage', json_encode($usage->summary($user), JSON_THROW_ON_ERROR)],
            ['Requested daily limit', $dailyLimit],
            ['Requested monthly limit', $monthlyLimit],
        ]);

        if ($this->option('require-premium') && ! $entitlements->isPremium($user)) {
            $this->components->error('The user does not have an active premium entitlement.');

            return self::FAILURE;
        }

        if (! $this->option('execute')) {
            $this->components->info('Inspection only. Re-run with --execute to persist the override.');

            return self::SUCCESS;
        }

        AiUsageOverride::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['daily_limit' => $dailyLimit, 'monthly_limit' => $monthlyLimit],
        );

        $this->components->info('AI usage override saved.');

        return self::SUCCESS;
    }
}
