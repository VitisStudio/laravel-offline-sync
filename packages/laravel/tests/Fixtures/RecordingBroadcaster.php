<?php

namespace VitisStudio\OfflineSync\Tests\Fixtures;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Arr;

/** A broadcaster that records what would go on the wire, with the time each broadcast left. */
class RecordingBroadcaster extends Broadcaster
{
    /** @var list<array{channels: list<string>, event: string, payload: array<string, mixed>, at: int}> */
    public array $sent = [];

    public function auth($request)
    {
        return null;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return $result;
    }

    public function broadcast(array $channels, $event, array $payload = [])
    {
        Arr::pull($payload, 'socket');
        $this->sent[] = ['channels' => $this->formatChannels($channels), 'event' => $event, 'payload' => $payload, 'at' => hrtime(true)];
    }
}
