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

`validate-examples` needs [uv](https://docs.astral.sh/uv/). The SQL check needs an empty Postgres 16 database.

## Packages

The root `composer.json` has a Composer `path` repository for `packages/*`, so a `composer require` at the root resolves each package from its folder. The `Split` workflow copies `packages/laravel/` to its read-only repo on each merge to `main`, because Packagist reads `composer.json` from the root of a repo.

Status: in development. `conformance/`, `packages/laravel/`, and `crates/laravel-rust/` do not exist yet.

## License

MIT. See [`LICENSE`](LICENSE).
