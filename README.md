# offline-sync

An offline sync protocol for Laravel, with a conformance suite and two server implementations:

- `packages/laravel/`: the Laravel PHP server, published as `vitisstudio/laravel-offline-sync`
- `crates/laravel-rust/`: the Laravel Rust server, published as the crate `laravel-offline-sync`

Clients keep a local copy of the data, edit it with no signal, and sync later. The server merges changes field by field, so two people who edit different fields of one record both keep their changes.

The protocol document lives in `protocol/`. A server is correct when it passes the suite in `conformance/`.

Status: in development.
