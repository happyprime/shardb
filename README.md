# SharDB

SharDB is a database drop-in for large WordPress multisite networks. It spreads site tables across 16, 256, or 4096 databases, chosen by an md5 hash of the site ID, and keeps network tables in one global database.

`db.php` replaces `$wpdb` with `SharDB`, a subclass of core's `wpdb`. Each query goes to a database by the first table name in it:

- `wp_<blog_id>_*` goes to the site's database: the first 1, 2, or 3 hex characters of `md5( blog_id )` name it.
- Every other table (`wp_users`, `wp_blogs`, `wp_sitemeta`, plugin tables without a site ID) goes to the global database.

Optional extras: a `home` database for site 1, VIP databases for chosen sites, per-table mappings, and read replicas. SharDB opens one connection per database and read or write mode, and reuses it for the rest of the request.

SharDB is based on [HyperDB](https://wordpress.org/plugins/hyperdb/) by Automattic.

## Requirements

- PHP 8.2 or newer with mysqli.
- WordPress 6.9 or newer, as a multisite network.
- MySQL or MariaDB. The test suite runs against MySQL 8.0, 8.4, and 9.7 and MariaDB 11.8, 12.3, and 13.1.
- Every database must exist before `db.php` is installed. The sample settings put them all on `DB_HOST` with `DB_USER` and `DB_PASSWORD`.

## Install

1. Create the databases. With `$shardb_prefix = 'wpmu_'` and `$shardb_hash_length = 1`:

   ```sql
   CREATE DATABASE wpmu_global;
   CREATE DATABASE wpmu_0; -- and wpmu_1 to wpmu_f
   CREATE DATABASE wpmu_home; -- only with $enable_home_db
   CREATE DATABASE wpmu_vip1; -- one per VIP database
   ```

2. Copy `db-settings.php` to the folder that holds `wp-config.php` and edit the settings block at the top.
3. Load it from `wp-config.php` after the `DB_*` constants. Define `DATACENTER`, if you set it, before this line:

   ```php
   require_once __DIR__ . '/db-settings.php';
   ```

4. Put this folder in `wp-content/plugins/shardb/` and network activate "SharDB site admin utilities".
5. Go to Network Admin → Settings → SharDB Migration. Run **Migrate Global Tables**, then **Migrate Sites**. With `$enable_home_db` on, the tool stops after site 1 so you can review which tables it copied.
6. Copy `db.php` to `wp-content/db.php`. The migration screen goes away and the network Sites screen gains a "Dataset / Partition" column.

The migration tool copies; it never drops the source tables. Stop writes to the network while it runs: rows written after a table is copied stay behind in the old database. It reads each table into memory in one query, so a very large table needs a matching `memory_limit` or a copy made by other means.

To back out, delete `wp-content/db.php`. WordPress then reads the original database, without any writes made since `db.php` went in.

## Configuration

All settings live in `db-settings.php`.

| Setting | Meaning |
| --- | --- |
| `$shardb_hash_length` | 1, 2, or 3. Hex characters of `md5( blog_id )` that pick a site's database. Unset, SharDB stays off and core's `wpdb` loads. |
| `$shardb_prefix` | Database name before the hash. Also starts `global`, `home`, and `vipN`. |
| `$shardb_dataset` | Internal name for the set of site databases. |
| `$enable_home_db` | Puts site 1's tables in `{prefix}home`. Without it, site 1's tables stay in the global database. |
| `$num_vipdbs` | Number of `{prefix}vipN` databases. |
| `add_vip_blog( $blog_id, 'vip1' )` | Places a site in a named database. |
| `add_db_table( 'wp_table', 'home' )` | Places a table in a named database. |
| `add_slave( $read, $host, $lhost, $user, $password )` | Adds a read replica of every site database. |
| `$shardb_master_read` | Read priority of the primary when replicas exist. Lower is tried first. Default 1. |
| `$shardb_local_db` | All servers are on the local network: shortens the TCP probe before a replica connection from 0.2 to 0.05 seconds. |
| `DATACENTER` | Servers whose datacenter matches are tried first. |

For a layout the sample cannot express, call `add_db_server()` directly; the file shows the arguments. To give one server its own charset or collation, add `charset` and `collate` keys to its entry in `$db_servers` after `add_db_server()`. They override `DB_CHARSET` and `DB_COLLATE` for that server.

After a write to a database, later reads in the same request go to its primary, so a lagging replica cannot hide the write. Call `$wpdb->send_reads_to_masters()` to send every read to the primaries.

## Limits

SharDB routes on table names. Anything a table name cannot decide, it cannot decide either.

- Statements with no table name run on the global connection: `START TRANSACTION`, `COMMIT`, `ROLLBACK`, `SET`, `SELECT GET_LOCK()`. A transaction therefore does not cover site tables, and a lock taken this way is held on the global connection only.
- A query cannot join tables that live in different databases. Joining `wp_5_posts` to `wp_users` fails unless the query names each table with its database (`wpmu_c.wp_5_posts`) and both databases are on one server.
- `SHOW TABLES` with no `LIKE` pattern lists the global database only. Code that looks for a site's tables must use `SHOW TABLES LIKE 'wp\_5\_%'` or `information_schema` with the table name.
- A query is routed by the first table it names. A query that names tables from two sites goes to the first one's database.
- Before the first query, `$wpdb->charset` and `$wpdb->collate` hold `DB_CHARSET` and `DB_COLLATE` as written; `utf8` becomes `utf8mb4` when the first connection opens. `$wpdb->get_charset_collate()` opens a connection first, so use it to build `CREATE TABLE` statements.

## Upgrading to 3.0.0

- PHP 8.2 and WordPress 6.9 are the minimums.
- With `DB_CHARSET` set to `utf8`, connections use `utf8mb4`, as core does. Tables created from then on are `utf8mb4`. Existing tables keep their character set.
- A database that cannot be reached stops the request the way core does, through `dead_db()` and `wp-content/db-error.php`. Details go to the PHP error log, not the page. This applies in WP-CLI too: a command that hits an unreachable database exits with an error instead of carrying on.
- VIP sites move. 2.x sent every site placed with `add_vip_blog()` to partition `$shardb_num_db`: the home database with `$enable_home_db` on, else `vip1`. 3.0.0 sends each to the database `add_vip_blog()` names. Before upgrading, check which database holds each VIP site's tables, and move them if they are not in the one named.
- Your edited `db-settings.php` keeps working. Copy your settings into the new sample to get its fixes: replicas of VIP databases point at the VIP database, `$shardb_master_read` sets the primary's read priority, and settings stay global when WP-CLI loads `wp-config.php`. If you set `$shardb_master_read` with replicas, reads move to the replicas, as the setting always meant.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for the test suite and coding standards.

## Credits

Ron Rennick wrote SharDB. Luke Poland contributed the home and VIP databases. The query routing and server selection come from [HyperDB](https://wordpress.org/plugins/hyperdb/).

## License

GPLv2 or later. See [LICENSE](LICENSE).
