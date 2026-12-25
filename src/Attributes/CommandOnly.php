<?php

namespace VitisStudio\OfflineSync\Attributes;

use Attribute;

/**
 * A synced model whose rows devices create and delete only through commands: #[CommandOnly].
 * A pushed create or delete of one of its records is refused as validation.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class CommandOnly {}
