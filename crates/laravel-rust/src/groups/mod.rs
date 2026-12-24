//! The sync groups a synced model's rows belong to, and the groups each user may see.

mod user_groups;

use std::future::Future;
use std::marker::PhantomData;

use laravel::auth::Authenticatable;
use laravel::model::Column;

pub(crate) use self::user_groups::{refresh, user_id};

/// The reserved group that every user holds and that holds the rows of public models.
pub const PUBLIC: &str = "public";

/// The prefix of the groups that only the server hands out, such as a user's own group.
pub const RESERVED: &str = "_";

/// The reserved group of one user, which holds that user's `sync_commands` rows.
#[must_use]
pub fn own_group(user_id: &str) -> String {
    format!("{RESERVED}user:{user_id}")
}

/// The app's answer to which sync groups a user may see. The container resolves it for each
/// pull, so register it as a service, such as with `#[singleton]`.
pub trait SyncGroupResolver: Send + Sync + 'static {
    /// The user of the routes' auth middleware.
    type User: Authenticatable;

    /// Group keys such as `company:7` or `project:12`, each non-empty with no comma and no
    /// whitespace. The server adds the reserved group `public` itself.
    fn groups_for(
        &self,
        user: &Self::User,
    ) -> impl Future<Output = laravel::Result<Vec<String>>> + Send;
}

/// One sync group of a model `M`, in the three forms the PHP package's `$syncGroups` takes. The
/// table's trigger computes every group from the row, so a write logs its groups however it is
/// made.
pub struct SyncGroup<M> {
    pub(crate) kind: GroupKind,
    model: PhantomData<fn() -> M>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum GroupKind {
    /// A group every row holds, such as `public`.
    Literal(&'static str),
    /// `<name>:<column value>`, such as `company:7`.
    Column {
        name: &'static str,
        column: &'static str,
    },
    /// `<name>:<value of a SQL expression over NEW>`, for a row that reaches its group only
    /// through a parent.
    Sql {
        name: &'static str,
        sql: &'static str,
    },
}

impl<M> SyncGroup<M> {
    const fn new(kind: GroupKind) -> Self {
        Self {
            kind,
            model: PhantomData,
        }
    }

    /// A group that every row of the model belongs to, such as the reserved `public`.
    #[must_use]
    pub const fn literal(group: &'static str) -> Self {
        Self::new(GroupKind::Literal(group))
    }

    /// The group `<name>:<column>`, such as `SyncGroup::column("company", Pile::company_id)`.
    #[must_use]
    pub const fn column<T>(name: &'static str, column: Column<M, T>) -> Self {
        Self::new(GroupKind::Column {
            name,
            column: column.name(),
        })
    }

    /// The group `<name>:<sql>`, where `sql` is an expression over `NEW`, such as
    /// `(SELECT project_id FROM piles WHERE id = NEW.pile_id)`.
    #[must_use]
    pub const fn sql(name: &'static str, sql: &'static str) -> Self {
        Self::new(GroupKind::Sql { name, sql })
    }
}
