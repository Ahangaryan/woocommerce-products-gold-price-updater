<?php
/**
 * Database layer — custom tables, migrations, locking.
 *
 * Two custom tables (logs, sync history) because high-volume rows never
 * belong in wp_options. Locking uses a MySQL GET_LOCK which is atomic and
 * self-releasing (session death frees it) with an explicit timeout as a
 * second line of defense.
 *
 * @package GoldPriceUpdater
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

final class GPU_DB {

	const LOCK_NAME   = 'gpu_sync_lock';
	const LOCK_RETRIES = 3;

	/**
	 * @return string Fully-qualified logs table name.
	 */
	public static function logs_table() {
		global $wpdb;

		return $wpdb->prefix . 'gpu_logs';
	}

	/**
	 * @return string Fully-qualified sync history table name.
	 */
	public static function history_table() {
		global $wpdb;

		return $wpdb->prefix . 'gpu_sync_history';
	}

	/**
	 * Charset/collation fragment for CREATE TABLE.
	 *
	 * @return string
	 */
	private static function charset() {
		global $wpdb;

		return $wpdb->get_charset_collate();
	}

	/**
	 * Create / migrate the custom tables. Runs on activation and when the
	 * stored GPU_DB_VERSION is older than the code's version (never on
	 * normal page loads).
	 *
	 * @return void
	 */
	public static function migrate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$logs  = self::logs_table();
		$hist  = self::history_table();
		$queue = $wpdb->prefix . 'gpu_queue';
		$cs    = self::charset();

		dbDelta(
			"CREATE TABLE {$logs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				level VARCHAR(10) NOT NULL DEFAULT 'info',
				event VARCHAR(64) NOT NULL DEFAULT '',
				message TEXT NOT NULL,
				context LONGTEXT NULL,
				create_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY level (level),
				KEY create_at (create_at)
			) {$cs};"
		);		dbDelta(
				"CREATE TABLE {$queue} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				sync_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				claimed_at BIGINT UNSIGNED NULL,
				finished_at BIGINT UNSIGNED NULL,
				PRIMARY KEY (id),
				KEY sync_id (sync_id),
				KEY status (status),
				KEY product_id (product_id)
			) {$cs};"
		);

		dbDelta(
				"CREATE TABLE {$hist} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				started_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
				finished_at BIGINT UNSIGNED NULL,
				source VARCHAR(20) NOT NULL DEFAULT 'api',
				gold_price DECIMAL(20, 4) NULL,
				buffer_amount DECIMAL(20, 4) NULL DEFAULT 0,
				effective_price DECIMAL(20, 4) NULL,
				products_total INT UNSIGNED NOT NULL DEFAULT 0,
				products_updated INT UNSIGNED NOT NULL DEFAULT 0,
				products_skipped INT UNSIGNED NOT NULL DEFAULT 0,
				errors INT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'running',
				message TEXT NULL,
				PRIMARY KEY (id),
				KEY started_at (started_at),
				KEY status (status)
			) {$cs};"
		);

		update_option( 'gpu_db_version', GPU_DB_VERSION, false );
	}

	/**
	 * True when the tables exist and are current.
	 *
	 * @return bool
	 */
	public static function is_current() {
		return (int) get_option( 'gpu_db_version', 0 ) >= GPU_DB_VERSION;
	}

	// ------------------------------------------------------------------ lock

	/**
	 * Acquire the cross-process sync lock (atomic, self-releasing).
	 *
	 * @param int $timeout Auto-release after this many seconds (crash guard).
	 *
	 * @return bool True when the lock was acquired.
	 */
	public static function acquire_lock( $timeout = 300 ) {
		global $wpdb;

		for ( $i = 0; $i < self::LOCK_RETRIES; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$result = $wpdb->get_var(
				$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::LOCK_NAME, 0 )
			);
			if ( 1 === (int) $result ) {
				// Remember when we took it so a crashed process's lock can be
				// reclaimed after the timeout.
				set_transient( 'gpu_lock_taken_at', time(), max( 60, (int) $timeout ) );

				return true;
			}

			// Lock held — is it stale (crashed process)?
			$taken = (int) get_transient( 'gpu_lock_taken_at' );
			if ( $taken > 0 && ( time() - $taken ) > $timeout ) {
				self::release_lock( true );
				continue; // Retry the acquisition once the stale lock is dropped.
			}

			return false;
		}

		return false;
	}

	/**
	 * Release the sync lock.
	 *
	 * @param bool $force Also clear the taken_at marker (stale reclaim).
	 *
	 * @return void
	 */
	public static function release_lock( $force = false ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK_NAME ) );
		delete_transient( 'gpu_lock_taken_at' );

		if ( $force ) {
			// RELEASE_LOCK only works in the owning session; for stale locks
			// from crashed processes we rely on the timeout marker so the next
			// acquire attempt re-issues GET_LOCK after the session is gone.
			delete_transient( 'gpu_lock_taken_at' );
		}
	}

	/**
	 * Whether a sync is currently running (best-effort, for the dashboard).
	 *
	 * @return bool
	 */
	public static function is_locked() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->get_var(
			$wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', self::LOCK_NAME )
		);

		return ! empty( $result );
	}

	/**
	 * Detailed lock state for the dashboard / diagnostics.
	 *
	 * @return array{held: bool, connection_id: int, taken_at: int, age: int, timeout: int, stale: bool}
	 */
	public static function lock_status() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$conn = $wpdb->get_var(
			$wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', self::LOCK_NAME )
		);

		$held     = ! empty( $conn );
		$taken    = (int) get_transient( 'gpu_lock_taken_at' );
		$timeout  = max( 60, (int) GPU_Settings::get_setting( 'lock_timeout', 300 ) );
		$age      = ( $taken > 0 ) ? ( time() - $taken ) : 0;
		$stale    = $held && $taken > 0 && $age > $timeout;

		return array(
			'held'           => $held,
			'connection_id'  => $held ? (int) $conn : 0,
			'taken_at'       => $taken,
			'age'            => $age,
			'timeout'        => $timeout,
			'stale'          => $stale,
		);
	}

	/**
	 * Force-release a stale lock by killing the holding connection (best
	 * effort) and clearing the taken_at marker. Only effective when the lock
	 * is actually stale; returns false otherwise.
	 *
	 * @param bool $force Ignore the staleness check (admin override).
	 *
	 * @return bool True when a release was attempted.
	 */
	public static function force_release_lock( $force = false ) {
		$info = self::lock_status();

		if ( ! $info['held'] ) {
			delete_transient( 'gpu_lock_taken_at' );
			return true;
		}

		if ( ! $force && ! $info['stale'] ) {
			return false;
		}

		// Kill the holding connection so GET_LOCK is released cross-session.
		if ( $info['connection_id'] > 0 ) {
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb = $GLOBALS['wpdb'];
				$wpdb->query( 'KILL ' . (int) $info['connection_id'] );
			} catch ( \Throwable $e ) {
				// Ignore — killing may fail on shared hosting; fall through.
			}
		}

		self::release_lock( true );

		return true;
	}

	// ---------------------------------------------------------------- history

	/**
	 * Start a sync-history row and return its id.
	 *
	 * @param string $source api|manual|cron.
	 *
	 * @return int
	 */
	public static function history_start( $source ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::history_table(),
			array(
				'started_at' => time(),
				'source'     => sanitize_key( $source ),
				'status'     => 'running',
			),
			array( '%d', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Finish a sync-history row.
	 *
	 * @param int                  $id
	 * @param array<string, mixed> $data gold_price, buffer_amount, effective_price,
	 *                                   products_total, products_updated, products_skipped,
	 *                                   errors, status, message.
	 *
	 * @return void
	 */
	public static function history_finish( $id, array $data ) {
		global $wpdb;

		if ( $id <= 0 ) {
			return;
		}

		$map = array(
			'gold_price'       => '%f',
			'buffer_amount'    => '%f',
			'effective_price'  => '%f',
			'products_total'   => '%d',
			'products_updated' => '%d',
			'products_skipped' => '%d',
			'errors'           => '%d',
			'status'           => '%s',
			'message'          => '%s',
		);

		$payload = array( 'finished_at' => time() );
		$format  = array( '%d' );
		foreach ( $map as $key => $fmt ) {
			if ( array_key_exists( $key, $data ) ) {
				$payload[ $key ] = $data[ $key ];
				$format[]        = $fmt;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::history_table(), $payload, array( 'id' => (int) $id ), $format, array( '%d' ) );
	}

	/**
	 * Most recent history rows for the admin page.
	 *
	 * @param int $limit
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function history_recent( $limit = 20 ) {
		global $wpdb;
		$table = self::history_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Last finished sync row (for the dashboard).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function history_last() {
		global $wpdb;
		$table = self::history_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE status != 'running' ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/**
	 * Delete one history row (used to drop the running placeholder row of a
	 * no-change poll).
	 *
	 * @param int $id
	 *
	 * @return bool
	 */
	public static function history_delete( $id ) {
		global $wpdb;

		if ( (int) $id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->delete( self::history_table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Record an unchanged poll without growing the table: the newest
	 * `no_change` row is updated in place, or one row is created if none
	 * exists yet. Realtime polls every minute used to add 1,440 rows/day.
	 *
	 * @param array<string, mixed> $data source, gold_price, buffer_amount, effective_price, message.
	 *
	 * @return int Row id.
	 */
	public static function history_touch_no_change( array $data ) {
		global $wpdb;
		$table = self::history_table();
		$now   = time();

		$payload = array(
			'started_at'      => $now,
			'finished_at'     => $now,
			'source'          => sanitize_key( (string) ( $data['source'] ?? 'api' ) ),
			'gold_price'      => $data['gold_price'] ?? null,
			'buffer_amount'   => $data['buffer_amount'] ?? 0,
			'effective_price' => $data['effective_price'] ?? null,
			'products_total'  => 0,
			'status'          => 'no_change',
			'message'         => (string) ( $data['message'] ?? '' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT id FROM {$table} WHERE status = 'no_change' ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $row ) {
			$id = (int) $row['id'];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				$payload,
				array( 'id' => $id ),
				array( '%d', '%d', '%s', '%f', '%f', '%f', '%d', '%s', '%s' ),
				array( '%d' )
			);

			return $id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $table, $payload, array( '%d', '%d', '%s', '%f', '%f', '%f', '%d', '%s', '%s' ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Prune history rows older than the retention window, collapse repeated
	 * `no_change` rows to the newest one and enforce the row cap.
	 *
	 * @return int Deleted rows.
	 */
	public static function history_prune() {
		global $wpdb;
		$table = self::history_table();
		$days    = max( 1, (int) GPU_Settings::get_setting( 'history_retention_days', 30 ) );
		$deleted = 0;
		$start   = microtime( true );
		$budget  = 15;
		$cutoff  = time() - $days * DAY_IN_SECONDS;

		while ( ( microtime( true ) - $start ) < $budget ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$n = (int) $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE started_at < %d LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$cutoff
				)
			);
			if ( $n <= 0 ) {
				break;
			}
			$deleted += $n;
		}

		// Keep only the newest unchanged-poll row (older polls added nothing).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$latest_nc = (int) $wpdb->get_var( "SELECT id FROM {$table} WHERE status = 'no_change' ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $latest_nc > 0 && ( microtime( true ) - $start ) < $budget ) {
			while ( ( microtime( true ) - $start ) < $budget ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$n = (int) $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE status = 'no_change' AND id < %d LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$latest_nc
					)
				);
				if ( $n <= 0 ) {
					break;
				}
				$deleted += $n;
			}
		}

		$max_rows = max( 0, (int) GPU_Settings::get_setting( 'history_max_rows', 500 ) );
		if ( $max_rows > 0 && ( microtime( true ) - $start ) < $budget ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$keep_from = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					max( 0, $max_rows - 1 )
				)
			);
			if ( $keep_from > 0 ) {
				while ( ( microtime( true ) - $start ) < $budget ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$n = (int) $wpdb->query(
						$wpdb->prepare(
							"DELETE FROM {$table} WHERE id < %d LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							$keep_from
						)
					);
					if ( $n <= 0 ) {
						break;
					}
					$deleted += $n;
				}
			}
		}

		return $deleted;
	}

	// ------------------------------------------------------------- maintenance

	/**
	 * Run the retention policy on every plugin table.
	 *
	 * @param bool $deep           Also clear finished queue rows and OPTIMIZE the tables (admin button).
	 * @param bool $force_pending  When true (admin button), also clear pending/processing
	 *                             queue rows, retrying the sync lock for a short while and
	 *                             releasing it when it is stale.
	 *
	 * @return array{queue: int, logs: int, history: int, optimized: list<string>, errors: list<string>}
	 */
	public static function cleanup( $deep = false, $force_pending = false ) {
		$result = array(
			'queue'     => 0,
			'logs'      => 0,
			'history'   => 0,
			'optimized' => array(),
			'errors'    => array(),
		);

		$result['queue']   += GPU_Queue::prune();
		$result['logs']     = GPU_Logger::prune();
		$result['history']  = self::history_prune();

		$mode = GPU_Settings::get_setting( 'maintenance_mode', 'auto' );
		$auto = ( 'auto' === $mode );

		if ( $deep ) {
			$result['queue'] += GPU_Queue::clear_finished();
		}

		// Stale pending/processing rows are never touched by the daily prune
		// (an active sync must keep them), so clear them only when no sync is
		// running. In manual mode the daily run skips this entirely. The admin
		// button forces the attempt (with a short lock wait + stale release).
		if ( $deep || $auto ) {
			$result['queue'] += GPU_Queue::clear_pending_if_idle( $force_pending || $deep );
		}

		if ( $deep ) {
			$opt = self::optimize_tables();
			$result['optimized'] = $opt['tables'];
			$result['errors']    = array_merge( $result['errors'], $opt['errors'] );
		}

		update_option( 'gpu_last_cleanup', time(), false );

		return $result;
	}

	/**
	 * OPTIMIZE the three plugin tables (reclaims free space after big deletes).
	 *
	 * @return array{tables: list<string>, errors: list<string>}
	 */
	public static function optimize_tables() {
		global $wpdb;
		$done   = array();
		$errors = array();
		$tables = array(
			$wpdb->prefix . 'gpu_queue',
			self::logs_table(),
			self::history_table(),
		);

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$res = $wpdb->get_results( "OPTIMIZE TABLE {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ok  = true;
			$msg = '';
			if ( is_array( $res ) && ! empty( $res ) ) {
				$row = $res[0];
				$msg = isset( $row['Msg_text'] ) ? (string) $row['Msg_text'] : '';
				if ( isset( $row['Msg_type'] ) && 'error' === strtolower( (string) $row['Msg_type'] ) ) {
					$ok = false;
				}
			} elseif ( false === $res ) {
				$ok  = false;
				$msg = (string) $wpdb->last_error;
			}

			if ( $ok ) {
				$done[] = $table;
			} else {
				$errors[] = $table . ': ' . ( '' !== $msg ? $msg : 'unknown error' );
			}
		}

		return array( 'tables' => $done, 'errors' => $errors );
	}

	/**
	 * Row counts and sizes of the plugin tables (for the maintenance panel).
	 *
	 * @return array<string, array{rows: int, mb: float}>
	 */
	public static function table_stats() {
		global $wpdb;
		$tables = array(
			'queue'   => $wpdb->prefix . 'gpu_queue',
			'logs'    => self::logs_table(),
			'history' => self::history_table(),
		);
		$stats = array();

		foreach ( $tables as $key => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $table ), ARRAY_A );
			$stats[ $key ] = array(
				'rows' => isset( $row['Rows'] ) ? (int) $row['Rows'] : 0,
				'mb'   => isset( $row['Data_length'] ) ? round( ( (float) $row['Data_length'] + (float) ( $row['Index_length'] ?? 0 ) ) / 1048576, 2 ) : 0.0,
			);
		}

		return $stats;
	}
}
