//! Push pipes authorize each pushed record and may change its pushed values, as the PHP
//! package's `Pipes\Push` do.

use std::any::Any;
use std::future::Future;

use laravel::auth::Authenticatable;
use serde_json::{Map, Value};

use super::pull::BoxFuture;
use crate::enums::{ChangeOperation, RejectionReason};
use crate::log::Synced;

/// Authorizes the pushed writes to model `M`. The container resolves the pipe for each pushed
/// record, so register it as a service, such as with `#[singleton]`. A model with no push pipe
/// refuses every write, so an app that forgot its authorization never accepts a write it did not
/// mean to.
///
/// The pipe sees each record after the push loaded it through the user's groups and the model's
/// pull pipes, locked for update. It passes the record on, changes a pushed value first, which is
/// written and reaches the client as `overridden`, or refuses the whole record.
///
/// A pipe authorizes through a `#[policy]` by calling it itself, as below. The trait does not take
/// a policy in its place: a policy answers allow or deny for an HTTP 403, while a pipe refuses one
/// record of a push that still succeeds, with `business_rule` or `validation`, and may change a
/// pushed value.
///
/// The pipes and the record's write share a savepoint. A database error for the data, such as a
/// constraint violation, in either rolls both back and refuses the record with `validation`. Any
/// other error of a pipe fails the whole push.
///
/// ```ignore
/// #[singleton]
/// pub struct SignedOff;
///
/// impl PushPipe<Pile> for SignedOff {
///     type User = User;
///
///     async fn push(&self, user: &User, record: &mut PushRecord<Pile>) -> laravel::Result<PushVerdict> {
///         if let Some(row) = &record.row
///             && !user.can(PilePolicy::update, row).await?
///         {
///             return Ok(PushVerdict::refuse("This pile is signed off."));
///         }
///
///         Ok(PushVerdict::Pass)
///     }
/// }
/// ```
///
/// Add it with `app.sync_models().add::<Pile>().push_pipe::<Pile, SignedOff>()`. Pipes run in the
/// order they were added, and the first refusal ends the run.
pub trait PushPipe<M: Synced>: Send + Sync + 'static {
    /// The user of the routes' auth middleware.
    type User: Authenticatable;

    fn push(
        &self,
        user: &Self::User,
        record: &mut PushRecord<M>,
    ) -> impl Future<Output = laravel::Result<PushVerdict>> + Send;
}

/// One pushed record, as a push pipe sees it.
pub struct PushRecord<M> {
    pub op: ChangeOperation,
    pub id: String,
    /// The stored row, locked for update. `None` for a create.
    pub row: Option<M>,
    /// The pushed value of each synced field. A delete pushes none.
    pub values: PushValues,
}

/// The pushed values of one record, by field. A pipe may change a value, but not add or remove a
/// field.
#[derive(Clone, Debug, PartialEq)]
pub struct PushValues(Map<String, Value>);

impl PushValues {
    pub(crate) const fn new(values: Map<String, Value>) -> Self {
        Self(values)
    }

    pub(crate) fn into_inner(self) -> Map<String, Value> {
        self.0
    }

    #[must_use]
    pub fn get(&self, field: &str) -> Option<&Value> {
        self.0.get(field)
    }

    /// The value of a pushed field, to change it. `None` for a field the record did not push.
    pub fn get_mut(&mut self, field: &str) -> Option<&mut Value> {
        self.0.get_mut(field)
    }

    pub fn iter(&self) -> impl Iterator<Item = (&str, &Value)> {
        self.0.iter().map(|(field, value)| (field.as_str(), value))
    }
}

/// What a push pipe decided for one record.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum PushVerdict {
    /// Hand the record to the next pipe, or to the merge after the last pipe.
    Pass,
    Refuse(PushRefusal),
}

impl PushVerdict {
    /// Refuses the record for a business rule.
    #[must_use]
    pub fn refuse(message: impl Into<String>) -> Self {
        Self::Refuse(PushRefusal {
            reason: RefusalReason::BusinessRule,
            message: message.into(),
        })
    }

    /// Refuses the record as invalid.
    #[must_use]
    pub fn invalid(message: impl Into<String>) -> Self {
        Self::Refuse(PushRefusal {
            reason: RefusalReason::Validation,
            message: message.into(),
        })
    }
}

/// A push pipe's refusal of a whole record. Build one with [`PushVerdict::refuse`] or
/// [`PushVerdict::invalid`].
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PushRefusal {
    pub(crate) reason: RefusalReason,
    pub(crate) message: String,
}

/// The two reasons a pipe may refuse for. The others belong to the merge and the record checks.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum RefusalReason {
    BusinessRule,
    Validation,
}

impl From<RefusalReason> for RejectionReason {
    fn from(reason: RefusalReason) -> Self {
        match reason {
            RefusalReason::BusinessRule => Self::BusinessRule,
            RefusalReason::Validation => Self::Validation,
        }
    }
}

/// A push pipe without its type, for the model registry: it resolves `P` and runs it.
pub(crate) type ErasedPushPipe<M> =
    for<'a> fn(&'a (dyn Any + Send + Sync), &'a mut PushRecord<M>) -> BoxFuture<'a, PushVerdict>;

pub(crate) fn erase<M: Synced, P: PushPipe<M>>() -> ErasedPushPipe<M> {
    |user, record| {
        Box::pin(async move {
            let user = user.downcast_ref::<P::User>().ok_or_else(|| {
                laravel::Error::msg(format!(
                    "the push pipe {} takes a {} user, and the sync routes authenticate another type",
                    std::any::type_name::<P>(),
                    std::any::type_name::<P::User>(),
                ))
            })?;

            laravel::resolve::<P>().await?.push(user, record).await
        })
    }
}
