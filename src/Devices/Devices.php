<?php

namespace VitisStudio\OfflineSync\Devices;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The devices in sync_devices. A device that registers with a token is bound to it: a push as
 * that device needs that token, and the token pushes as no other device. A request's token is
 * what the user's currentAccessToken() returns, as with Sanctum.
 */
final class Devices
{
    /**
     * Registers the user's device under a new device number, which no device had before. A
     * device that registers again gets a new block and keeps its earlier ones, so a create it
     * minted before it signed in again still applies. Its token moves to the new row.
     *
     * @param  int|string|null  $token  The id of the token the device signs in with.
     *
     * @throws DeviceLimitReached
     */
    public function register(Authenticatable $user, string $device, int|string|null $token = null): Device
    {
        if ($device === '' || mb_strlen($device) > 255) {
            throw new InvalidArgumentException('A device id is a string of 1 to 255 characters.');
        }

        $userId = (string) $user->getAuthIdentifier();
        $token = $token === null ? null : (string) $token;

        return DB::transaction(function () use ($userId, $device, $token) {
            $earlier = DB::table('sync_devices')->where('user_id', $userId)->where('device_id', $device);
            $numbers = $earlier->clone()->orderBy('device_no')->pluck('device_no')->map(fn ($number) => (int) $number)->all();
            $earlier->update(['token_id' => null]);
            $number = (int) DB::table('sync_devices')->insertGetId(['user_id' => $userId, 'device_id' => $device, 'token_id' => $token], 'device_no');

            if ($number > KeyBlock::LAST_DEVICE) {
                throw new DeviceLimitReached;
            }

            return new Device($number, $userId, $device, $token, $numbers);
        });
    }

    /**
     * The registered device that this request acts as, or null for a device that never
     * registered.
     *
     * @throws WrongDevice when the request's token is bound to another device, or the device is
     *                     bound to a token the request does not carry.
     */
    public function resolve(Authenticatable $user, string $device): ?Device
    {
        $userId = (string) $user->getAuthIdentifier();
        $token = self::token($user);
        $rows = DB::table('sync_devices')
            ->where(fn ($query) => $query->where('user_id', $userId)->where('device_id', $device))
            ->when($token !== null, fn ($query) => $query->orWhere('token_id', $token))
            ->orderBy('device_no')
            ->get();

        foreach ($rows as $row) {
            if ($token !== null && $row->token_id === $token && ($row->user_id !== $userId || $row->device_id !== $device)) {
                throw new WrongDevice('This token is bound to another device.');
            }
        }

        $mine = $rows->filter(fn ($row) => $row->user_id === $userId && $row->device_id === $device)->values()->all();
        $row = end($mine);

        if ($row !== false && $row->token_id !== null && $row->token_id !== $token) {
            throw new WrongDevice('This device is bound to another token.');
        }

        return $row === false ? null : Device::fromRows($mine);
    }

    private static function token(Authenticatable $user): ?string
    {
        $token = method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;

        return $token instanceof Model ? (string) $token->getKey() : null;
    }
}
