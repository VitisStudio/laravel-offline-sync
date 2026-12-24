//! The fixed sets of values that protocol.md's Enums section lists, each sent as its snake-case
//! wire value.

use laravel::prelude::Enum;
use serde::{Deserialize, Serialize};

/// How the server merges a pushed value of one field.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum FieldPolicy {
    /// The last write to reach the server wins, not the last write made on a device.
    LastWriterWins,
    Reject,
    Counter,
    ServerOwned,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Outcome {
    Applied,
    Merged,
    Overridden,
    Rejected,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum RejectionReason {
    BusinessRule,
    Validation,
    FieldConflict,
    DeletedOnServer,
    OutOfScope,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ChangeOperation {
    Create,
    Update,
    Delete,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum CommandStatus {
    Pending,
    Done,
    Refused,
}

/// How clients load a synced model.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum LoadStrategy {
    Instant,
    Lazy,
    Partial,
    OnRequest,
}
