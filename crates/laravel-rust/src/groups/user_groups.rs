use laravel::auth::Authenticatable;
use serde_json::Value;

use super::{PUBLIC, RESERVED, SyncGroupResolver, own_group};
use crate::pull::store;

/// A user's id as a string, as `sync_user_groups.user_id` and the user's own group hold it.
pub(crate) fn user_id<U: Authenticatable>(user: &U) -> laravel::Result<String> {
    Ok(match serde_json::to_value(user.auth_id())? {
        Value::String(id) => id,
        id => id.to_string(),
    })
}

/// Keeps `sync_user_groups` equal to the resolver's latest answer for the user, and returns the
/// user's current groups in byte order. Each change in a user's groups takes a version, so a pull
/// can report the groups joined and left after its cursor.
pub(crate) async fn refresh<R: SyncGroupResolver>(
    resolver: &R,
    user: &R::User,
    user_id: &str,
) -> laravel::Result<Vec<String>> {
    let groups = resolved(resolver, user, user_id).await?;

    // This first read skips the lock, so a pull whose groups did not change never waits on a
    // writer. Under the lock, read again, because another request may have just written.
    if store::current_groups(user_id).await? != groups {
        crate::transaction(async || {
            let current = store::current_groups(user_id).await?;
            let joined: Vec<&str> = groups
                .iter()
                .filter(|group| !current.contains(group))
                .map(String::as_str)
                .collect();
            let left: Vec<&str> = current
                .iter()
                .filter(|group| !groups.contains(group))
                .map(String::as_str)
                .collect();

            if !joined.is_empty() || !left.is_empty() {
                store::write_groups(user_id, &joined, &left).await?;
            }

            Ok(())
        })
        .await?;
    }

    Ok(groups)
}

async fn resolved<R: SyncGroupResolver>(
    resolver: &R,
    user: &R::User,
    user_id: &str,
) -> laravel::Result<Vec<String>> {
    let mut groups = resolver.groups_for(user).await?;

    if let Some(group) = groups.iter().find(|group| !is_app_group(group)) {
        return Err(laravel::Error::msg(format!(
            "{} returned the group key {group:?}. A key is a non-empty string with no comma and no \
             whitespace, and a key that starts with {RESERVED} is the server's.",
            std::any::type_name::<R>()
        )));
    }

    groups.extend([PUBLIC.to_owned(), own_group(user_id)]);
    groups.sort_unstable();
    groups.dedup();

    Ok(groups)
}

/// The PHP package's `^[^,\s_][^,\s]*$`, where `\s` is ASCII whitespace.
fn is_app_group(group: &str) -> bool {
    let unsafe_char = |c: char| c == ',' || matches!(c, ' ' | '\t' | '\n' | '\x0b' | '\x0c' | '\r');

    !group.is_empty() && !group.starts_with(RESERVED) && !group.chars().any(unsafe_char)
}
