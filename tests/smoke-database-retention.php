<?php
/**
 * Smoke test — queue progress + database retention/cleanup (no WordPress).
 *
 * Verifies:
 *   1. Progress is computed from the queue rows and never exceeds 100%.
 *   2. Queue prune deletes old finished rows and enforces the row cap.
 *   3. Cleanup applies the retention policy, collapses duplicate no_change
 *      history rows, clears finished queue rows and optimizes the plugin
 *      tables (deep mode only).
 *   4. The daily cleanup is throttled to once per day.
 *   5. Retention settings have safe defaults.
 *
 * Run:  php tests/smoke-database-retention.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

define( 'ABSPATH', __DIR__ . '/' );
define( 'GPU_TESTING', true );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['__t'] = array(
	'options' => array(),
	'vars'    => array(),
);

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['__t']['options'] ) ? $GLOBALS['__t']['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['__t']['options'][ $name ] = $value;
	return true;
}

function get_transient( $key ) {
	return get_option( '_t_' . $key );
}

function set_transient( $key, $value, $expiration = 0 ) {
	return update_option( '_t_' . $key, $value );
}

function delete_transient( $key ) {
	unset( $GLOBALS['__t']['options'][ '_t_' . $key ] );
	return true;
}

function wp_parse_args( $args, $defaults = array() ) {
	return array_merge( (array) $defaults, (array) $args );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function __( $text, $domain = null ) {
	return $text;
}

function get_locale() {
	return 'en_US';
}

function get_bloginfo( $show = '' ) {
	return '';
}

function esc_html( $text ) {
	return $text;
}

class Fake_WPDB_Retention {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $queries   = array();
	public $vars      = array();
	public $counts    = array();
	public $query_ret = 1;

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			$sql = preg_replace(
				'/%[dsf]/',
				is_numeric( $arg ) ? (string) ( 0 + $arg ) : "'" . addslashes( (string) $arg ) . "'",
				$sql,
				1
			);
		}
		return $sql;
	}

	private $seen_sql = array();

	public function query( $sql ) {
		$this->queries[] = $sql;
		// Simulate "one batch affected, then nothing left" so batched
		// deletes terminate instead of spinning for the whole budget.
		if ( ! isset( $this->seen_sql[ $sql ] ) ) {
			$this->seen_sql[ $sql ] = true;
			return $this->query_ret;
		}
		return 0;
	}

	public function get_var( $sql ) {
		$this->queries[] = $sql;
		return array_shift( $this->vars );
	}

	public function get_results( $sql, $mode = null ) {
		$this->queries[] = $sql;
		return $this->counts;
	}

	public function get_row( $sql, $mode = null ) {
		$this->queries[] = $sql;
		return null;
	}

	public function insert( $table, $data, $format = array() ) {
		$this->queries[] = 'INSERT INTO ' . $table;
		++$this->insert_id;
		return 1;
	}

	public function update( $table, $data, $where, $format = array(), $where_format = array() ) {
		$this->queries[] = 'UPDATE ' . $table;
		return 1;
	}

	public function delete( $table, $where, $where_format = array() ) {
		$this->queries[] = 'DELETE FROM ' . $table;
		return 1;
	}
}

$GLOBALS['wpdb'] = new Fake_WPDB_Retention();

require __DIR__ . '/../includes/class-gpu-logger.php';
require __DIR__ . '/../includes/class-gpu-settings.php';
require __DIR__ . '/../includes/class-gpu-db.php';
require __DIR__ . '/../includes/class-gpu-queue.php';
require __DIR__ . '/../includes/class-gpu-plugin.php';

$failures = array();

function check( $name, $cond ) {
	global $failures;
	if ( $cond ) {
		echo "PASS  {$name}\n";
	} else {
		$failures[] = $name;
		echo "FAIL  {$name}\n";
	}
}

function qmatch( $pattern ) {
	return preg_grep( $pattern, $GLOBALS['wpdb']->queries );
}

$defaults = GPU_Settings::defaults();
check( 'default log retention exists', isset( $defaults['log_retention_days'], $defaults['log_max_rows'] ) );
check( 'default history retention exists', isset( $defaults['history_retention_days'], $defaults['history_max_rows'] ) );
check( 'default queue retention exists', isset( $defaults['queue_retention_days'], $defaults['queue_max_rows'] ) );

// 1) Progress.
$GLOBALS['wpdb']->counts = array(
	array( 'status' => 'updated', 'c' => 70 ),
	array( 'status' => 'pending', 'c' => 30 ),
);
$p = GPU_Queue::progress();
check( 'progress 70/100 = 70%', 70.0 === (float) $p['percent'] );
check( 'progress running while pending', true === $p['running'] );

$GLOBALS['wpdb']->counts = array(
	array( 'status' => 'updated', 'c' => 65 ),
	array( 'status' => 'skipped', 'c' => 3 ),
	array( 'status' => 'error', 'c' => 2 ),
);
$p = GPU_Queue::progress();
check( 'progress reaches 100%', 100.0 === (float) $p['percent'] );
check( 'progress not running when done', false === $p['running'] );

$GLOBALS['wpdb']->counts = array();
$p = GPU_Queue::progress();
check( 'empty queue progress = 0', 0.0 === (float) $p['percent'] );

// 2) Queue prune: day cutoff + row cap.
$GLOBALS['wpdb'] = new Fake_WPDB_Retention();
$GLOBALS['wpdb']->vars = array( 42 ); // keep_from id.
$deleted = GPU_Queue::prune( 1, 500 );
check( 'queue prune runs day cutoff delete', count( qmatch( '/finished_at < \d+/' ) ) >= 1 );
check( 'queue prune runs row-cap delete', count( qmatch( '/AND id < 42/' ) ) >= 1 );
check( 'queue prune never deletes pending rows', count( qmatch( "/status != 'pending'/" ) ) >= 1 );
check( 'queue prune returns deleted rows', 2 === $deleted );

// 3) Deep cleanup with safe defaults.
$GLOBALS['wpdb'] = new Fake_WPDB_Retention();
// get_var order: queue keep_from, log keep_from, history latest_no_change, history keep_from.
$GLOBALS['wpdb']->vars = array( 0, 0, 77, 0 );
$res = GPU_DB::cleanup( true );
check( 'cleanup returns counts', isset( $res['queue'], $res['logs'], $res['history'], $res['optimized'] ) );
check( 'cleanup collapses old no_change history rows', count( qmatch( "/status = 'no_change' AND id < 77/" ) ) >= 1 );
check( 'cleanup clears finished queue rows', count( qmatch( "/^DELETE FROM wp_gpu_queue WHERE status != 'pending' LIMIT 1000$/" ) ) >= 1 );
check( 'cleanup optimizes all three plugin tables', 3 === count( qmatch( '/^OPTIMIZE TABLE wp_gpu_(queue|logs|sync_history)$/' ) ) );
check( 'cleanup records last-run timestamp', (int) get_option( 'gpu_last_cleanup', 0 ) > 0 );

// 4) Deep cleanup is required for OPTIMIZE / clear_finished.
$GLOBALS['wpdb'] = new Fake_WPDB_Retention();
$GLOBALS['wpdb']->vars = array( 0, 0, 0, 0 );
$res = GPU_DB::cleanup( false );
check( 'soft cleanup does not optimize', 0 === count( qmatch( '/^OPTIMIZE TABLE/' ) ) );
check( 'soft cleanup keeps finished queue rows', 0 === count( qmatch( "/^DELETE FROM wp_gpu_queue WHERE status != 'pending' LIMIT 1000$/" ) ) );

// 5) Daily cleanup throttle.
$GLOBALS['wpdb'] = new Fake_WPDB_Retention();
$GLOBALS['__t']['options']['gpu_last_cleanup'] = time();
GPU_Plugin::maybe_cleanup();
check( 'maintenance is throttled for 24h', 0 === count( $GLOBALS['wpdb']->queries ) );

$GLOBALS['__t']['options']['gpu_last_cleanup'] = time() - DAY_IN_SECONDS - 10;
$GLOBALS['wpdb'] = new Fake_WPDB_Retention();
$GLOBALS['wpdb']->vars = array( 0, 0, 0, 0 );
GPU_Plugin::maybe_cleanup();
check( 'maintenance runs after 24h', count( $GLOBALS['wpdb']->queries ) > 0 );

echo "\n" . count( $failures ) . " failure(s)\n";
exit( $failures ? 1 : 0 );
