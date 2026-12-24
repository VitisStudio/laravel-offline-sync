//! The create-only commands lane of a push, as the PHP package's `CommandRunner` runs it. Each
//! command runs once, in its device's seq order, and its status and result go onto its
//! `sync_commands` row, which syncs back through the log.

use std::any::Any;

use laravel::db;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value};

use super::store::{self, StoredCommand};
use super::{Command, CommandRefused, SyncCommands};
use crate::enums::{CommandStatus, RejectionReason};
use crate::push::request::PushedCommand;

/// Stores the push's new commands, then runs every command of the device that is next in seq
/// order, the stored ones from earlier pushes included. It runs inside the push transaction,
/// after the changes and before the push takes the sync lock, because a step may lock rows.
/// Returns one result for each command, in request order.
pub(crate) async fn run(
    commands: &SyncCommands,
    user: &(dyn Any + Send + Sync),
    user_id: &str,
    device: &str,
    pushed: &[PushedCommand],
) -> laravel::Result<Vec<Value>> {
    if pushed.is_empty() {
        return Ok(Vec::new());
    }

    store::insert(user_id, device, pushed).await?;

    for row in store::runnable(device).await? {
        // Another user's command on a shared device waits for that user's push.
        if row.user_id != user_id {
            break;
        }

        execute(commands, user, device, &row).await?;
    }

    let ids: Vec<&str> = pushed.iter().map(|command| command.id.as_str()).collect();
    let stored = store::find(&ids).await?;

    Ok(pushed
        .iter()
        .map(|command| result(command, stored.get(&command.id), user_id))
        .collect())
}

async fn execute(
    commands: &SyncCommands,
    user: &(dyn Any + Send + Sync),
    device: &str,
    row: &StoredCommand,
) -> laravel::Result<()> {
    let Some(handler) = commands.find(&row.name) else {
        let message = format!("No command is named {}.", row.name);
        return store::settle(
            &row.id,
            CommandStatus::Refused,
            Some(RejectionReason::Validation),
            Some(&message),
            None,
        )
        .await;
    };

    let command = Command {
        user,
        device,
        id: &row.id,
        seq: row.seq,
        name: &row.name,
        payload: &row.payload,
    };

    // A savepoint, so a refused command's writes roll back alone.
    match db::transaction(async |_| handler(command).await).await {
        Ok(result) => store::settle(&row.id, CommandStatus::Done, None, None, Some(&result)).await,
        Err(error) => {
            let (reason, message) = if let Some(refused) = error.downcast_ref::<CommandRefused>() {
                (refused.reason, refused.message.clone())
            } else if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
                (RejectionReason::Validation, invalid.to_string())
            } else {
                return Err(error);
            };

            store::settle(
                &row.id,
                CommandStatus::Refused,
                Some(reason),
                Some(&message),
                None,
            )
            .await
        }
    }
}

/// The wire result of one pushed command, from its stored row, so a resend answers as the first
/// send did.
fn result(command: &PushedCommand, row: Option<&StoredCommand>, user_id: &str) -> Value {
    let mut out = Map::new();
    out.insert("id".into(), Value::String(command.id.clone()));

    let Some(row) = row else {
        refused(
            &mut out,
            RejectionReason::Validation,
            Some(format!(
                "This device already sent another command with seq {}.",
                command.seq
            )),
        );
        return Value::Object(out);
    };

    if row.user_id != user_id {
        refused(&mut out, RejectionReason::OutOfScope, None);
        return Value::Object(out);
    }

    match row.status {
        CommandStatus::Pending => {
            out.insert("status".into(), wire(CommandStatus::Pending));
        }
        CommandStatus::Done => {
            out.insert("status".into(), wire(CommandStatus::Done));
            out.insert("result".into(), row.result.clone().unwrap_or(Value::Null));
        }
        CommandStatus::Refused => refused(
            &mut out,
            row.reason.expect("a refused row has a reason"),
            row.message.clone(),
        ),
    }

    Value::Object(out)
}

fn refused(out: &mut Map<String, Value>, reason: RejectionReason, message: Option<String>) {
    out.insert("status".into(), wire(CommandStatus::Refused));
    out.insert("reason".into(), wire(reason));
    if let Some(message) = message {
        out.insert("message".into(), Value::String(message));
    }
}

fn wire<T: serde::Serialize>(value: T) -> Value {
    serde_json::to_value(value).expect("an enum serializes to its wire value")
}
