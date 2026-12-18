# Contributing

The tests run against real MySQL and MariaDB servers. With Docker you need nothing else: the
scripts install Composer dependencies in a `composer:2` container when `vendor/` is missing.

## Tests

```sh
bin/test.sh                                        # PHP 8.3, MySQL 8.4, WordPress 7.2
bin/test.sh --php 8.5 --db mariadb:13.1 --wp 6.9
bin/test.sh --testsuite unit                       # other arguments go to PHPUnit
bin/test.sh --filter ReconnectTest
```

`bin/test.sh` starts the database on port 3307 and runs PHPUnit in the official
`wordpress:<wp>-php<php>-apache` image, against the WordPress in that image.

```sh
bin/matrix.sh             # 4 combinations that cover every PHP, database, and WordPress version
bin/matrix.sh --all       # all 48
bin/smoke.sh              # a real multisite on SharDB, driven by WP-CLI
```

`bin/smoke.sh` takes the same `--php`, `--db`, and `--wp` options. It creates and deletes sites,
writes options and posts, pages a `WP_Query`, and runs `dbDelta()`, then checks as root where
each table and row landed.

To run PHPUnit against a server of your own:

```sh
composer install
SHARDB_TEST_DB_HOST=127.0.0.1:3306 SHARDB_TEST_ROOT_PASSWORD=secret vendor/bin/phpunit
```

Use a throwaway server. The suite connects as root, creates `shardb_test_*` databases and the
`shardb_app` and `shardb_read` users, kills and locks those users' connections, and sets
`max_connections` to 10 for a moment to fill the server.

| Variable | Default | Use |
| --- | --- | --- |
| `SHARDB_TEST_DB_HOST` | `127.0.0.1:3306` | Server for the tests, as `DB_HOST` would hold it. |
| `SHARDB_TEST_ROOT_PASSWORD` | `root` | Root password for setup and the server-side checks. |
| `SHARDB_TEST_SOCKET` | none | Server socket path. Without it the socket host tests skip. |
| `WP_CORE_DIR` | `vendor/roots/wordpress-no-content` | WordPress to load. |
| `SHARDB_TEST_DROPIN` | `db.php` | Another copy of the drop-in to test. |

What will bite:

- A PHP deprecation, notice, or warning fails the test that raised it. So does any output.
- Tests read server-wide counters such as `Connections` and `Questions`. Don't point two runs
  at one server.
- A process boots one SharDB layout. A test class that needs another layout, or defines a
  constant such as `MYSQL_CLIENT_FLAGS`, runs its tests in separate processes.

## Lint

```sh
composer lint                                                         # PHPCS, then PHPStan
docker run --rm -v "$PWD":/app -w /app composer:2 composer lint      # without local PHP
```

PHPCS uses the Happy Prime rules (WordPress standards and PHPCompatibilityWP) with a PHP 8.2
floor. PHPStan runs at level 6 against PHP 8.2.

## CI

`.github/workflows/ci.yml` runs on pushes to `trunk` and on pull requests: lint, PHPUnit for
every PHP, database, and WordPress combination, and the smoke test on MySQL and MariaDB. It
needs no secrets.
