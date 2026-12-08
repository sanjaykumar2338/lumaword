<?php

namespace App\Console\Commands;

use App\Exceptions\YoutubeAuthorizationException;
use App\Models\YoutubeConnection;
use App\Services\YoutubeApiClient;
use App\Services\YoutubeDataLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

#[Signature('youtube:data-maintain')]
#[Description('Delete expired YouTube data and detect revoked Google authorization')]
class MaintainYoutubeData extends Command
{
    public function handle(YoutubeApiClient $youtube, YoutubeDataLifecycle $lifecycle): int
    {
        $deleted = $lifecycle->purgeExpiredCaptions();
        $cleaned = $lifecycle->purgeUnapprovedAiDerivatives();
        $revoked = 0;
        $failed = 0;

        YoutubeConnection::query()->chunkById(100, function ($connections) use ($youtube, $lifecycle, &$revoked, &$failed): void {
            foreach ($connections as $connection) {
                try {
                    if ($youtube->authorizationIsValid($connection)) {
                        continue;
                    }

                    $lifecycle->forgetConnection($connection);
                    $revoked++;
                } catch (YoutubeAuthorizationException|ConnectionException $exception) {
                    $failed++;
                    Log::warning('YouTube authorization reconfirmation failed.', [
                        'connection_id' => $connection->id,
                        'exception_class' => $exception::class,
                    ]);
                }
            }
        });

        $this->components->info("Removed {$deleted} expired caption studies, {$cleaned} unapproved AI results, and {$revoked} revoked connections; {$failed} checks failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
