<?php

namespace VitisStudio\OfflineSync\Attributes;

use Attribute;
use VitisStudio\OfflineSync\Enums\LoadStrategy;

/**
 * How clients load a synced model, and the index keys a load may ask for its rows by:
 * #[SyncLoad(LoadStrategy::Partial, keys: ['pile_id'])]. A model without it loads as Instant.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class SyncLoad
{
    /** @param  list<string>  $keys */
    public function __construct(public readonly LoadStrategy $strategy, public readonly array $keys = []) {}
}
