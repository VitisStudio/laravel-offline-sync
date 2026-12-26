//! Setting a synced row's deleted_at is the protocol's delete: its trigger logs a `delete`, and
//! clearing the column again logs an `update`. A model that lists the column among its fields logs
//! both as an `update` of that field. A hard delete logs a `delete` too, but a client that pulls
//! later never learns the row's last state.

use std::future::Future;

use laravel::model::{Column, UpdateBuilder};
use laravel::time::Timestamp;

use crate::log::Synced;

/// The soft-delete path of a [`Synced`] model with a [`DELETED_AT`](Synced::DELETED_AT) column.
/// Each call is one model update, so hooks and events run as for `update!`. A call on a model
/// without the column fails to compile.
pub trait SoftDeletes: Synced {
    fn soft_delete(&mut self) -> impl Future<Output = laravel::Result<()>> + Send + '_ {
        UpdateBuilder::new(self)
            .set(deleted_at::<Self>(), laravel::now())
            .into_future()
    }

    fn restore(&mut self) -> impl Future<Output = laravel::Result<()>> + Send + '_ {
        UpdateBuilder::new(self)
            .set(deleted_at::<Self>(), None::<Timestamp>)
            .into_future()
    }

    fn trashed(&self) -> bool {
        deleted_at::<Self>().get(self).is_some()
    }
}

impl<M: Synced> SoftDeletes for M {}

fn deleted_at<M: Synced>() -> Column<M, Option<Timestamp>> {
    const {
        match M::DELETED_AT {
            Some(column) => column,
            None => panic!("a model without DELETED_AT deletes its rows for good"),
        }
    }
}
