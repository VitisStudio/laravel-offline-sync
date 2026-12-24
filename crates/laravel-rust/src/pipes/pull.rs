//! Pull pipes narrow the query that loads a model's rows for a user, as the PHP package's
//! `Pipes\Pull` do.

use std::any::Any;
use std::future::Future;
use std::pin::Pin;

use laravel::auth::Authenticatable;
use laravel::db::Builder;

use crate::log::Synced;

/// Narrows what a user sees of model `M`. The container resolves the pipe for each pull, so
/// register it as a service, such as with `#[singleton]`. A row the query no longer finds reaches
/// the client as deleted.
///
/// ```ignore
/// #[singleton]
/// pub struct OwnPiles;
///
/// impl PullPipe<Pile> for OwnPiles {
///     type User = User;
///
///     async fn pull(&self, user: &User, query: Builder<Pile>) -> laravel::Result<Builder<Pile>> {
///         Ok(query.filter(Pile::owner_id.eq(user.id)))
///     }
/// }
/// ```
///
/// Add it with `app.sync_models().add::<Pile>().pull_pipe::<Pile, OwnPiles>()`. A pipe for every
/// model implements `PullPipe<M>` for each `M: Synced` and is added to each model.
pub trait PullPipe<M: Synced>: Send + Sync + 'static {
    /// The user of the routes' auth middleware.
    type User: Authenticatable;

    fn pull(
        &self,
        user: &Self::User,
        query: Builder<M>,
    ) -> impl Future<Output = laravel::Result<Builder<M>>> + Send;
}

pub(crate) type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send + 'a>>;

/// A pull pipe without its type, for the model registry: it resolves `P` and runs it.
pub(crate) type ErasedPullPipe<M> =
    for<'a> fn(&'a (dyn Any + Send + Sync), Builder<M>) -> BoxFuture<'a, Builder<M>>;

pub(crate) fn erase<M: Synced, P: PullPipe<M>>() -> ErasedPullPipe<M> {
    |user, query| {
        Box::pin(async move {
            let user = user.downcast_ref::<P::User>().ok_or_else(|| {
                laravel::Error::msg(format!(
                    "the pull pipe {} takes a {} user, and the sync routes authenticate another type",
                    std::any::type_name::<P>(),
                    std::any::type_name::<P::User>(),
                ))
            })?;

            laravel::resolve::<P>().await?.pull(user, query).await
        })
    }
}
