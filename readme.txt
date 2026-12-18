=== SharDB ===
Contributors: wpmuguru
Tags: database, sharding, multisite, network, mysql
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 3.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Spreads a multisite network's site tables across many databases, chosen by an md5 hash of the site ID.

== Description ==

SharDB is a database drop-in for large WordPress multisite networks. It keeps network tables in one global database and puts each site's tables in one of 16, 256, or 4096 databases, named by the first 1, 2, or 3 hex characters of `md5( blog_id )`.

`db.php` replaces `$wpdb` with `SharDB`, a subclass of core's `wpdb`. Each query goes to a database by the first table name in it. `wp_<blog_id>_*` tables go to the site's database; every other table goes to the global database. Plugins that use `$wpdb` work without changes, within the limits below.

Optional extras: a `home` database for site 1, VIP databases for chosen sites, per-table mappings, and read replicas. Luke Poland contributed the home and VIP databases.

SharDB is based on [HyperDB](https://wordpress.org/plugins/hyperdb/) by Automattic.

The admin plugin adds a "Dataset / Partition" column to the network Sites screen, and a one-time migration screen that copies existing tables into the new databases.

= Limits =

SharDB routes on table names.

* Statements with no table name run on the global connection: `START TRANSACTION`, `COMMIT`, `ROLLBACK`, `SET`, `SELECT GET_LOCK()`. A transaction does not cover site tables.
* A query cannot join tables that live in different databases, unless it names each table with its database and both databases are on one server. Joining `wp_5_posts` to `wp_users` fails.
* `SHOW TABLES` with no `LIKE` pattern lists the global database only.
* A query that names tables from two sites goes to the first one's database.

Development and tests: see `CONTRIBUTING.md` in the [source repository](https://github.com/happyprime/shardb).

== Installation ==

Requires PHP 8.2 with mysqli and WordPress 6.9 multisite. Tested with MySQL 8.0, 8.4, and 9.7 and MariaDB 11.8, 12.3, and 13.1.

1. Create the databases: `{prefix}global`, one per hash value (`{prefix}0` to `{prefix}f` for a hash length of 1), `{prefix}home` if you enable it, and `{prefix}vip1` to `vipN`.
2. Copy `db-settings.php` to the folder that holds `wp-config.php` and edit the settings block at the top.
3. In `wp-config.php`, after the `DB_*` constants, add `require_once __DIR__ . '/db-settings.php';`. Define `DATACENTER`, if you set it, before this line.
4. Put the plugin in `wp-content/plugins/shardb/` and network activate "SharDB site admin utilities".
5. In Network Admin → Settings → SharDB Migration, run Migrate Global Tables, then Migrate Sites. Stop writes to the network while it runs. The tool copies tables and never drops the originals.
6. Copy `db.php` to `wp-content/db.php`.

To back out, delete `wp-content/db.php`. WordPress then reads the original database, without any writes made since.

== Screenshots ==

1. The network Sites screen with the Dataset / Partition column.

== Changelog ==

= 3.0.0 =
* Requires PHP 8.2 and WordPress 6.9. Runs without notices on PHP 8.2 to 8.5.
* Upgrade note: with `DB_CHARSET` set to `utf8`, connections use `utf8mb4`, as core does. Tables created from then on are `utf8mb4`; existing tables keep their character set.
* Connections are reused for the request. No extra statements are sent per query.
* SQL mode is normalized on each connection, as core does.
* A database that cannot be reached stops the request the way core does, instead of printing the error and continuing, in WP-CLI too. Details go to the PHP error log.
* Upgrade note: a site placed with `add_vip_blog()` goes to the database it names. 2.x sent every such site to partition `$shardb_num_db`: the home database, or `vip1` without one. Check where each VIP site's tables are before upgrading.
* `get_charset_collate()` returns the final charset and collation before the first query.
* Escaping no longer routes the escaped text as a query, and works before the first query.
* A dropped connection is reopened and the query retried once.
* Routing covers `information_schema` lookups and multi-table `DELETE`.
* Removes `BPDB`, the database class for the bbPress 1.x forums that BuddyPress dropped in 3.0.
* `SHOW` and `DESCRIBE` count as reads, so core's column charset check no longer sends a site's later reads to the primary.
* db-settings.php: replicas of VIP databases point at the VIP database; `$shardb_master_read` sets the primary's read priority as documented; settings stay global when WP-CLI loads wp-config.php; no warnings when optional settings are left out; `DATACENTER` is defined only when missing. Copy your settings into the new sample to get these fixes.
* Admin plugin: migration links carry a nonce; output is escaped; the migration screen reports databases it cannot select and rows that fail to copy.

= 2.8.1 =
* Fix MySQL FOUND_ROWS() support used for pagination.
* Fix warnings.

= 2.8 =
* Add PHP7 support.
* Fix warnings.
* Test with WP 4.8

= 2.7.7 =
* Fixed button URLs in the migration screen.
* Test with WP 3.6

= 2.7.6 =
* Fixed notices issued by PHP 5.4.
* Added 3.3.X support.
* Added support for BuddyPress 1.5 forums.
* Dropped support for pre 3.2 WordPress.

= 2.7.5 =
* Added 3.1.X support.
* Migration script.

= 2.7.4 =
* Added 3.0.X support.
* Fixed warning.

= 2.7.3 =
* Added 2.9.1.1 comment meta support.

= 2.7.2 =
* Added dataset / partition to site admin blogs screen.

= 2.7.1 =
* Original version.

== Upgrade Notice ==

= 3.0.0 =
Requires PHP 8.2 and WordPress 6.9. New tables are utf8mb4 when DB_CHARSET is utf8. VIP sites go to the database add_vip_blog() names: check where their tables are first. A failed connection ends WP-CLI commands.
