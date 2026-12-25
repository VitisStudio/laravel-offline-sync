//! The sync groups a synced model's rows belong to, and the groups each user may see.

mod user_groups;

use std::future::Future;
use std::marker::PhantomData;

use laravel::auth::Authenticatable;
use laravel::model::{Column, Model};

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

/// Records the user's groups as resolver `R` now returns them, so the user's next pull reports the
/// groups joined and left. Call it when the app changes a user's access. Inside a transaction it
/// waits for the commit, through [`laravel::db::after_commit`]: the resolver then sees the
/// committed access, and the sync lock is never held while the app's transaction goes on to lock
/// more rows. Outside one it records the groups right away.
///
/// # Errors
///
/// Fails when the resolver or the write fails, right away outside a transaction, or from the
/// commit as an [`AfterCommitError`](laravel::db::AfterCommitError).
pub async fn groups_changed<R: SyncGroupResolver>(user: &R::User) -> laravel::Result<()> {
    let user = user.clone();

    laravel::db::after_commit(move || async move {
        let resolver = laravel::resolve::<R>().await?;
        let user_id = user_id(&user)?;
        refresh(&*resolver, &user, &user_id).await?;

        Ok(())
    })
    .await
}

/// The app's answer to which sync groups a user may see. The container resolves it for each
/// pull, push and [`groups_changed`], so register it as a service, such as with `#[singleton]`.
pub trait SyncGroupResolver: Send + Sync + 'static {
    /// The user of the routes' auth middleware.
    type User: Authenticatable;

    /// Group keys such as `company:7` or `project:12`, each non-empty with no comma and no
    /// whitespace. The server adds the reserved group `public` itself.
    fn groups_for(
        &self,
        user: &Self::User,
    ) -> impl Future<Output = laravel::Result<Vec<String>>> + Send;

    /// The id of the token the user's request signed in with, as Sanctum's
    /// `currentAccessToken()` gives it. A device registered with a token is bound to it, so a
    /// push as that device needs it, and it pushes as no other device. An app whose tokens bind no
    /// devices keeps the default, `None`.
    fn token_id(&self, user: &Self::User) -> Option<String> {
        let _ = user;
        None
    }
}

/// One sync group of a model `M`, in the four forms the PHP package's `$syncGroups` takes. The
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
    /// `<name>:<column of the parent row>`, the parent being the row of `parent` whose `id` is
    /// the row's `foreign_key`. The row moves with its parent when that column changes.
    Parent {
        name: &'static str,
        parent: &'static str,
        foreign_key: &'static str,
        column: &'static str,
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

    /// The group `<name>:<parent column>` read from the parent row that `foreign_key` points at
    /// by its `id`, such as `SyncGroup::parent("project", PileCheck::pile_id, Pile::project_id)`,
    /// which PHP writes `'project' => ['piles', 'pile_id', 'project_id']`. The parent's table gets
    /// a trigger that logs the row again when that column changes, so the row moves with it.
    #[must_use]
    pub const fn parent<P: Model, T, U>(
        name: &'static str,
        foreign_key: Column<M, T>,
        column: Column<P, U>,
    ) -> Self {
        Self::new(GroupKind::Parent {
            name,
            parent: P::META.table,
            foreign_key: foreign_key.name(),
            column: column.name(),
        })
    }
}
