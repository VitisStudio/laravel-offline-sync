//! Commands: business actions that a device sends, run once each in the device's `seq` order, as
//! the PHP package's `Commands` namespace runs them.

pub(crate) mod rows;
pub(crate) mod run;
pub(crate) mod store;

use std::any::Any;
use std::fmt;
use std::future::Future;

use laravel::auth::Authenticatable;
use laravel::container::Registrar;
use serde_json::{Map, Value};

use crate::enums::RejectionReason;
use crate::pipes::pull::BoxFuture;

/// A business action that a device sends, such as a crew punch, registered by name with
/// `app.sync_commands().add::<Punch>("crew.punch")`. The container resolves the command for each
/// run, so register it as a service, such as with `#[singleton]`.
///
/// The server runs `authorize`, then `handle`, once per command id, in a savepoint of the push.
/// Either step refuses the command by returning a [`CommandRefused`], and a validation error from
/// `handle`, such as `Rules::validate(..)?`, refuses it with `validation`. Either way its writes roll
/// back. Any other error fails the whole push, and the device sends the command again on its next
/// push.
///
/// A payload with a NUL character never reaches the command. Postgres cannot store one, so the
/// server refuses the command with `validation` when it arrives and stores its payload with U+FFFD
/// in place of each NUL.
///
/// ```ignore
/// #[singleton]
/// pub struct Punch;
///
/// impl SyncCommand for Punch {
///     type User = User;
///
///     async fn authorize(&self, command: &Command<'_, User>) -> laravel::Result<bool> {
///         Ok(command.user.is_crew())
///     }
///
///     async fn handle(&self, command: &Command<'_, User>) -> laravel::Result<Value> {
///         Rules::new().field("crew_id", [Rule::required(), Rule::string()]).validate(command.payload).await?;
///         // ...
///         Ok(json!({ "punched": true }))
///     }
/// }
/// ```
pub trait SyncCommand: Send + Sync + 'static {
    /// The user of the routes' auth middleware.
    type User: Authenticatable;

    /// Whether the user may run this command. `false` refuses it as `business_rule`.
    fn authorize(
        &self,
        command: &Command<'_, Self::User>,
    ) -> impl Future<Output = laravel::Result<bool>> + Send;

    /// Runs the command and returns its result, any JSON value, which the device gets back.
    fn handle(
        &self,
        command: &Command<'_, Self::User>,
    ) -> impl Future<Output = laravel::Result<Value>> + Send;
}

/// One command as its steps see it.
pub struct Command<'a, U: ?Sized> {
    pub user: &'a U,
    pub device: &'a str,
    pub id: &'a str,
    pub seq: i64,
    pub name: &'a str,
    pub payload: &'a Map<String, Value>,
}

/// Returned from a command's `authorize` or `handle` step, as `Err(CommandRefused::..().into())`,
/// to refuse it. Its writes roll back. A command has no field conflicts, so there is no
/// `field_conflict` refusal.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CommandRefused {
    pub(crate) reason: RejectionReason,
    pub(crate) message: String,
}

impl CommandRefused {
    #[must_use]
    pub fn business_rule(message: impl Into<String>) -> Self {
        Self::new(RejectionReason::BusinessRule, message)
    }

    #[must_use]
    pub fn validation(message: impl Into<String>) -> Self {
        Self::new(RejectionReason::Validation, message)
    }

    #[must_use]
    pub fn deleted_on_server(message: impl Into<String>) -> Self {
        Self::new(RejectionReason::DeletedOnServer, message)
    }

    #[must_use]
    pub fn out_of_scope(message: impl Into<String>) -> Self {
        Self::new(RejectionReason::OutOfScope, message)
    }

    fn new(reason: RejectionReason, message: impl Into<String>) -> Self {
        Self {
            reason,
            message: message.into(),
        }
    }
}

impl fmt::Display for CommandRefused {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.message)
    }
}

impl std::error::Error for CommandRefused {}

/// The app's commands by name. Add each one in a provider or `with_services`:
/// `app.sync_commands().add::<Punch>("crew.punch")`.
#[derive(Default)]
pub struct SyncCommands {
    commands: Vec<(&'static str, ErasedCommand)>,
}

impl SyncCommands {
    /// Runs `C` for each pushed command named `name`.
    ///
    /// # Panics
    ///
    /// Panics when `name` is not a dotted lowercase name, which no push can send, or is taken.
    pub fn add<C: SyncCommand>(&mut self, name: &'static str) -> &mut Self {
        assert!(
            crate::push::request::is_command_name(name),
            "the command name {name:?} is not a dotted lowercase name, such as crew.punch"
        );
        assert!(
            self.find(name).is_none(),
            "the command name {name} is taken"
        );
        self.commands.push((name, erase::<C>()));

        self
    }

    pub(crate) fn find(&self, name: &str) -> Option<ErasedCommand> {
        self.commands
            .iter()
            .find(|(registered, _)| *registered == name)
            .map(|(_, command)| *command)
    }
}

pub trait RegistersSyncCommands {
    fn sync_commands(&mut self) -> &mut SyncCommands;
}

impl RegistersSyncCommands for Registrar {
    fn sync_commands(&mut self) -> &mut SyncCommands {
        self.builder()
    }
}

/// A command without its type, for the registry: it resolves `C`, then runs authorize and handle.
pub(crate) type ErasedCommand =
    for<'a> fn(Command<'a, dyn Any + Send + Sync>) -> BoxFuture<'a, Value>;

fn erase<C: SyncCommand>() -> ErasedCommand {
    |command| {
        Box::pin(async move {
            let user = command.user.downcast_ref::<C::User>().ok_or_else(|| {
                laravel::Error::msg(format!(
                    "the command {} takes a {} user, and the sync routes authenticate another type",
                    std::any::type_name::<C>(),
                    std::any::type_name::<C::User>(),
                ))
            })?;
            let command = Command {
                user,
                device: command.device,
                id: command.id,
                seq: command.seq,
                name: command.name,
                payload: command.payload,
            };
            let handler = laravel::resolve::<C>().await?;

            if !handler.authorize(&command).await? {
                return Err(CommandRefused::business_rule(format!(
                    "You may not run {}.",
                    command.name
                ))
                .into());
            }

            handler.handle(&command).await
        })
    }
}
