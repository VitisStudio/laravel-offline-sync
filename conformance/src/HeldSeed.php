<?php

namespace OfflineSync\Conformance;

use Closure;

/** A seed whose transaction the server holds open until `release()`. */
final readonly class HeldSeed
{
	/** @param Closure(): object $release */
	public function __construct(private Closure $release) {}

	/** @return object The seed response, sent once the seed has committed. */
	public function release(): object
	{
		return ($this->release)();
	}
}
