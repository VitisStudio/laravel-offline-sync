<?php

use VitisStudio\OfflineSync\Enums\ChangeOperation;
use VitisStudio\OfflineSync\Enums\CommandStatus;
use VitisStudio\OfflineSync\Enums\FieldPolicy;
use VitisStudio\OfflineSync\Enums\LoadStrategy;
use VitisStudio\OfflineSync\Enums\Outcome;
use VitisStudio\OfflineSync\Enums\RejectionReason;

/**
 * The case => wire value table under "### `<enum>`" in the Enums section of protocol.md.
 *
 * @return array<string, string>
 */
function protocolEnum(string $enum): array
{
    $protocol = file_get_contents(dirname(__DIR__, 4).'/protocol/protocol.md');
    $enums = substr($protocol, strpos($protocol, "\n## Enums\n"));

    preg_match('/^### `'.$enum.'`\n(.*?)(?=^#)/ms', $enums, $section);
    preg_match_all('/^\| `(\w+)` \| `(\w+)` \|$/m', $section[1] ?? '', $rows, PREG_SET_ORDER);

    return array_column($rows, 2, 1);
}

it('sends exactly the wire values that protocol.md lists for', function (string $enum) {
    $cases = array_column($enum::cases(), 'value', 'name');

    expect(protocolEnum(class_basename($enum)))->not->toBeEmpty()->toBe($cases);
})->with([
    'FieldPolicy' => FieldPolicy::class,
    'Outcome' => Outcome::class,
    'RejectionReason' => RejectionReason::class,
    'ChangeOperation' => ChangeOperation::class,
    'CommandStatus' => CommandStatus::class,
    'LoadStrategy' => LoadStrategy::class,
]);
