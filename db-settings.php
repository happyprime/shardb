<?php
/**
 * SharDB database settings.
 *
 * Copy this file to the folder that holds wp-config.php and edit the settings
 * below. Load it from wp-config.php after the DB_* constants:
 *
 *     require_once __DIR__ . '/db-settings.php';
 *
 * Define DATACENTER, if you set it, before that line. This file defines it
 * when it is missing, and a later define() warns.
 *
 * While $shardb_hash_length is unset, db.php loads core's wpdb and these
 * settings do nothing.
 *
 * All databases are on DB_HOST and use DB_USER and DB_PASSWORD. Replicas from
 * add_slave() are the exception. With $shardb_prefix = 'wpmu_' the databases
 * are:
 *
 *     wpmu_global          Network tables, and every table not named wp_<blog_id>_*.
 *     wpmu_00 ... wpmu_ff  Site tables, by the first $shardb_hash_length hex
 *                          characters of md5( blog_id ): 16, 256, or 4096 databases.
 *     wpmu_home            Site 1's tables, when $enable_home_db is true.
 *     wpmu_vip1 ...        Sites placed with add_vip_blog(), when $num_vipdbs > 0.
 *
 * Every one of these databases must exist before db.php is installed.
 *
 * @package SharDB
 */

/*
 * WP-CLI loads wp-config.php inside a method, where settings made before this file are
 * locals. Copy each one that is set to the global scope, then bind the names to the
 * globals so the settings below and db.php see the same values.
 */
$shardb_settings = array( 'shardb_hash_length', 'shardb_prefix', 'shardb_dataset', 'shardb_num_db', 'shardb_master_read', 'shardb_local_db', 'enable_home_db', 'num_vipdbs', 'slaves', 'db_servers', 'db_ds_parts', 'db_tables', 'vip_db' );
foreach ( array_intersect_key( get_defined_vars(), array_flip( $shardb_settings ) ) as $shardb_name => $shardb_value ) {
	if ( null !== $shardb_value ) {
		$GLOBALS[ $shardb_name ] = $shardb_value;
	}
}
unset( $shardb_settings, $shardb_name, $shardb_value );

// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- The settings below and db.php read these.
global $shardb_hash_length, $shardb_prefix, $shardb_dataset, $shardb_num_db, $shardb_master_read, $shardb_local_db, $enable_home_db, $num_vipdbs, $slaves, $db_servers, $db_ds_parts, $db_tables, $vip_db;

/*
 * Settings. Remove the comment markers around this block and edit it.

// Hex characters of md5( blog_id ) that choose a site's database: 1, 2, or 3.
$shardb_hash_length = 2;

// Database name before the hash. Also starts the global, home, and vip database names.
$shardb_prefix = 'wpmu_';

// Internal name for the set of site databases. Not a database name.
$shardb_dataset = 'shard';

// Optional. Put site 1's tables in {$shardb_prefix}home instead of a hashed database.
$enable_home_db = true;

// Optional. Number of vip databases, {$shardb_prefix}vip1 to vipN.
$num_vipdbs = 2;

// Optional. Read priority of the primary server when replicas exist. Lower is tried first. Default 1.
$shardb_master_read = 99;

// Optional. All servers are on the local network: probe replicas for 0.05 seconds instead of 0.2.
$shardb_local_db = true;

// Optional. Adds a replica of every site database: read priority, host, local network host, user, password.
add_slave( 1, 'replica.db.example.org', '', 'replica_user', 'replica_password' );

 */

/*
 * Tables. A table listed here lives in the named database, without $shardb_prefix.
 * Each table can be listed once. With $enable_home_db on a network converted from a
 * single site, list the main site's plugin tables here:
 *
 *     add_db_table( 'wp_misc', 'home' );
 *     add_db_table( 'wp_extra', 'vip1' );
 */

/*
 * VIP sites. Place a site in a vip database, or any other site database, by blog ID.
 * Site 1 goes to 'home' when $enable_home_db is true:
 *
 *     add_vip_blog( 24, 'vip2' );
 */

/*
 * Stop editing here unless your databases do not follow the layout above.
 */

if ( ! defined( 'DATACENTER' ) ) {
	// Name of this web server's datacenter. Servers in the same datacenter are tried first.
	define( 'DATACENTER', '' );
}

/**
 * Adds a read replica for every site database.
 *
 * @param int    $read     Read priority. Lower is tried first.
 * @param string $host     Host, with an optional :port.
 * @param string $lhost    Host on the local network. Empty to use $host.
 * @param string $user     Database user.
 * @param string $password Database password.
 * @return void
 */
function add_slave( $read, $host, $lhost = '', $user = DB_USER, $password = DB_PASSWORD ) {
	global $slaves;

	$slaves[] = array(
		'read'     => $read,
		'host'     => $host,
		'lhost'    => $lhost,
		'user'     => $user,
		'password' => $password,
	);
}

/**
 * Returns the hostname with .com replaced by .lan.
 *
 * Some networks map .lan names to local addresses. Not required.
 *
 * @param string $hostname Hostname.
 * @return string
 */
function localize_hostname( $hostname ) {
	return str_replace( '.com', '.lan', $hostname );
}

/**
 * Returns each hostname with .com replaced by .lan.
 *
 * @param string[] $hostnames Hostnames.
 * @return string[]
 */
function localize_hostnames( $hostnames ) {
	return array_map( 'localize_hostname', $hostnames );
}

/**
 * Adds a database server to a dataset partition.
 *
 * @param string $ds       Dataset: 'global', or the value of $shardb_dataset.
 * @param int    $part     Partition number within the dataset.
 * @param string $dc       Datacenter. Compared to DATACENTER.
 * @param int    $read     Read priority. 0 for no reads; else lower is tried first.
 * @param int    $write    Write priority. 0 for no writes; else lower is tried first.
 * @param string $host     Host, with an optional :port.
 * @param string $lhost    Host on the local network. Empty to use $host.
 * @param string $name     Database name.
 * @param string $user     Database user.
 * @param string $password Database password.
 * @return void
 */
function add_db_server( $ds, $part, $dc, $read, $write, $host, $lhost, $name, $user, $password ) {
	global $db_servers, $db_ds_parts;

	if ( empty( $lhost ) ) {
		$lhost = $host;
	}

	$db_servers[ $ds ][ $part ][] = array(
		'ds'       => $ds,
		'part'     => $part,
		'dc'       => $dc,
		'read'     => $read,
		'write'    => $write,
		'host'     => $host,
		'lhost'    => $lhost,
		'name'     => $name,
		'user'     => $user,
		'password' => $password,
	);

	$db_ds_parts[ $name ] = "{$ds}_{$part}";
}

/**
 * Maps a table to a database.
 *
 * @param string $table Table name, with the table prefix.
 * @param string $db    Database name without $shardb_prefix, such as 'home' or 'vip1'.
 * @return void
 */
function add_db_table( $table, $db ) {
	global $db_tables, $shardb_prefix;

	$db_tables[ $table ] = $shardb_prefix . $db;
}

/**
 * Maps a site to a database.
 *
 * @param int    $blog_id Site ID.
 * @param string $db      Database name without $shardb_prefix, such as 'home' or 'vip1'.
 * @return void
 */
function add_vip_blog( $blog_id, $db ) {
	global $vip_db, $shardb_prefix;

	$vip_db[ $blog_id ] = $shardb_prefix . $db;
}

/**
 * Adds the primary server and every replica for one site database.
 *
 * @param int    $part Partition number in $shardb_dataset.
 * @param string $name Database name.
 * @return void
 */
function shardb_add_partition_servers( $part, $name ) {
	global $shardb_dataset, $shardb_master_read, $slaves;

	add_db_server( $shardb_dataset, $part, '', $shardb_master_read, 1, DB_HOST, DB_HOST, $name, DB_USER, DB_PASSWORD );

	foreach ( (array) $slaves as $slave ) {
		add_db_server( $shardb_dataset, $part, '', $slave['read'], 0, $slave['host'], $slave['lhost'], $name, $slave['user'], $slave['password'] );
	}
}

/*
 * Servers for a custom layout. Each is a row of: dataset, partition, datacenter,
 * read priority, write priority, host, local host, database, user, password.
 *
 * add_db_server( 'global', 0, 'nyc', 1, 1, 'global.db.example.org:3306', 'global.db.example.lan:3306', 'wpmu_global', 'user', 'password' );
 */

add_db_server( 'global', 0, '', 1, 1, DB_HOST, DB_HOST, ( $shardb_prefix ?? '' ) . 'global', DB_USER, DB_PASSWORD );

if ( isset( $shardb_hash_length ) && $shardb_hash_length > 0 && $shardb_hash_length < 4 ) {
	$shardb_num_db = 1 << ( $shardb_hash_length * 4 );

	if ( empty( $slaves ) || ! isset( $shardb_master_read ) ) {
		$shardb_master_read = 1;
	}

	// Partitions 0 to $shardb_num_db - 1 hold the hashed databases.
	for ( $shardb_part = 0; $shardb_part < $shardb_num_db; $shardb_part++ ) {
		shardb_add_partition_servers( $shardb_part, $shardb_prefix . sprintf( '%0' . (int) $shardb_hash_length . 'x', $shardb_part ) );
	}

	// Partition $shardb_num_db is the home database. VIP database N is partition $shardb_num_db + N, whether or not home is on.
	if ( ! empty( $enable_home_db ) ) {
		shardb_add_partition_servers( $shardb_num_db, $shardb_prefix . 'home' );
	}

	for ( $shardb_part = 1; $shardb_part <= (int) ( $num_vipdbs ?? 0 ); $shardb_part++ ) {
		shardb_add_partition_servers( $shardb_num_db + $shardb_part, $shardb_prefix . 'vip' . $shardb_part );
	}

	unset( $shardb_part );
}

if ( ! empty( $enable_home_db ) ) {
	add_vip_blog( 1, 'home' );
}
