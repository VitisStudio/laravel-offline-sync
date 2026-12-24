//! Setting a synced row's deleted_at is the protocol's delete: its trigger logs a `delete`, and
//! clearing the column again logs an `update`. A hard delete logs a `delete` too, but a client
//! that pulls later never learns the row's last state.

use std::future::Future;

use laravel::model::UpdateBuilder;
use laravel::time::Timestamp;

use crate::log::Synced;

/// The soft-delete path of a [`Synced`] model. Each call is one model update, so hooks and
/// events run as for `update!`.
pub trait SoftDeletes: Synced {
    fn soft_delete(&mut self) -> impl Future<Output = laravel::Result<()>> + Send + '_ {
        UpdateBuilder::new(self)
            .set(Self::DELETED_AT, laravel::now())
            .into_future()
    }

    fn restore(&mut self) -> impl Future<Output = laravel::Result<()>> + Send + '_ {
        UpdateBuilder::new(self)
            .set(Self::DELETED_AT, None::<Timestamp>)
            .into_future()
    }

    fn trashed(&self) -> bool {
        Self::DELETED_AT.get(self).is_some()
    }
}

impl<M: Synced> SoftDeletes for M {}
