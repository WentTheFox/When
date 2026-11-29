<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Steam\SteamException;
use App\Services\Steam\SteamSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Background Steam friends sync for one owner, queued by SteamSyncService::maybeQueue when a Connections page load
 * finds the list stale. It only adds people not tracked yet: it never refreshes anyone's name or avatar. A failure is
 * logged (message only, never the API key) and not retried: the next page load after the cooldown tries again.
 */
class SyncSteamFriends implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(private readonly string $userId) {}

    public function handle(SteamSyncService $service): void
    {
        $user = User::find($this->userId);

        if ($user === null) {
            return;
        }

        try {
            $service->sync($user, onlyNew: true);
        } catch (SteamException $e) {
            Log::warning('Steam sync failed: '.$e->getMessage());
        }
    }
}
