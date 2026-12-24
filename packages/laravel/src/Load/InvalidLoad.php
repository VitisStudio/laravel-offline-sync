<?php

namespace VitisStudio\OfflineSync\Load;

use InvalidArgumentException;

/** A load request that the server refuses whole, with 422. */
final class InvalidLoad extends InvalidArgumentException {}
