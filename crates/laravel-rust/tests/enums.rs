//! The same check as the PHP package's tests/Feature/EnumsTest.php: each enum sends exactly the
//! wire values that protocol.md's Enums section lists.

use laravel_offline_sync::{
    ChangeOperation, CommandStatus, FieldPolicy, LoadStrategy, Outcome, RejectionReason,
};

/// The `| `Case` | `wire_value` |` rows under "### `<name>`" in the Enums section of protocol.md.
fn protocol_enum(name: &str) -> Vec<(String, String)> {
    let protocol = include_str!("../../../protocol/protocol.md");
    let enums = &protocol[protocol
        .find("\n## Enums\n")
        .expect("protocol.md has an Enums section")..];
    let heading = format!("\n### `{name}`\n");
    let section = &enums[enums
        .find(&heading)
        .unwrap_or_else(|| panic!("no section for {name}"))
        + heading.len()..];
    let section = &section[..section.find("\n#").unwrap_or(section.len())];

    section
        .lines()
        .filter_map(|line| {
            let cells: Vec<&str> = line
                .strip_prefix("| `")?
                .strip_suffix("` |")?
                .split("` | `")
                .collect();
            match cells[..] {
                [case, wire] => Some((case.to_owned(), wire.to_owned())),
                _ => None,
            }
        })
        .collect()
}

/// Each case of the enum with its serde wire value. The match fails to compile when a case is
/// left out.
macro_rules! cases {
    ($enum:ident: $($case:ident),+ $(,)?) => {{
        let _every_case = |value: $enum| match value { $($enum::$case => ()),+ };
        vec![$((stringify!($case).to_owned(), serde_json::to_value($enum::$case).unwrap().as_str().unwrap().to_owned())),+]
    }};
}

#[test]
fn each_enum_sends_exactly_the_wire_values_that_protocol_md_lists() {
    let enums = [
        (
            "FieldPolicy",
            cases!(FieldPolicy: LastWriterWins, Reject, Counter, ServerOwned),
        ),
        (
            "Outcome",
            cases!(Outcome: Applied, Merged, Overridden, Rejected),
        ),
        (
            "RejectionReason",
            cases!(RejectionReason: BusinessRule, Validation, FieldConflict, DeletedOnServer, OutOfScope),
        ),
        (
            "ChangeOperation",
            cases!(ChangeOperation: Create, Update, Delete),
        ),
        (
            "CommandStatus",
            cases!(CommandStatus: Pending, Done, Refused),
        ),
        (
            "LoadStrategy",
            cases!(LoadStrategy: Instant, Lazy, Partial, OnRequest),
        ),
    ];

    for (name, cases) in enums {
        let protocol = protocol_enum(name);
        assert!(
            !protocol.is_empty(),
            "protocol.md lists no values for {name}"
        );
        assert_eq!(cases, protocol, "{name}");
    }
}

#[test]
fn a_wire_value_parses_back_to_its_case() {
    assert_eq!(
        serde_json::from_str::<FieldPolicy>("\"last_writer_wins\"").unwrap(),
        FieldPolicy::LastWriterWins
    );
    assert_eq!(
        serde_json::from_str::<LoadStrategy>("\"on_request\"").unwrap(),
        LoadStrategy::OnRequest
    );
    assert!(serde_json::from_str::<Outcome>("\"Applied\"").is_err());
}
