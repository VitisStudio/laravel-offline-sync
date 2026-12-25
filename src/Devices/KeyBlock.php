<?php

namespace VitisStudio\OfflineSync\Devices;

/**
 * The integer keys one device mints for the records it creates: 2^24 ids from
 * 2^50 + device_no * 2^24. Ids below 2^50 belong to the server, whose sequences stop at
 * OFFICE_LAST. The last device number keeps every id below 2^53, so JavaScript reads it exactly.
 */
final readonly class KeyBlock
{
    /** 2^50 - 1, the highest id a server sequence hands out. */
    public const int OFFICE_LAST = 1125899906842623;

    /** 2^24 ids per device. */
    public const int SIZE = 16777216;

    /** The highest device number whose block ends below 2^53. */
    public const int LAST_DEVICE = 469762047;

    public function __construct(public int $first, public int $last) {}

    public static function of(int $deviceNo): self
    {
        $first = self::OFFICE_LAST + 1 + $deviceNo * self::SIZE;

        return new self($first, $first + self::SIZE - 1);
    }

    /** Whether the id, as the wire carries it, lies in the device's block or one of its earlier blocks. */
    public static function owns(Device $device, int|string $id): bool
    {
        if (is_string($id)) {
            if (preg_match('/^[1-9][0-9]{0,15}$/', $id) !== 1) {
                return false;
            }

            $id = (int) $id;
        }

        return $id > self::OFFICE_LAST && in_array(intdiv($id - self::OFFICE_LAST - 1, self::SIZE), [$device->number, ...$device->earlier], true);
    }
}
