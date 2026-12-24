<?php

namespace VitisStudio\OfflineSync\Push;

use RuntimeException;

/** Rolls a record's write back when the written row is one the user could not see. */
final class WriteLeavesScope extends RuntimeException {}
