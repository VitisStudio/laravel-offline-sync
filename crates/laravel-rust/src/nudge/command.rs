use std::time::Duration;

use laravel::console::{Console, command};

use super::Nudger;

/// Broadcast SyncChanged to the users whose groups each commit changes, until stopped.
#[command("sync:nudge", long_running)]
pub async fn nudge_command(console: &mut Console) -> laravel::Result<u8> {
    let shutdown = console.trap_shutdown()?;
    let mut nudger = Nudger::new();

    console.info("Nudging devices after each sync commit. Stop with SIGTERM or Ctrl+C.");

    while !shutdown.is_requested() {
        match nudger.turn(Duration::from_secs(1)).await {
            Ok(0) => {}
            Ok(users) => console.verbose(format!(
                "{} nudged {users} users",
                laravel::now().strftime("%H:%M:%S%.3f")
            )),
            Err(error) => {
                console.warn(format!("Lost the database: {error} Reconnecting in 1 s."));
                laravel::report(error);
                laravel::task::select! {
                    () = tokio::time::sleep(Duration::from_secs(1)) => {}
                    () = shutdown.wait() => {}
                }
            }
        }
    }

    Ok(0)
}
