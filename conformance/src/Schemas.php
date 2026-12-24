<?php

namespace OfflineSync\Conformance;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final class Schemas
{
	/** The prefix of every schema `$id`, served from this checkout instead of the network. */
	private const string ID_PREFIX = 'https://raw.githubusercontent.com/VitisStudio/laravel-offline-sync/main/';

	private static ?Validator $validator = null;

	/**
	 * @param string $schema A path from the repository root, such as `protocol/schemas/pull-response.json`.
	 * @return list<string> One line per violation. Empty when the document matches.
	 */
	public static function errors(string $schema, mixed $document): array
	{
		self::$validator ??= self::validator();
		$result = self::$validator->validate($document, self::ID_PREFIX.$schema);

		if ($result->isValid()) {
			return [];
		}

		$lines = [];
		foreach ((new ErrorFormatter)->format($result->error()) as $pointer => $messages) {
			foreach ($messages as $message) {
				$lines[] = ($pointer === '' ? '(root)' : $pointer).': '.$message;
			}
		}

		return $lines;
	}

	private static function validator(): Validator
	{
		$validator = new Validator;
		$validator->setMaxErrors(10);
		$validator->resolver()->registerPrefix(self::ID_PREFIX, dirname(__DIR__, 2).'/');

		return $validator;
	}
}
