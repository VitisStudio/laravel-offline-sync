//! The devices in `sync_devices`, which mint the integer ids of the records they create from
//! blocks of their own, as the PHP package's `Devices` and `KeyBlock` do. A device registered with
//! a token is bound to it: a push as that device needs that token, and the token pushes as no
//! other device. The resolver's [`token_id`](crate::SyncGroupResolver::token_id) names a
//! request's token.

use laravel::auth::Authenticatable;
use laravel::db;

use crate::groups::user_id;

/// A user's device, the id it pushes as, and the token it is bound to, from its newest
/// `sync_devices` row.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Device {
    pub number: i64,
    pub user_id: String,
    pub id: String,
    pub token: Option<String>,
    /// The numbers the device registered under before, oldest first, whose blocks its unsent
    /// creates may still use.
    pub earlier: Vec<i64>,
}

impl Device {
    #[must_use]
    pub const fn block(&self) -> KeyBlock {
        KeyBlock::of(self.number)
    }
}

/// The integer keys one device mints: 2^24 ids from 2^50 + `device_no` * 2^24. Ids below 2^50
/// belong to the server, whose sequences stop at [`OFFICE_LAST`](KeyBlock::OFFICE_LAST). The last
/// device number keeps every id below 2^53, so JavaScript reads it exactly.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct KeyBlock {
    pub first: i64,
    pub last: i64,
}

impl KeyBlock {
    /// 2^50 - 1, the highest id a server sequence hands out.
    pub const OFFICE_LAST: i64 = 1_125_899_906_842_623;
    /// 2^24 ids per device.
    pub const SIZE: i64 = 16_777_216;
    /// The highest device number whose block ends below 2^53.
    pub const LAST_DEVICE: i64 = 469_762_047;

    #[must_use]
    pub const fn of(device_no: i64) -> Self {
        let first = Self::OFFICE_LAST + 1 + device_no * Self::SIZE;

        Self {
            first,
            last: first + Self::SIZE - 1,
        }
    }

    /// Whether the id, as the wire carries it, lies in the device's block or one of its earlier
    /// blocks.
    #[must_use]
    pub fn owns(device: &Device, id: &str) -> bool {
        let canonical =
            id.len() <= 16 && !id.starts_with('0') && id.bytes().all(|b| b.is_ascii_digit());
        let Some(id) = id
            .parse::<i64>()
            .ok()
            .filter(|id| canonical && *id > Self::OFFICE_LAST)
        else {
            return false;
        };
        let number = (id - Self::OFFICE_LAST - 1) / Self::SIZE;

        number == device.number || device.earlier.contains(&number)
    }
}

/// Every device number whose block ends below 2^53 is taken.
#[derive(Debug)]
pub struct DeviceLimitReached;

impl std::fmt::Display for DeviceLimitReached {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(
            formatter,
            "No device number is left: device {} would mint ids past 2^53.",
            KeyBlock::LAST_DEVICE + 1
        )
    }
}

impl std::error::Error for DeviceLimitReached {}

/// A push names a device other than the one its token is bound to, so it fails as a whole.
#[derive(Debug, PartialEq, Eq)]
pub(crate) struct WrongDevice(pub(crate) &'static str);

/// Registers the user's device under a new device number, which no device had before. A device
/// that registers again gets a new block and keeps its earlier ones, so a create it minted before
/// it signed in again still applies. `token` is the id of the token the device signs in with,
/// which binds the two, and it moves to the new row.
///
/// # Errors
///
/// Fails with [`DeviceLimitReached`] past the last device number, for a device id that is not 1
/// to 255 characters, or when the write fails.
pub async fn register_device<U: Authenticatable>(
    user: &U,
    device: &str,
    token: Option<&str>,
) -> laravel::Result<Device> {
    if device.is_empty() || device.chars().count() > 255 {
        return Err(laravel::Error::msg(
            "A device id is a string of 1 to 255 characters.",
        ));
    }

    let user_id = user_id(user)?;

    db::transaction(async |_| {
        let earlier = db::query!(
            "SELECT device_no FROM sync_devices WHERE user_id = {user_id} AND device_id = {device} ORDER BY device_no"
        )
        .select_as::<i64>()
        .await?;
        db::query!(
            "UPDATE sync_devices SET token_id = NULL WHERE user_id = {user_id} AND device_id = {device}"
        )
        .update()
        .await?;
        let number = db::query!(
            "INSERT INTO sync_devices (user_id, device_id, token_id) VALUES ({user_id}, {device}, {token}) RETURNING device_no"
        )
        .scalar::<i64>()
        .await?
        .expect("an insert that returns its key returns one row");

        if number > KeyBlock::LAST_DEVICE {
            return Err(laravel::Error::from(DeviceLimitReached));
        }

        Ok(Device {
            number,
            user_id: user_id.clone(),
            id: device.to_owned(),
            token: token.map(str::to_owned),
            earlier,
        })
    })
    .await
}

/// The registered device that a request acts as, or `None` for a device that never registered.
/// It is a [`WrongDevice`] when the request's token is bound to another device, or the device to
/// a token the request does not carry.
pub(crate) async fn resolve(
    user_id: &str,
    device: &str,
    token: Option<&str>,
) -> laravel::Result<Result<Option<Device>, WrongDevice>> {
    let rows = db::query!(
        "SELECT device_no, user_id, device_id, token_id FROM sync_devices
        WHERE (user_id = {user_id} AND device_id = {device}) OR token_id = {token}
        ORDER BY device_no"
    )
    .select()
    .await?;
    let mut found: Option<Device> = None;

    for row in rows {
        let row = Device {
            number: row.try_get("device_no")?,
            user_id: row.try_get("user_id")?,
            id: row.try_get("device_id")?,
            token: row.try_get("token_id")?,
            earlier: Vec::new(),
        };
        let same = row.user_id == user_id && row.id == device;

        if token.is_some() && row.token.as_deref() == token && !same {
            return Ok(Err(WrongDevice("This token is bound to another device.")));
        }
        // The rows come oldest first, so the device is its newest row, and the rest are earlier.
        if same {
            let earlier = match found {
                Some(Device {
                    mut earlier,
                    number,
                    ..
                }) => {
                    earlier.push(number);
                    earlier
                }
                None => Vec::new(),
            };
            found = Some(Device { earlier, ..row });
        }
    }

    if let Some(row) = &found
        && row.token.is_some()
        && row.token.as_deref() != token
    {
        return Ok(Err(WrongDevice("This device is bound to another token.")));
    }

    Ok(Ok(found))
}
