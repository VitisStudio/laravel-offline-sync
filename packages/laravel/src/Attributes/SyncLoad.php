<?php

namespace VitisStudio\OfflineSync\Attributes;

use Attribute;
use VitisStudio\OfflineSync\Enums\LoadStrategy;

/** How clients load a synced model: #[SyncLoad(LoadStrategy::Instant)]. */
#[Attribute(Attribute::TARGET_CLASS)]
final class SyncLoad
{
    public function __construct(public readonly LoadStrategy $strategy) {}
}
