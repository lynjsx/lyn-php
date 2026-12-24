<?php

declare(strict_types=1);

namespace Lyn\Live;

/**
 * A transport that can also list what it keeps, on every channel: Lyn Studio's Live Hub shows that. Without it, the page
 * says that the events can't be listed. Reading must not change anything.
 */
interface Listing
{
    /**
     * The newest $limit events of all channels, newest first, and the channels that have events, the one with the latest
     * event first.
     *
     * @return array{events: list<array{id: int, channel: string, event: string, payload: string, createdAt: int}>, channels: list<string>}
     *         payload: its JSON text (`null` for an event without one)
     */
    public function recent(int $limit): array;
}
