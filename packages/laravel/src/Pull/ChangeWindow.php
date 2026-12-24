<?php

namespace VitisStudio\OfflineSync\Pull;

/** What one read of the version log tells a pull. */
final readonly class ChangeWindow
{
    /**
     * @param  list<string>  $joined
     * @param  list<string>  $left
     * @param  array<string, array<string, list<string>>>  $listed  Each listed record's groups, by table and id, oldest change first.
     */
    public function __construct(
        public int $cursor,
        public bool $reset,
        public array $joined,
        public array $left,
        public array $listed,
    ) {}
}
