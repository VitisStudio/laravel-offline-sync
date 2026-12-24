//! The field merge of protocol.md, as the PHP package's `Merge\FieldMerge` decides it: each pushed
//! field against the version that last wrote it, with the field's policy settling a same-field
//! conflict. No decision uses a clock.

use crate::enums::{FieldPolicy, Outcome, RejectionReason};

/// What the merge decided for one pushed field, before the write gives it a version.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum FieldDecision {
    Applied,
    Merged,
    /// The server keeps its value, and the field still takes the record's new version.
    Overridden,
    Rejected(RejectionReason),
}

impl FieldDecision {
    /// Whether the pushed value is written.
    #[must_use]
    pub const fn writes(self) -> bool {
        matches!(self, Self::Applied | Self::Merged)
    }

    #[must_use]
    pub const fn outcome(self) -> Outcome {
        match self {
            Self::Applied => Outcome::Applied,
            Self::Merged => Outcome::Merged,
            Self::Overridden => Outcome::Overridden,
            Self::Rejected(_) => Outcome::Rejected,
        }
    }
}

/// An update's field, edited from version `base`, against the field's `current` version.
#[must_use]
pub const fn update(policy: FieldPolicy, base: i64, current: i64) -> FieldDecision {
    match policy {
        // The client sent a version that the server never gave out.
        _ if base > current => FieldDecision::Rejected(RejectionReason::Validation),
        FieldPolicy::Counter | FieldPolicy::ServerOwned => FieldDecision::Overridden,
        _ if base == current => FieldDecision::Applied,
        FieldPolicy::LastWriterWins => FieldDecision::Merged,
        FieldPolicy::Reject => FieldDecision::Rejected(RejectionReason::FieldConflict),
    }
}

/// A create's field, which has no base version.
#[must_use]
pub const fn create(policy: FieldPolicy) -> FieldDecision {
    match policy {
        FieldPolicy::Counter | FieldPolicy::ServerOwned => FieldDecision::Overridden,
        FieldPolicy::LastWriterWins | FieldPolicy::Reject => FieldDecision::Applied,
    }
}

#[cfg(test)]
mod tests {
    use super::{FieldDecision, create, update};
    use crate::enums::{FieldPolicy, RejectionReason};

    /// The table of the PHP package's tests/Feature/FieldMergeTest.php, with a base the server never
    /// gave out for every policy.
    #[test]
    fn decides_each_update_by_policy_and_by_the_base_against_the_current_version() {
        use FieldDecision::{Applied, Merged, Overridden, Rejected};
        use FieldPolicy::{Counter, LastWriterWins, Reject, ServerOwned};
        use RejectionReason::{FieldConflict, Validation};

        let table = [
            (LastWriterWins, 5, Applied),
            (LastWriterWins, 3, Merged),
            (LastWriterWins, 7, Rejected(Validation)),
            (Reject, 5, Applied),
            (Reject, 3, Rejected(FieldConflict)),
            (Reject, 7, Rejected(Validation)),
            (Counter, 5, Overridden),
            (Counter, 3, Overridden),
            (Counter, 7, Rejected(Validation)),
            (ServerOwned, 5, Overridden),
            (ServerOwned, 3, Overridden),
            (ServerOwned, 7, Rejected(Validation)),
        ];

        for (policy, base, decision) in table {
            assert_eq!(
                update(policy, base, 5),
                decision,
                "{policy:?} from base {base}"
            );
        }
    }

    #[test]
    fn applies_a_creates_field_unless_its_policy_keeps_the_server_value() {
        assert_eq!(create(FieldPolicy::LastWriterWins), FieldDecision::Applied);
        assert_eq!(create(FieldPolicy::Reject), FieldDecision::Applied);
        assert_eq!(create(FieldPolicy::Counter), FieldDecision::Overridden);
        assert_eq!(create(FieldPolicy::ServerOwned), FieldDecision::Overridden);
    }
}
