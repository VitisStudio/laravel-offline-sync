//! `sync:prune`, the daily log retention of protocol.md.

use laravel::config::Section;
use laravel::console::{Console, command};
use laravel::db;

use crate::config::SyncConfig;

/// Delete sync_changes rows older than the retention and record the reset watermark.
#[command("sync:prune")]
pub async fn prune_command(
    config: Section<SyncConfig>,
    console: &mut Console,
) -> laravel::Result<u8> {
    let days = config.retention_days;

    if days < 1 {
        console.error("Set OFFLINE_SYNC_RETENTION_DAYS to a whole number of days, 1 or more.");

        return Ok(1);
    }

    match prune(days).await? {
        None => console.info(format!("No sync_changes row is older than {days} days.")),
        Some(through) => console.info(format!(
            "Pruned sync_changes through version {through}, the rows older than {days} days."
        )),
    }

    Ok(0)
}

/// Deletes the `sync_changes` rows older than `days`, and every row below the newest of them, and
/// returns the version it pruned through, or `None` when no row is that old.
///
/// The log must hold every change above the watermark, so the prune deletes up to the newest old
/// version, which takes along any younger row below it, and records that version in the same
/// transaction that deletes, so no pull sees one without the other.
///
/// # Errors
///
/// Fails when the transaction fails.
pub async fn prune(days: i64) -> laravel::Result<Option<i64>> {
    db::transaction(async |_| {
        let through = db::query!(
            "SELECT max(version) FROM sync_changes WHERE created_at < now() - make_interval(days => {days}::int)"
        )
        .scalar::<Option<i64>>()
        .await?
        .flatten();

        let Some(through) = through else {
            return Ok(None);
        };

        db::query!("DELETE FROM sync_changes WHERE version <= {through}")
            .delete()
            .await?;
        db::query!("DELETE FROM sync_user_groups WHERE left_version <= {through}")
            .delete()
            .await?;
        db::query!(
            "INSERT INTO sync_prunes (pruned_through) VALUES ({through}) ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;

        Ok(Some(through))
    })
    .await
}
