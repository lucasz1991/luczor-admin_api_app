<?php

namespace App\Events;

use App\Models\Device;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Wake-up hint only: devices still ask the authenticated update endpoint. */
class DesktopReleasePublished implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public int $backoff = 2;

    public bool $afterCommit = true;

    public function __construct(public string $version, public string $mode) {}

    public function broadcastQueue(): string
    {
        return (string) config('luczor.device_jobs.broadcast_queue', 'device-coordination');
    }

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return Device::query()->whereNull('revoked_at')->pluck('device_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->map(fn (string $id) => new PrivateChannel('device.'.$id))
            ->values()
            ->all();
    }

    public function broadcastAs(): string
    {
        return 'desktop.release.published';
    }

    /** @return array{version: string, mode: string} */
    public function broadcastWith(): array
    {
        return ['version' => $this->version, 'mode' => $this->mode];
    }
}
