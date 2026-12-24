# laravel-offline-sync

The Laravel PHP server for the offline sync protocol. Status: in development. This version creates the sync tables and nothing else.

Version 1 supports Postgres 16 only.

## Install

```sh
composer require vitisstudio/laravel-offline-sync
php artisan sync:install
```

`sync:install` publishes `config/offline-sync.php` and runs the migrations, which create the five sync tables that `protocol/sql/sync_tables.sql` defines. Running it again changes nothing.

## Tests

The tests need a Postgres 16 database named `sync`. `phpunit.xml` and `testbench.yaml` point at `postgres:postgres@127.0.0.1:5432`, and any `DB_*` environment variable overrides them.

```sh
composer update
vendor/bin/pest
vendor/bin/pint --test
```

The schema test loads `protocol/sql/sync_tables.sql` from the monorepo, so the tests run there and not in the split repo.

## License

MIT.
