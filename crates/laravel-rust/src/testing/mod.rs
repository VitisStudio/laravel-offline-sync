//! For a test build only: the gate of the seeding routes that conformance/README.md describes.
//! The module exists only with the `test-build` feature, so a release build without it cannot
//! serve them, whatever its environment says.

/// Whether this run serves the seeding routes: `OFFLINE_SYNC_TEST_BUILD` is on, and `APP_ENV` is
/// not `production`, which turns it off whatever the flag says.
#[must_use]
pub fn enabled() -> bool {
    let flag = std::env::var("OFFLINE_SYNC_TEST_BUILD").unwrap_or_default();

    std::env::var("APP_ENV").as_deref() != Ok("production")
        && matches!(
            flag.to_ascii_lowercase().as_str(),
            "1" | "true" | "on" | "yes"
        )
}
