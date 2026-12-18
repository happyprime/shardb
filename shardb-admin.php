<?php
/**
 * Plugin Name:       SharDB site admin utilities
 * Plugin URI:        https://github.com/happyprime/shardb
 * Description:       A Multi-database plugin for WordPress networks
 * Version:           3.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Ron Rennick
 * Author URI:        http://ronandandrea.com/
 * Network:           true
 * Text Domain:       shardb
 * Update URI:        https://github.com/happyprime/shardb
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 *
 * @package SharDB
 */

/*
 * Copyright: (C) 2009 Ron Rennick, All rights reserved.
 * Contributions by Luke Poland copyright: (C) 2009 Luke Poland, All rights reserved.
 */

/**
 * Returns the dataset, database hash, and partition that hold a site's tables.
 *
 * @param int $blog_id Site ID.
 * @return array{dataset: string, hash: string, partition: int}|false False when SharDB is not configured.
 */
function shardb_get_ds_part_from_blog_id( $blog_id ) {
	global $shardb_hash_length, $shardb_dataset, $vip_db, $shardb_prefix, $enable_home_db, $db_ds_parts;

	if ( ! $enable_home_db && $blog_id < 2 && defined( 'MULTISITE' ) ) {
		$dataset   = 'global';
		$hash      = 'global';
		$partition = 0;
	} elseif ( isset( $shardb_hash_length ) ) {
		$dataset   = $shardb_dataset;
		$hash      = substr( md5( (string) $blog_id ), 0, (int) $shardb_hash_length );
		$partition = (int) hexdec( $hash );

		// VIP blog check, by Luke Poland.
		if ( is_array( $vip_db ) && isset( $vip_db[ $blog_id ], $db_ds_parts[ $vip_db[ $blog_id ] ] ) ) {
			$ds_part   = explode( '_', $db_ds_parts[ $vip_db[ $blog_id ] ] );
			$partition = (int) array_pop( $ds_part );
			$hash      = str_replace( (string) $shardb_prefix, '', $vip_db[ $blog_id ] );
		}
	} else {
		return false;
	}

	return compact( 'dataset', 'hash', 'partition' );
}

/**
 * Adds the dataset and database column to the network Sites screen.
 *
 * @param string[] $columns Column labels by name.
 * @return string[]
 */
function shardb_blog_columns( $columns ) {
	if ( class_exists( 'SharDB' ) && current_user_can( 'manage_network' ) ) {
		$columns['shardb'] = __( 'Dataset / Partition', 'shardb' );
	}

	return $columns;
}
add_filter( 'wpmu_blogs_columns', 'shardb_blog_columns' );

/**
 * Prints a site's dataset and database name in the SharDB column.
 *
 * @param string $column  Column name.
 * @param int    $blog_id Site ID.
 * @return void
 */
function shardb_blog_field( $column, $blog_id ) {
	global $db_servers;

	if ( 'shardb' !== $column ) {
		return;
	}

	$ds_part = shardb_get_ds_part_from_blog_id( $blog_id );
	if ( ! $ds_part ) {
		return;
	}

	$name = $db_servers[ $ds_part['dataset'] ][ $ds_part['partition'] ][0]['name'] ?? '';

	echo esc_html( $ds_part['dataset'] . ' / ' . $name );
}
add_action( 'manage_sites_custom_column', 'shardb_blog_field', 10, 2 );

/**
 * Returns the requested migration step: 'migrate', 'global', or 'show'.
 *
 * @return string
 */
function shardb_migrate_action() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked in shardb_migrate_check_request().
	$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : 'show';

	return in_array( $action, array( 'migrate', 'global' ), true ) ? $action : 'show';
}

/**
 * Stops a request for the migration screen without the capability, or a migration step without a valid nonce.
 *
 * @return void
 */
function shardb_migrate_check_request() {
	if ( ! current_user_can( 'manage_network' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'shardb' ), 403 );
	}

	if ( 'show' !== shardb_migrate_action() ) {
		check_admin_referer( 'shardb_migrate' );
	}
}

/**
 * Renders the migration screen and runs the requested step.
 *
 * @return void
 */
function shardb_migrate() {
	global $wpdb, $shardb_hash_length, $shardb_dataset, $shardb_prefix, $enable_home_db;

	if ( ! current_user_can( 'manage_network' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'shardb' ), 403 );
	}

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'SharDB Migration', 'shardb' ) . '</h1>';

	if ( empty( $shardb_hash_length ) || empty( $shardb_dataset ) || empty( $shardb_prefix ) ) {
		echo '<div class="error"><p><strong>' . esc_html__( 'Error:', 'shardb' ) . '</strong> ';
		printf(
			/* translators: 1: PHP statement, 2: file name. */
			esc_html__( 'You must configure your database settings by adding %1$s to your %2$s for the migration process to work', 'shardb' ),
			'<code>' . esc_html( "require_once __DIR__ . '/db-settings.php';" ) . '</code>',
			'<code>wp-config.php</code>'
		);
		echo '</p></div></div>';
		return;
	}

	$action     = shardb_migrate_action();
	$url        = add_query_arg(
		array(
			'page'     => 'shardb_migrate',
			'_wpnonce' => wp_create_nonce( 'shardb_migrate' ),
		),
		network_admin_url( 'settings.php' )
	);
	$start_url  = add_query_arg( 'action', 'migrate', $url );
	$global_url = add_query_arg( 'action', 'global', $url );

	switch ( $action ) {
		case 'migrate':
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked in shardb_migrate_check_request().
			$next = isset( $_GET['next'] ) ? absint( $_GET['next'] ) : 0;
			if ( ! $next && ! $enable_home_db && defined( 'MULTISITE' ) ) {
				$next = 1;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A one-time admin task reads the live site list.
			$sites = $wpdb->get_col( $wpdb->prepare( "SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id ASC LIMIT %d, 5", $next ) );
			if ( empty( $sites ) ) {
				echo '<p>' . esc_html__( 'All done!', 'shardb' ) . '</p>';
				break;
			}

			$errors = array();
			$count  = 0;
			echo '<ul>';
			foreach ( $sites as $site ) {
				++$count;
				$siteurl = get_blog_option( $site, 'siteurl' );
				if ( empty( $siteurl ) ) {
					continue;
				}

				$errors = shardb_migrate_site_tables( $site, $siteurl, $wpdb, $shardb_prefix );
				if ( ! empty( $errors ) ) {
					foreach ( $errors as $e ) {
						echo '<li><strong>' . esc_html( $e ) . '</strong></li>';
					}
					break;
				}
			}
			echo '</ul>';

			$next_url = add_query_arg( 'next', $next + $count, $start_url );

			if ( empty( $errors ) ) {
				?>
				<p><?php esc_html_e( 'If your browser doesn’t start loading the next page automatically, click this link:', 'shardb' ); ?> <a class="button" href="<?php echo esc_url( $next_url ); ?>"><?php esc_html_e( 'Next Sites', 'shardb' ); ?></a></p>
				<script>
				setTimeout( function () { location.href = <?php echo wp_json_encode( esc_url_raw( $next_url ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON string. ?>; }, 1000 );
				</script>
				<?php
			} else {
				echo '<p>' . esc_html__( 'Please review the messages above before continuing!', 'shardb' ) . ' <a class="button" href="' . esc_url( $next_url ) . '">' . esc_html__( 'Next Sites', 'shardb' ) . '</a></p>';
			}
			break;
		case 'global':
			$errors = shardb_migrate_global_tables( $wpdb );
			if ( ! empty( $errors ) ) {
				echo '<ul>';
				foreach ( $errors as $e ) {
					echo '<li><strong>' . esc_html( $e ) . '</strong></li>';
				}
				echo '</ul>';
				break;
			}
			// Fall through to show the buttons again.
		case 'show':
		default:
			?>
			<p><?php esc_html_e( 'You can migrate all the database tables on your network through this page. It works by calling the migrate script for each site automatically.', 'shardb' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( $global_url ); ?>"><?php esc_html_e( 'Migrate Global Tables', 'shardb' ); ?></a>
			<a class="button" href="<?php echo esc_url( $start_url ); ?>"><?php esc_html_e( 'Migrate Sites', 'shardb' ); ?></a></p>
			<?php
			break;
	}
	echo '</div>';
}

/**
 * Adds the migration screen under Network Admin > Settings while db.php is not installed.
 *
 * @return void
 */
function add_shardb_migrate_page() {
	if ( class_exists( 'SharDB' ) || ! is_multisite() ) {
		return;
	}

	$hook = add_submenu_page( 'settings.php', __( 'SharDB Migration', 'shardb' ), __( 'SharDB Migration', 'shardb' ), 'manage_network', 'shardb_migrate', 'shardb_migrate' );
	if ( $hook ) {
		add_action( 'load-' . $hook, 'shardb_migrate_check_request' );
	}
}
add_action( 'network_admin_menu', 'add_shardb_migrate_page' );

/**
 * Returns a connection to a database on DB_HOST, or null when the database cannot be selected.
 *
 * @param string $db_name Database name.
 * @return wpdb|null
 */
function shardb_migration_db( $db_name ) {
	static $dbs = array();

	if ( ! isset( $dbs[ $db_name ] ) ) {
		$dbs[ $db_name ] = new wpdb( DB_USER, DB_PASSWORD, $db_name, DB_HOST );
	}

	return $dbs[ $db_name ]->ready ? $dbs[ $db_name ] : null;
}

/**
 * Copies a table's definition and rows to another database.
 *
 * Loads every row of the table into memory.
 *
 * @param wpdb   $source Source connection.
 * @param wpdb   $target Target connection.
 * @param string $table  Table name.
 * @return string Result for display.
 */
function shardb_copy_table( $source, $target, $table ) {
	$create = $source->get_row( $source->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
	if ( empty( $create[1] ) || false === $target->query( $create[1] ) ) {
		return __( 'was not copied', 'shardb' );
	}

	$failed = 0;
	$rows   = $source->get_results( $source->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );
	foreach ( (array) $rows as $row ) {
		if ( false === $target->insert( $table, $row ) ) {
			++$failed;
		}
	}

	if ( $failed ) {
		/* translators: %d: number of rows. */
		return sprintf( _n( 'copied, but %d row failed', 'copied, but %d rows failed', $failed, 'shardb' ), $failed );
	}

	return __( 'copied', 'shardb' );
}

/**
 * Prints one table's migration result.
 *
 * @param string $table   Table name.
 * @param string $result  Result from shardb_copy_table(), or 'already exists'.
 * @param bool   $copied  Whether a copy was attempted.
 * @param string $db_name Target database name.
 * @return void
 */
function shardb_print_table_result( $table, $result, $copied, $db_name ) {
	printf(
		'<li>%1$s <strong>%2$s</strong> %3$s <strong>%4$s</strong></li>',
		esc_html( $table ),
		esc_html( $result ),
		esc_html( $copied ? _x( 'to', 'copied to a database', 'shardb' ) : _x( 'in', 'exists in a database', 'shardb' ) ),
		esc_html( $db_name )
	);
}

/**
 * Copies a site's tables to its SharDB database.
 *
 * Skips tables that already exist in the target. For site 1, copies only its blog
 * tables and tables mapped with add_db_table().
 *
 * @param int    $blog_id       Site ID.
 * @param string $siteurl       Site URL, for display.
 * @param wpdb   $source_object Connection to the current database.
 * @param string $shard_prefix  Value of $shardb_prefix.
 * @param bool   $display       Whether to print progress.
 * @return string[] Errors.
 */
function shardb_migrate_site_tables( $blog_id, $siteurl, $source_object, $shard_prefix, $display = true ) {
	global $db_tables;

	$errors = array();
	if ( ! is_object( $source_object ) || ! is_callable( array( $source_object, 'get_blog_prefix' ) ) ) {
		$errors[] = __( 'Source database object does not exist', 'shardb' );
		return $errors;
	}

	$ds_part = shardb_get_ds_part_from_blog_id( $blog_id );
	if ( ! $ds_part ) {
		$errors[] = __( 'SharDB is not configured.', 'shardb' );
		return $errors;
	}

	$db_name = $shard_prefix . $ds_part['hash'];
	$target  = shardb_migration_db( $db_name );
	if ( ! $target ) {
		/* translators: %s: database name. */
		$errors[] = sprintf( __( 'Could not select the database %s.', 'shardb' ), $db_name );
		return $errors;
	}

	$is_main_site = 1 === (int) $blog_id && defined( 'MULTISITE' );
	$query        = $source_object->prepare( 'SHOW TABLES LIKE %s', $source_object->esc_like( $source_object->get_blog_prefix( $blog_id ) ) . '%' );

	if ( $display ) {
		echo '<li><h4>(' . esc_html( (string) $blog_id ) . ') ' . esc_html( $siteurl ) . '</h4>';
	}

	$site_tables = $source_object->get_col( $query );
	if ( ! empty( $site_tables ) ) {
		if ( $display ) {
			echo "<ul>\n";
		}

		$new_tables    = $target->get_col( $query );
		$blog_tables   = $is_main_site ? $source_object->tables( 'blog', true, 1 ) : array();
		$global_tables = $is_main_site ? $source_object->tables( 'global', true, 1 ) : array();
		$site_pattern  = '/^' . preg_quote( $source_object->base_prefix, '/' ) . '([0-9]+)_/';

		foreach ( $site_tables as $t ) {
			$table_db     = $db_name;
			$table_target = $target;
			$exists       = in_array( $t, $new_tables, true );

			// Site 1 shares the base prefix with global tables and other sites' tables.
			if ( $is_main_site ) {
				if ( ! empty( $db_tables[ $t ] ) ) {
					$table_db     = $db_tables[ $t ];
					$table_target = shardb_migration_db( $table_db );
					if ( ! $table_target ) {
						/* translators: %s: database name. */
						$errors[] = sprintf( __( 'Could not select the database %s.', 'shardb' ), $table_db );
						continue;
					}
				} elseif ( ! in_array( $t, $blog_tables, true ) ) {
					if ( $display && ! in_array( $t, $global_tables, true ) && ! preg_match( $site_pattern, $t ) ) {
						echo '<li>' . esc_html( $t ) . ' <strong>' . esc_html__( 'was not copied', 'shardb' ) . '</strong></li>';
					}
					continue;
				}
				$exists = in_array( $t, $table_target->get_col( $table_target->prepare( 'SHOW TABLES LIKE %s', $table_target->esc_like( $t ) ) ), true );
			}

			$result = $exists ? __( 'already exists', 'shardb' ) : shardb_copy_table( $source_object, $table_target, $t );
			if ( $display ) {
				shardb_print_table_result( $t, $result, ! $exists, $table_db );
			}
		}

		if ( $display ) {
			echo '</ul>';
		}
	}

	if ( $display ) {
		echo '</li>';
	}

	if ( empty( $errors ) && $is_main_site ) {
		$errors[] = __( 'Please review the tables copied for the main site before proceeding', 'shardb' );
	}

	return $errors;
}

/**
 * Copies the network's global tables to the SharDB global database.
 *
 * Skips tables that already exist in the target, tables named for a site ID, and,
 * with the home database on, site 1's blog tables.
 *
 * @param wpdb $source_object Connection to the current database.
 * @param bool $display       Whether to print progress.
 * @return string[] Errors.
 */
function shardb_migrate_global_tables( $source_object, $display = true ) {
	global $db_servers, $enable_home_db;

	if ( empty( $db_servers['global'][0] ) ) {
		return array();
	}

	$db_server = current( $db_servers['global'][0] );
	$prefix    = $source_object->base_prefix;
	$tables    = $source_object->get_col( $source_object->prepare( 'SHOW TABLES LIKE %s', $source_object->esc_like( $prefix ) . '%' ) );
	$tables    = preg_grep( '/^' . preg_quote( $prefix, '/' ) . '[0-9]+_/', (array) $tables, PREG_GREP_INVERT );

	$errors = array();
	if ( empty( $tables ) ) {
		return $errors;
	}

	$global = shardb_migration_db( $db_server['name'] );
	if ( ! $global ) {
		/* translators: %s: database name. */
		$errors[] = sprintf( __( 'Could not select the database %s.', 'shardb' ), $db_server['name'] );
		return $errors;
	}

	$new_tables  = $global->get_col( 'SHOW TABLES' );
	$blog_tables = array();
	if ( $enable_home_db && defined( 'MULTISITE' ) ) {
		$blog_tables = $source_object->tables( 'blog', true, 1 );
	}

	if ( $display ) {
		echo '<h4>' . esc_html__( 'Global Tables', 'shardb' ) . "</h4><ul>\n";
	}

	foreach ( $tables as $t ) {
		if ( in_array( $t, $blog_tables, true ) ) {
			continue;
		}

		$exists = in_array( $t, $new_tables, true );
		$result = $exists ? __( 'already exists', 'shardb' ) : shardb_copy_table( $source_object, $global, $t );
		if ( $display ) {
			shardb_print_table_result( $t, $result, ! $exists, $db_server['name'] );
		}
	}

	if ( $display ) {
		echo '</ul>';
	}

	return $errors;
}
