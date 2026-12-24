<?php

namespace OfflineSync\Conformance;

/** A response whose body already matched its schema. JSON objects decode to stdClass, so `{}` and `[]` stay distinct. */
final readonly class Response
{
	public function __construct(
		public int $status,
		public mixed $data,
	) {}
}
