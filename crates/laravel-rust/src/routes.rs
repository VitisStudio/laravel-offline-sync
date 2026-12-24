use laravel::routing::Router;

use crate::bootstrap::bootstrap;
use crate::groups::SyncGroupResolver;
use crate::load::load;
use crate::pull::pull;
use crate::push::push;

/// The sync routes, for the users that resolver `R` gives groups. Mount them behind the app's
/// auth middleware, which authenticates `R::User`:
///
/// ```ignore
/// routing.routes(|route| {
///     route
///         .middleware(Authenticate::via::<ApiTokens>())
///         .group(laravel_offline_sync::routes::<UserGroups>);
/// });
/// ```
pub fn routes<R: SyncGroupResolver>(route: &mut Router) {
    route.get("/sync/pull", pull::<R>);
    route.post("/sync/push", push::<R>);
    route.get("/sync/bootstrap", bootstrap::<R>);
    route.post("/sync/load", load::<R>);
}
