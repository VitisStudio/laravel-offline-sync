//! `sync:nudge`, which turns commits into [`SyncChanged`](crate::SyncChanged) events, as the PHP
//! package's `Nudger` does.

mod command;
mod feed;
mod store;

use std::time::Duration;

pub use feed::{APPLICATION, CHANNEL};

/// Turns commits into `SyncChanged` events. The feed only wakes it: what to send always comes
/// from the log after the last version it handled, so a lost session, which loses the notifies
/// sent while it was down, costs only latency. The next turn listens again and then reads from
/// there.
#[derive(Default)]
pub struct Nudger {
    feed: Option<feed::ChangeFeed>,
    handled: Option<i64>,
}

impl Nudger {
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Waits up to `wait` for a commit and fires the nudges for every change since the last turn,
    /// and returns the users it nudged. The first turn, and the first after a failure, listens
    /// and reads at once instead. A nudge whose broadcast fails is reported, and the rest still
    /// fire.
    ///
    /// # Errors
    ///
    /// Fails when the database is unreachable. Call it again to reconnect.
    pub async fn turn(&mut self, wait: Duration) -> laravel::Result<usize> {
        let batch = match self.read(wait).await {
            Ok(Some(batch)) => batch,
            Ok(None) => return Ok(0),
            Err(error) => {
                self.feed = None;
                return Err(error);
            }
        };

        let mut users = 0;
        for nudge in batch.nudges {
            users += nudge.user_ids.len();
            if let Err(error) = laravel::event::dispatch(nudge).await {
                laravel::report(error);
            }
        }
        self.handled = Some(batch.head);

        Ok(users)
    }

    async fn read(&mut self, wait: Duration) -> laravel::Result<Option<store::NudgeBatch>> {
        let handled = match (&mut self.feed, self.handled) {
            (Some(feed), Some(handled)) => {
                if !feed.wait(wait).await? {
                    return Ok(None);
                }
                handled
            }
            (feed, handled) => {
                // Listen before reading the head, so no commit falls between the two.
                *feed = Some(feed::ChangeFeed::listen().await?);
                match handled {
                    Some(handled) => handled,
                    None => *self.handled.insert(store::head().await?),
                }
            }
        };

        store::since(handled).await.map(Some)
    }
}
