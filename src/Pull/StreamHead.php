<?php

namespace VitisStudio\OfflineSync\Pull;

/** The cursor and the user's current groups that end a bootstrap or a load. */
final readonly class StreamHead
{
    /** @param  list<string>  $groups  In byte order. */
    public function __construct(
        public int $cursor,
        public array $groups,
    ) {}
}
