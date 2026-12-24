<?php

namespace OfflineSync\Conformance;

/** A bootstrap or load stream whose every line matched stream-line.json, with its one end line last. */
final readonly class Stream
{
	/**
	 * @param list<object> $rows Each row line, `{ table, row }`, in the order the server sent them.
	 * @param object $end The end line, `{ cursor, groups }`.
	 */
	public function __construct(
		public array $rows,
		public object $end,
	) {}

	/**
	 * The ids of the rows of one table, in stream order.
	 *
	 * @return list<string>
	 */
	public function ids(string $table): array
	{
		return array_values(array_map(fn (object $line) => $line->row->id, array_filter($this->rows, fn (object $line) => $line->table === $table)));
	}
}
