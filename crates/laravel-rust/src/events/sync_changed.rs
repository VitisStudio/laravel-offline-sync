use laravel::auth::{Authenticatable, Authenticated};
use laravel::broadcast::{Broadcast, Channel, Channels};
use laravel::event::Event;
use laravel::routing::Params;

use crate::groups::user_id;

/// Tells the listed users that their groups changed up to `cursor`, so their devices pull.
/// `sync:nudge` fires it, it broadcasts to each user's private channel, and the app may listen for
/// it on the server to send push notifications. The payload is protocol/schemas/sync-changed.json,
/// which carries no row data.
#[derive(Clone, Debug, Event)]
#[event(broadcast(immediately))]
pub struct SyncChanged {
    #[event(skip)]
    pub user_ids: Vec<String>,
    pub cursor: i64,
    /// The changed groups that the users hold, or joined or left.
    pub groups: Vec<String>,
}

impl SyncChanged {
    /// The channel of one user, without its `private-` prefix.
    #[must_use]
    pub fn channel(user_id: &str) -> String {
        format!("offline-sync.user.{user_id}")
    }
}

impl Broadcast for SyncChanged {
    fn broadcast_on(&self) -> laravel::Result<Vec<Channel>> {
        self.user_ids
            .iter()
            .map(|id| Channel::private(Self::channel(id)))
            .collect()
    }
}

/// Authorizes each user of `U` to subscribe to their own [`SyncChanged`] channel and no other.
/// Serve them behind the auth middleware of the sync routes:
///
/// ```ignore
/// let mut auth = Channels::default();
/// laravel_offline_sync::channels::<User>(&mut auth);
/// route
///     .middleware(Authenticate::via::<ApiTokens>())
///     .group(|route| route.post("/broadcasting/auth", auth));
/// ```
pub fn channels<U: Authenticatable>(channel: &mut Channels) {
    channel.private(
        &SyncChanged::channel("{id}"),
        async |Params(id): Params<String>, user: Authenticated<U>| -> laravel::Result<bool> {
            Ok(user_id(&*user)? == id)
        },
    );
}
