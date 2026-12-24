<?php

namespace OfflineSync\Conformance;

use PHPUnit\Framework\AssertionFailedError;

/** A server answered in a way the protocol does not allow. Extends the PHPUnit failure so a test reports it as a failure. */
final class ProtocolViolation extends AssertionFailedError {}
