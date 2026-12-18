<?php
/**
 * SharDB: a wpdb drop-in that routes each query to a database by its table name.
 *
 * Settings come from db-settings.php. While $shardb_hash_length is unset, core's wpdb loads.
 *
 * @package SharDB
 */

// WordPress 6.1 and later load class-wpdb.php before the drop-in.
if ( ! class_exists( 'wpdb' ) ) {
	require_once ABSPATH . WPINC . '/class-wpdb.php';
}

global $shardb_hash_length;

if ( ! isset( $shardb_hash_length ) ) {
	$wpdb = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Setting $wpdb is what a db.php drop-in is for.
	return;
}

if ( is_multisite() ) :
	/**
	 * Routes each query to the database that holds its table, with one connection per
	 * dataset, partition, and read or write mode.
	 */
	class SharDB extends wpdb {

		/**
		 * Whether queries may run. close() clears it; db_connect() sets it again.
		 *
		 * @var bool
		 */
		public $ready = true;

		/**
		 * Whether db_connect() has yet to run its one-time setup.
		 *
		 * @var bool
		 */
		public $never_connected = true;

		/**
		 * Site table names: core's blog tables and old tables.
		 *
		 * @var string[]|false
		 */
		public $site_tables = false;

		/**
		 * Core's blog table names.
		 *
		 * @var string[]|false
		 */
		public $blog_tables = false;

		/**
		 * Every table name, global and site.
		 *
		 * @var string[]|false
		 */
		public $all_tables = false;

		/**
		 * Core's global table names without the multisite ones.
		 *
		 * @var string[]
		 */
		public $user_tables = array();

		/**
		 * Deprecated table name. Core's set_prefix() and set_blog_id() write it without declaring it.
		 *
		 * @var string|null
		 */
		public $categories;

		/**
		 * Deprecated table name. Core's set_prefix() and set_blog_id() write it without declaring it.
		 *
		 * @var string|null
		 */
		public $post2cat;

		/**
		 * Deprecated table name. Core's set_prefix() and set_blog_id() write it without declaring it.
		 *
		 * @var string|null
		 */
		public $link2cat;

		/**
		 * The handle the current query uses. Public here; protected in wpdb.
		 *
		 * @var mysqli|false|null
		 */
		public $dbh;

		/**
		 * Open handles keyed by "<dataset>_<partition>_r" or "_w", or "global_r" and "global_w".
		 * After a write, the read name holds the write handle.
		 *
		 * @var array<string, mysqli|false>
		 */
		public $dbhs = array();

		/**
		 * Servers by dataset and partition, from add_db_server(). A reference to the global $db_servers.
		 *
		 * @var array<string, array<int|string, list<array<string, mixed>>>>
		 */
		public $db_servers = array();

		/**
		 * Database names by table, from add_db_table(). A reference to the global $db_tables.
		 *
		 * @var array<string, string>
		 */
		public $db_tables = array();

		/**
		 * Whether to open persistent connections, with the p: host prefix.
		 *
		 * @var bool
		 */
		public $persistent = false;

		/**
		 * Open connections past which the least recently used one closes.
		 *
		 * @var int
		 */
		public $max_connections = 10;

		/**
		 * Whether every read goes to a primary. See send_reads_to_masters().
		 *
		 * @var bool
		 */
		public $srtm = false;

		/**
		 * User and host of each connection opened, with the seconds it took.
		 *
		 * @var list<array{0: string, 1: string}>
		 */
		public $db_connections = array();

		/**
		 * Names of the open handles, least recently used first.
		 *
		 * @var array<int, string>
		 */
		public $open_connections = array();

		/**
		 * Host of the connection the last query used.
		 *
		 * @var string|null
		 */
		public $current_host;

		/**
		 * Host by handle name.
		 *
		 * @var array<string, string>
		 */
		public $dbh2host = array();

		/**
		 * Host and database of the connection the last query used.
		 *
		 * @var array{server: string, db: string}|null
		 */
		public $last_used_server;

		/**
		 * Host and database by handle name.
		 *
		 * @var array<string, array{server: string, db: string}>
		 */
		public $used_servers = array();

		/**
		 * Write handle names that have taken a write in this request.
		 *
		 * @var array<string, true>
		 */
		public $written_servers = array();

		/**
		 * Table the last query routed on, or '' for none.
		 *
		 * @var string
		 */
		public $last_table = '';

		/**
		 * Result of the last TCP probe, for debugging.
		 *
		 * @var string|null
		 */
		public $tcp_responsive = null;

		/**
		 * How many wpdb::query() calls are running, so a query core runs inside one can tell.
		 *
		 * @var int
		 */
		protected $query_depth = 0;

		/**
		 * Whether init_charset() has run with a connection open.
		 *
		 * @var bool
		 */
		protected $charset_ready = false;

		/**
		 * Error number and message of the last failed connect.
		 *
		 * @var array{0: int, 1: string}
		 */
		protected $connect_error = array( 0, '' );

		/**
		 * Reads the server and table maps from db-settings.php and sets up the table lists.
		 *
		 * Opens no connection.
		 *
		 * @param string $dbuser     Database user.
		 * @param string $dbpassword Database password.
		 * @param string $dbname     Database name.
		 * @param string $dbhost     Database host.
		 */
		public function __construct(
			$dbuser,
			#[\SensitiveParameter]
			$dbpassword,
			$dbname,
			$dbhost
		) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY ) {
				$this->show_errors();
			}

			// Without a connection this gives DB_CHARSET as written. The first connection runs it
			// again, so core's determine_charset() can raise utf8 to utf8mb4.
			$this->init_charset();
			$this->is_mysql = true;

			if ( empty( $this->db_servers ) && isset( $GLOBALS['db_servers'] ) && is_array( $GLOBALS['db_servers'] ) ) {
				$this->db_servers =& $GLOBALS['db_servers'];
			}
			if ( empty( $this->db_tables ) && isset( $GLOBALS['db_tables'] ) && is_array( $GLOBALS['db_tables'] ) ) {
				$this->db_tables =& $GLOBALS['db_tables'];
			}
			if ( empty( $this->db_servers ) ) {
				$this->bail( 'No database servers have been set up.' );
			}
			$this->user_tables   = $this->global_tables;
			$this->global_tables = array_merge( $this->user_tables, $this->ms_global_tables );
			$this->blog_tables   = $this->tables;
			$this->site_tables   = array_merge( $this->blog_tables, $this->old_tables );
			$this->all_tables    = array_merge( $this->global_tables, $this->site_tables );
			$this->dbuser        = $dbuser;
			$this->dbpassword    = $dbpassword;
			$this->dbname        = $dbname;
			$this->dbhost        = $dbhost;
		}

		/**
		 * Finds the table a query is routed on.
		 *
		 * Core's parser handles most statements. SharDB adds leading comments, common table
		 * expressions, and information_schema lookups, which name the table in a literal.
		 *
		 * @param string $query The query.
		 * @return string A table name without quotes, or '' when the query names none.
		 */
		public function get_table_from_query( $query ) {
			$query = $this->strip_leading_comments( (string) $query );

			if ( preg_match( '/\bFROM\s+`?information_schema`?\s*\.\s*`?(?:tables|columns|statistics)\b/i', $query )
			&& preg_match( '/\btable_name`?\s*(?:=|LIKE)\s*([\'"])(.+?)\1/i', $query, $maybe ) ) {
				return rtrim( str_replace( '\\_', '_', $maybe[2] ), '%' );
			}

			if ( preg_match( '/^\s*WITH\s/i', $query ) ) {
				$query = preg_match( '/\bFROM\s+([0-9a-zA-Z$_.`-]+)/i', $query, $maybe ) ? $maybe[1] : '';
				return str_replace( '`', '', $query );
			}

			$table = parent::get_table_from_query( $query );

			return is_string( $table ) ? str_replace( array( '`', '"', "'" ), '', $table ) : '';
		}

		/**
		 * Removes comments and white space from the start of a query.
		 *
		 * @param string $query The query.
		 * @return string
		 */
		protected function strip_leading_comments( $query ) {
			return (string) preg_replace( '/^(?:\s+|\/\*.*?\*\/|(?:--(?=\s)|#)[^\n]*)*/s', '', $query );
		}

		/**
		 * Returns whether a query must go to a primary.
		 *
		 * SELECT, SHOW, DESCRIBE, and DESC read. Every other statement counts as a write.
		 *
		 * @param string $q The query.
		 * @return bool
		 */
		public function is_write_query( $q ) {
			$q = ltrim( $this->strip_leading_comments( (string) $q ), "\r\n\t (" );
			return ! preg_match( '/^(?:SELECT|SHOW|DESCRIBE|DESC)\b/i', $q );
		}

		/**
		 * Sends every later read to a primary, so a lagging replica cannot hide a write.
		 *
		 * @return void
		 */
		public function send_reads_to_masters() {
			$this->srtm = true;
		}

		/**
		 * Resolves a wp_<blog_id>_ table to its dataset and partition.
		 *
		 * The partition is the first $shardb_hash_length hex characters of md5( blog_id ), or
		 * the partition of the database add_vip_blog() names for the site.
		 *
		 * @param string $table Table name.
		 * @return array{dataset: string, hash: string, partition: int|float}|false False for a table that is not a site table.
		 */
		public function get_ds_part_from_table( $table ) {
			global $shardb_hash_length, $shardb_dataset, $vip_db, $db_ds_parts;

			$table = str_replace( '\\', '', $table );

			if ( ! str_starts_with( $table, $this->base_prefix )
			|| ! isset( $shardb_hash_length )
			|| ! preg_match( '/^' . $this->base_prefix . '([0-9]+)_/', $table, $matches ) ) {
				return false;
			}

			$dataset       = $shardb_dataset;
			$hash          = substr( md5( $matches[1] ), 0, (int) $shardb_hash_length );
			$partition     = hexdec( $hash );
			$table_blog_id = $matches[1];
			// $vip_db holds database names. Map the name to its partition as add_db_server() recorded it.
			if ( is_array( $vip_db ) && isset( $vip_db[ $table_blog_id ], $db_ds_parts[ $vip_db[ $table_blog_id ] ] )
			&& preg_match( '|^(.*)_(.*)$|', $db_ds_parts[ $vip_db[ $table_blog_id ] ], $match ) ) {
				$dataset   = $match[1];
				$partition = (int) $match[2];
			}
			return compact( 'dataset', 'hash', 'partition' );
		}

		/**
		 * Resolves a table mapped with add_db_table() to its dataset and partition.
		 *
		 * @param string $table Table name.
		 * @return array{dataset: string, partition: string}|false False for a table that is not mapped, or is mapped to a database with no server.
		 */
		public function get_partition_from_table( $table ) {
			global $db_ds_parts;
			if ( isset( $this->db_tables[ $table ], $db_ds_parts[ $this->db_tables[ $table ] ] ) && preg_match( '|^(.*)\_(.*)$|', $db_ds_parts[ $this->db_tables[ $table ] ], $match ) ) {
				return array(
					'dataset'   => $match[1],
					'partition' => $match[2],
				);
			}

			return false;
		}

		/**
		 * Returns the connection a query routes to, opening it if needed.
		 *
		 * Called with a bool or nothing, as core's check_connection() and setup code do, it
		 * makes sure some connection is open and returns a bool.
		 *
		 * @param string|bool $query The query to route, or core's $allow_bail flag.
		 * @return mysqli|bool The handle, or false after a failed connect. A bool for core's call shape.
		 */
		public function db_connect( $query = '' ) {

			global $shardb_local_db, $enable_home_db;

			if ( $this->never_connected ) {
				$this->never_connected = false;
				if ( $enable_home_db && defined( 'MULTISITE' ) ) {
					foreach ( $this->tables( 'site', true, 1 ) as $t ) {
						add_db_table( $t, 'home' );
					}
				}
				if ( empty( $this->db_tables ) && isset( $GLOBALS['db_tables'] ) && is_array( $GLOBALS['db_tables'] ) ) {
					$this->db_tables =& $GLOBALS['db_tables'];
				}
			}
			// Core calls db_connect( $allow_bail ) and expects a bool. Treat that as a request
			// for any working connection, and open the global read connection if there is none.
			if ( ! is_string( $query ) || '' === $query ) {
				$dbh = $this->is_resource( $this->dbh ) ? $this->dbh : $this->db_connect( 'SELECT 1' );
				if ( ! $this->is_resource( $dbh ) ) {
					return false;
				}
				$this->dbh   = $dbh;
				$this->ready = true;
				return true;
			}

			// These read the session state of the connection the previous query used.
			if ( $this->is_resource( $this->dbh )
			&& preg_match( '/^\s*SELECT\s+(?:FOUND_ROWS|LAST_INSERT_ID|ROW_COUNT)\s*\(\s*\)/i', $this->strip_leading_comments( $query ) ) ) {
				return $this->dbh;
			}

			$write            = $this->is_write_query( $query );
			$table            = $this->get_table_from_query( $query );
			$this->last_table = $table;
			$partition        = 0;

			$ds_part = $this->get_ds_part_from_table( $table );
			if ( ! $ds_part ) {
				$ds_part = $this->get_partition_from_table( $table );
			}
			if ( $ds_part ) {
				$dataset   = $ds_part['dataset'];
				$partition = $ds_part['partition'];
				$dbhname   = "{$dataset}_{$partition}";
			} else {
				$dataset = 'global';
				$dbhname = 'global';
			}
			// A query core runs inside wpdb::query() for the same dataset and partition uses the
			// outer query's handle. Opening the write handle there would close the read handle
			// the outer query is about to use.
			if ( $this->query_depth > 0 && $this->is_resource( $this->dbh ) ) {
				foreach ( array( '_r', '_w' ) as $mode ) {
					if ( isset( $this->dbhs[ $dbhname . $mode ] ) && $this->dbhs[ $dbhname . $mode ] === $this->dbh ) {
						return $this->dbh;
					}
				}
			}

			if ( $this->srtm || $write || array_key_exists( "{$dbhname}_w", $this->written_servers ) ) {
				$read_dbh  = $dbhname . '_r';
				$dbhname  .= '_w';
				$operation = 'write';
			} else {
				$dbhname  .= '_r';
				$operation = 'read';
			}

			if ( isset( $this->dbhs[ $dbhname ] ) && $this->is_resource( $this->dbhs[ $dbhname ] ) ) {
				// Move the name to the end of the list: the most recently used.
				$k = array_search( $dbhname, $this->open_connections, true );
				if ( false !== $k ) {
					unset( $this->open_connections[ $k ] );
					$this->open_connections[] = $dbhname;
				}

				if ( isset( $this->used_servers[ $dbhname ] ) ) {
					$this->last_used_server = $this->used_servers[ $dbhname ];
				}
				if ( isset( $this->dbh2host[ $dbhname ] ) ) {
					$this->current_host = $this->dbh2host[ $dbhname ];
				}
				return $this->dbhs[ $dbhname ];
			}

			if ( isset( $this->dbhs[ $dbhname ] ) ) {
				$this->disconnect( $dbhname );
			}

			if ( $write && defined( 'MASTER_DB_DEAD' ) ) {
				$this->bail( "We're updating the database, please try back in 5 minutes. If you are posting to your site please hit the refresh button on your browser in a few minutes to post the data again. It will be posted as soon as the database is back online again." );
			}

			// Group eligible servers by R (plus 10,000 if remote). Keys are doubled so a local
			// host can sort just ahead of its server with an integer key.
			$datacenter    = defined( 'DATACENTER' ) ? DATACENTER : '';
			$server_groups = array();
			$pool          = isset( $this->db_servers[ $dataset ][ $partition ] ) ? $this->db_servers[ $dataset ][ $partition ] : array();
			if ( ! $pool ) {
				error_log( sprintf( 'SharDB has no server for %s, table %s.', $dbhname, '' === $table ? '(none)' : $table ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Connection details go to the PHP error log, never the response.
			}
			foreach ( $pool as $server ) {
				// Priority for this operation. 0 means the server does not take it.
				$o = (int) $server[ $operation ];
				if ( ! $o ) {
					continue;
				}

				// A datacenter from the config can be a number; compare as strings.
				$local = (string) $server['dc'] === (string) $datacenter;
				if ( ! $local ) {
					$o += 10000;
				}

				// Try the local hostname first when connecting within the DC. add_db_server()
				// copies host into an empty lhost, so skip it when it is the same host.
				if ( $local && ! empty( $server['lhost'] ) && $server['lhost'] !== $server['host'] ) {
					$lserver                       = $server;
					$lserver['host']               = $lserver['lhost'];
					$server_groups[ $o * 2 - 1 ][] = $lserver;
				}

				$server_groups[ $o * 2 ][] = $server;
			}

			// Shuffle within a priority, then try the priorities in order.
			$servers = array();
			ksort( $server_groups );
			foreach ( $server_groups as $group ) {
				if ( count( $group ) > 1 ) {
					shuffle( $group );
				}
				$servers = array_merge( $servers, $group );
			}

			$max_server_index = count( $servers ) - 1;

			$connected = null;
			foreach ( $servers as $server_index => $server ) {
				$this->timer_start();

				// Probe a TCP host before connecting only when another server could take the
				// read instead. A socket or localhost connection has no TCP port to probe.
				$host_data = $this->parse_db_host( $server['host'] );
				$probe     = ! $write && $server_index < $max_server_index && $host_data
					&& null === $host_data[2] && 'localhost' !== strtolower( $host_data[0] );

				if ( $probe ) {
					$host = $host_data[3] ? '[' . $host_data[0] . ']' : $host_data[0];
					$port = $host_data[1] ? $host_data[1] : 3306;

					$mctime = 0.2;
					if ( $shardb_local_db || 'lan' === strtolower( substr( $host, -3 ) ) ) {
						$mctime = 0.05;
					}
				}

				if ( ! $probe || $this->check_tcp_responsiveness( $host, $port, $mctime ) ) {
					$this->dbhs[ $dbhname ] = $this->connect_server( $server );
				} else {
					$this->dbhs[ $dbhname ] = false;
				}

				if ( $this->is_resource( $this->dbhs[ $dbhname ] ) ) {

					$this->db_connections[]     = array( "{$server['user']}@{$server['host']}", number_format( ( $this->timer_stop() ), 7 ) );
					$this->current_host         = $server['host'];
					$this->dbh2host[ $dbhname ] = $server['host'];
					$this->open_connections[]   = $dbhname;
					$connected                  = $server;
					break;

				} else {

					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Connection details go to the PHP error log, never the response.
					error_log(
						sprintf(
							'SharDB could not connect to %s (database %s) for %s, table %s: %d %s',
							$server['host'],
							$server['name'],
							$dbhname,
							'' === $table ? '(none)' : $table,
							$this->connect_error[0],
							$this->connect_error[1]
						)
					);

				}
			}

			if ( null === $connected ) {
				unset( $this->dbhs[ $dbhname ] );
				return $this->connect_failed();
			}

			$this->set_up_connection( $this->dbhs[ $dbhname ], $connected );

			$this->last_used_server = array(
				'server' => $connected['host'],
				'db'     => $connected['name'],
			);

			$this->used_servers[ $dbhname ] = $this->last_used_server;

			// After a write, reads of this dataset and partition share the write handle, so they see the write.
			if ( $write ) {

				if ( isset( $this->dbhs[ $read_dbh ] ) && $this->dbhs[ $read_dbh ] !== $this->dbhs[ $dbhname ] ) {
					$this->disconnect( $read_dbh );
				}

				$this->dbhs[ $read_dbh ] = $this->dbhs[ $dbhname ];

				$this->written_servers[ $dbhname ] = true;
			}

			// Close the least recently used connections, never the one this query uses.
			foreach ( $this->open_connections as $name ) {
				if ( count( $this->open_connections ) <= $this->max_connections ) {
					break;
				}
				if ( ! isset( $this->dbhs[ $name ] ) || $this->dbhs[ $name ] !== $this->dbhs[ $dbhname ] ) {
					$this->disconnect( $name );
				}
			}
			return $this->dbhs[ $dbhname ];
		}

		/**
		 * Opens a connection to one server and selects its database.
		 *
		 * On failure, $connect_error holds the error number and message.
		 *
		 * @param array<string, mixed> $server A server entry from add_db_server().
		 * @return mysqli|false
		 */
		protected function connect_server( $server ) {
			// PHP 8.1 and later throw on connection and query errors by default. wpdb expects false.
			mysqli_report( MYSQLI_REPORT_OFF );

			$host_data = $this->parse_db_host( $server['host'] );
			if ( ! $host_data ) {
				$this->connect_error = array( 0, 'Could not parse the host.' );
				return false;
			}
			list( $host, $port, $socket, $is_ipv6 ) = $host_data;

			// mysqlnd needs an IPv6 address in brackets; libmysqlclient does not.
			if ( $is_ipv6 && extension_loaded( 'mysqlnd' ) ) {
				$host = "[$host]";
			}
			if ( $this->persistent ) {
				$host = 'p:' . $host;
			}

			$dbh   = mysqli_init();
			$flags = defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- connect_errno is checked below and the caller logs it.
			@mysqli_real_connect( $dbh, $host, $server['user'], $server['password'], null, $port, $socket, $flags );
			if ( $dbh->connect_errno ) {
				$this->connect_error = array( $dbh->connect_errno, $dbh->connect_error );
				return false;
			}

			if ( ! mysqli_select_db( $dbh, $server['name'] ) ) {
				$this->connect_error = array( mysqli_errno( $dbh ), mysqli_error( $dbh ) );
				mysqli_close( $dbh );
				return false;
			}

			return $dbh;
		}

		/**
		 * Stops the request after no server would take a connection.
		 *
		 * The details are in the error log. The message is generic so that no host name or
		 * text from the query reaches the response. Outside WordPress, where dead_db() does
		 * not exist, the caller gets false and an empty result.
		 *
		 * @return false
		 */
		protected function connect_failed() {
			$this->flush();
			$this->insert_id  = 0;
			$this->last_error = 'Error establishing a database connection.';
			$this->bail( $this->last_error, 'db_connect_fail' );

			if ( function_exists( 'dead_db' ) ) {
				dead_db();
			}

			return false;
		}

		/**
		 * Sets the charset, collation, and SQL mode on a new connection.
		 *
		 * A charset or collate key in the server entry wins over the global value.
		 *
		 * @param mysqli               $dbh    The new connection.
		 * @param array<string, mixed> $server A server entry from add_db_server().
		 * @return void
		 */
		protected function set_up_connection( $dbh, $server ) {
			// Core's charset and SQL mode helpers read $this->dbh.
			$current   = $this->dbh;
			$this->dbh = $dbh;

			if ( ! $this->charset_ready ) {
				$this->init_charset();
				$this->charset_ready = true;
			}

			$charset = empty( $server['charset'] ) ? $this->charset : $server['charset'];
			if ( ! empty( $server['collate'] ) ) {
				$collate = $server['collate'];
			} elseif ( ! empty( $server['charset'] ) ) {
				$collate = '';
			} else {
				$collate = $this->collate;
			}

			$this->set_charset( $dbh, $charset, $collate );
			$this->set_sql_mode();

			$this->dbh = $current;
		}

		/**
		 * Checks whether a value is an open mysqli connection.
		 *
		 * A killed connection still counts as open here; wpdb::query() finds it by error 2006
		 * and calls check_connection(). A closed one does not.
		 *
		 * @param mixed $link The value to check.
		 * @return bool
		 */
		public function is_resource( $link ) {
			if ( ! $link instanceof mysqli ) {
				return false;
			}

			try {
				return (bool) $link->thread_id;
			} catch ( Error $e ) {
				// "mysqli object is already closed".
				return false;
			}
		}

		/**
		 * Replaces the current connection when it has gone away.
		 *
		 * Core's wpdb::query() calls this after error 2006 and runs the query again if it returns
		 * true. The new connection serves the same dataset, partition, and mode as the last
		 * query. If no server takes it, connect_failed() stops the request.
		 *
		 * @param bool $allow_bail Not used. A failed reconnect always stops the request.
		 * @return bool Whether a working connection is in place.
		 */
		public function check_connection( $allow_bail = true ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Matches wpdb::check_connection().
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The handle can be dead; the result is checked.
			if ( $this->is_resource( $this->dbh ) && false !== @mysqli_query( $this->dbh, 'DO 1' ) ) {
				return true;
			}

			if ( $this->dbh instanceof mysqli ) {
				$names = array_keys( $this->dbhs, $this->dbh, true );
				if ( $names ) {
					$this->disconnect( $names[0] );
				}
			}
			$this->dbh = null;

			$query = is_string( $this->last_query ) && '' !== $this->last_query ? $this->last_query : 'SELECT 1';
			$dbh   = $this->db_connect( $query );
			if ( ! $this->is_resource( $dbh ) ) {
				return false;
			}

			$this->dbh = $dbh;
			return true;
		}

		/**
		 * Closes every open connection.
		 *
		 * As in core, later queries fail until db_connect() runs again.
		 *
		 * @return bool Whether any connection was closed.
		 */
		public function close() {
			$closed = false;
			foreach ( array_keys( $this->dbhs ) as $name ) {
				if ( isset( $this->dbhs[ $name ] ) ) {
					$closed = $this->is_resource( $this->dbhs[ $name ] ) || $closed;
					$this->disconnect( $name );
				}
			}

			$this->dbh = null;
			if ( $closed ) {
				$this->ready = false;
			}

			return $closed;
		}

		/**
		 * Escapes a string with the current connection, or the global read connection.
		 *
		 * The string is data, never a query: it must not reach the router.
		 *
		 * @param string $data The string to escape.
		 * @return string
		 */
		public function _real_escape( $data ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Overrides wpdb::_real_escape().
			if ( ! $this->is_resource( $this->dbh ) ) {
				$dbh = $this->db_connect( 'SELECT 1' );
				if ( $this->is_resource( $dbh ) ) {
					$this->dbh = $dbh;
				}
			}

			return parent::_real_escape( $data );
		}

		/**
		 * Returns the charset and collation clause for CREATE TABLE.
		 *
		 * Core raises utf8 to utf8mb4 only once a connection is open. Before that, this opens
		 * the global read connection, so the clause is the same before and after the first query.
		 *
		 * @return string
		 */
		public function get_charset_collate() {
			if ( ! $this->charset_ready ) {
				$this->db_connect( 'SELECT 1' );
			}

			return parent::get_charset_collate();
		}

		/**
		 * Returns the server version string, opening the global read connection if needed.
		 *
		 * Core's version reads $this->dbh, which is null before the first query and throws a
		 * TypeError from mysqli_get_server_info().
		 *
		 * @return string The version string, or '' if no connection could be opened.
		 */
		public function db_server_info() {
			$dbh = $this->is_resource( $this->dbh ) ? $this->dbh : $this->db_connect( 'SELECT 1' );

			return $this->is_resource( $dbh ) ? mysqli_get_server_info( $dbh ) : '';
		}

		/**
		 * Closes a connection and forgets every name that points to it.
		 *
		 * @param string $dbhname A handle name such as "global_r".
		 * @return void
		 */
		public function disconnect( $dbhname ) {
			$dbh   = isset( $this->dbhs[ $dbhname ] ) ? $this->dbhs[ $dbhname ] : null;
			$names = array( $dbhname );

			// A read name can share the write handle. Drop every name for this handle, so none
			// is left pointing at a closed mysqli object, which throws when used.
			if ( $dbh instanceof mysqli ) {
				$names = array_unique( array_merge( $names, array_keys( $this->dbhs, $dbh, true ) ) );
				if ( $this->dbh === $dbh ) {
					$this->dbh = null;
				}
			}

			foreach ( $names as $name ) {
				unset( $this->dbhs[ $name ] );
				$k = array_search( $name, $this->open_connections, true );
				if ( false !== $k ) {
					unset( $this->open_connections[ $k ] );
				}
			}

			if ( $this->is_resource( $dbh ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Closing a connection the server already dropped can warn; it is closed either way.
				@mysqli_close( $dbh );
			}
		}

		/**
		 * Routes a query to its database and runs it.
		 *
		 * @param string $query The query.
		 * @return int|bool As wpdb::query(): rows affected or selected, true for DDL, false on error.
		 */
		public function query( $query ) {
			if ( ! $this->ready ) {
				return parent::query( $query );
			}

			// Route on the query as filtered. wpdb::query() would apply the filter a second
			// time, so it runs with the filter detached; see query_unfiltered().
			$query = apply_filters( 'query', $query );
			if ( ! $query ) {
				$this->insert_id = 0;
				return false;
			}

			// Core runs queries of its own inside wpdb::query(), such as SHOW FULL COLUMNS or
			// SELECT CONVERT() to check a value's charset. Those may route to another handle,
			// so the outer query must get its own handle back before it runs.
			$outer_dbh = $this->dbh;
			$nested    = $this->query_depth > 0;

			$this->dbh = $this->db_connect( $query );

			if ( ! $this->is_resource( $this->dbh ) ) {
				if ( $nested ) {
					$this->dbh = $outer_dbh;
				}
				return false;
			}

			$result = $this->query_unfiltered( $query );

			if ( $nested ) {
				$this->dbh = $outer_dbh;
			}

			return $result;
		}

		/**
		 * Runs wpdb::query() with the query filter detached.
		 *
		 * Core's own queries inside wpdb::query() come back through query() while the filter
		 * is detached, so only callbacks added in that time apply to them. The one core adds
		 * there, remove_placeholder_escape(), is added again by prepare() when missing.
		 *
		 * @param string $query The filtered query.
		 * @return int|bool
		 */
		protected function query_unfiltered( $query ) {
			global $wp_filter;

			$hook = isset( $wp_filter['query'] ) ? $wp_filter['query'] : null;
			unset( $wp_filter['query'] );
			++$this->query_depth;

			try {
				return parent::query( $query );
			} finally {
				--$this->query_depth;
				if ( null !== $hook ) {
					$wp_filter['query'] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the hook detached above.
				}
			}
		}

		/**
		 * Returns whether a TCP port accepts a connection within a timeout.
		 *
		 * @param string $host          Host name or address. An IPv6 address is in brackets.
		 * @param int    $port          Port.
		 * @param float  $float_timeout Seconds to wait.
		 * @return bool
		 */
		public function check_tcp_responsiveness( $host, $port, $float_timeout ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- A TCP probe, not a file. A refused probe warns; the result is checked.
			$socket = @fsockopen( $host, $port, $errno, $errstr, $float_timeout );
			if ( false === $socket ) {
				$this->tcp_responsive = "false [ > $float_timeout] ($errno) '$errstr'";
				return false;
			}
			fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the probe socket.
			$this->tcp_responsive = 'true';
			return true;
		}

		/**
		 * Sets the base table prefix, and the table names when asked.
		 *
		 * @param string $prefix          Base table prefix.
		 * @param bool   $set_table_names Whether to set the table name properties.
		 * @return string|WP_Error The previous base prefix, or an error for a prefix with invalid characters.
		 */
		public function set_prefix( $prefix, $set_table_names = true ) {

			if ( preg_match( '|[^a-z0-9_]|i', $prefix ) ) {
				return new WP_Error( 'invalid_db_prefix', 'Invalid database prefix' );
			}

			$old_prefix = '';
			if ( isset( $this->base_prefix ) ) {
				$old_prefix = $this->base_prefix;
			}

			$this->base_prefix = $prefix;

			if ( $set_table_names ) {
				if ( empty( $this->blogid ) ) {
					$scope = 'global';
				} else {
					$scope = 'all';
				}

				$this->prefix = $this->get_blog_prefix();

				foreach ( $this->tables( $scope ) as $table => $prefixed_table ) {
					$this->$table = $prefixed_table;
				}
			}
			return $old_prefix;
		}

		/**
		 * Sets the site whose table names the table properties hold.
		 *
		 * @param int $blog_id Site ID.
		 * @param int $site_id Network ID. 0 keeps the current one.
		 * @return int The previous site ID.
		 */
		public function set_blog_id( $blog_id, $site_id = 0 ) {
			if ( ! empty( $site_id ) ) {
				$this->siteid = $site_id;
			}

			$old_blog_id  = $this->blogid;
			$this->blogid = $blog_id;

			$this->prefix = $this->get_blog_prefix();

			foreach ( $this->tables( 'site' ) as $table => $prefixed_table ) {
				$this->$table = $prefixed_table;
			}

			return $old_blog_id;
		}
		/**
		 * Returns table names for a scope, with the prefix for a site when asked.
		 *
		 * @param string $scope   'all', 'blog', 'global', 'ms_global', 'old', 'site', or 'user'.
		 * @param bool   $prefix  Whether to add the table prefix.
		 * @param int    $blog_id Site ID for the prefix. 0 for the current site.
		 * @return string[] Table names, keyed by name without prefix when prefixed.
		 */
		public function tables( $scope = 'all', $prefix = true, $blog_id = 0 ) {
			$key = $scope . '_tables';
			if ( ! isset( $this->$key ) ) {
				return array();
			}

			$tables = $this->$key;

			if ( ! $prefix ) {
				return $tables;
			}

			if ( ! $blog_id ) {
				$blog_id = $this->blogid;
			}

			$blog_prefix = $this->get_blog_prefix( $blog_id );
			$pre_tables  = array();

			foreach ( $tables as $table ) {
				if ( in_array( $table, $this->global_tables, true ) ) {
					$pre_tables[ $table ] = $this->base_prefix . $table;
				} else {
					$pre_tables[ $table ] = $blog_prefix . $table;
				}
			}

			if ( isset( $pre_tables['users'] ) ) {
				if ( defined( 'CUSTOM_USER_TABLE' ) ) {
					$pre_tables['users'] = CUSTOM_USER_TABLE;
				}
				if ( defined( 'CUSTOM_USER_META_TABLE' ) ) {
					$pre_tables['usermeta'] = CUSTOM_USER_META_TABLE;
				}
			}
			return $pre_tables;
		}
	} // class SharDB

	$wpdb = new SharDB( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Setting $wpdb is what a db.php drop-in is for.
endif;
