# offline-sync

An offline sync protocol for Laravel, with a conformance suite and two server implementations.

Clients keep a local copy of the data, edit it with no signal, and sync later. The server merges changes field by field, so two people who edit different fields of one record both keep their changes.

| Folder | Holds | Published as |
| --- | --- | --- |
| `protocol/` | The protocol document, JSON Schemas, example payloads, and the sync table DDL | Not published |
| `conformance/` | The conformance suite, which tests a server over HTTP | Not published |
| `packages/laravel/` | The Laravel PHP server | `vitisstudio/laravel-offline-sync`, from a read-only split repo |
| `crates/laravel-rust/` | The Laravel Rust server | The crate `laravel-offline-sync` |

Start with [`protocol/protocol.md`](protocol/protocol.md). A server is correct when it passes the suite in `conformance/`.

## Checks

The `CI` workflow runs these checks on every pull request. Run them locally from the repository root.

```sh
composer validate --strict
protocol/scripts/validate-examples
psql -v ON_ERROR_STOP=1 -1 -f protocol/sql/sync_tables.sql
```

`validate-examples` needs [uv](https://docs.astral.sh/uv/). The SQL check needs an empty Postgres 16 database. CI also loads `protocol/sql/mysql/sync_tables.sql` into MySQL 8.4 with `mysql < protocol/sql/mysql/sync_tables.sql`.

## Packages

The root `composer.json` has a Composer `path` repository for `packages/*`, so a `composer require` at the root resolves each package from its folder. The `Split` workflow copies `packages/laravel/` to its read-only repo on each merge to `main`, because Packagist reads `composer.json` from the root of a repo.

## Crates

`crates/laravel-rust/sql/sync_tables.sql` is a symlink to `protocol/sql/sync_tables.sql`. `cargo package` follows it and ships the file, so the published crate embeds the protocol's DDL with no copy to keep in step. Run the crate's checks from its folder against an empty Postgres 16 database:

```sh
cd crates/laravel-rust
cargo fmt --check && cargo clippy --all-targets -- -D warnings
DATABASE_URL=postgres://postgres@127.0.0.1/sync cargo test
DATABASE_URL=postgres://postgres@127.0.0.1/sync cargo run --example test_app -- migrate --force
DATABASE_URL=postgres://postgres@127.0.0.1/sync DB_MAX_CONNECTIONS=20 cargo run --example test_app -- sync:write-piles --writers 10 --saves 100
```

The tests need a user that may create databases: the version log tests each make one, because the triggers fire at commit and `#[laravel::test]` never commits. `tests/golden/triggers.sql` is the PHP package's trigger SQL for the test fixtures. Rewrite it with `php tests/golden/triggers.php > tests/golden/triggers.sql` when the PHP generator changes.

Status: in development. The crate creates the sync tables, and a synced model's trigger logs every write to it. Its routes come next.

## License

MIT. See [`LICENSE`](LICENSE).
