<?php
/**
 * Admin UI — dashboard (status cards + progress), settings page, log viewer,
 * sync history. One submenu under WooCommerce: "Gold Price Updater".
 *
 * Every action is nonce-checked and capability-checked (manage_woocommerce).
 *
 * @package GoldPriceUpdater
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class GPU_Admin {

	/**
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_gpu_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_action( 'admin_post_gpu_test_api', array( __CLASS__, 'handle_test_api' ) );
		add_action( 'admin_post_gpu_force_sync', array( __CLASS__, 'handle_force_sync' ) );
		add_action( 'admin_post_gpu_cleanup', array( __CLASS__, 'handle_cleanup' ) );
		add_action( 'admin_post_gpu_release_lock', array( __CLASS__, 'handle_release_lock' ) );
		add_action( 'wp_ajax_gpu_progress', array( __CLASS__, 'ajax_progress' ) );
		add_action( 'admin_notices', array( __CLASS__, 'sticky_notices' ) );
	}

	/**
	 * @return void
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Gold Price Updater', 'gold-price-updater' ),
			__( 'Gold Price Updater', 'gold-price-updater' ),
			'manage_woocommerce',
			'gpu-dashboard',
			array( __CLASS__, 'render_dashboard' )
		);
	}

	/**
	 * Assets for the dashboard + product-edit preview.
	 *
	 * @param string $hook
	 *
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( false !== strpos( (string) $hook, 'gpu-dashboard' ) ) {
			wp_enqueue_style(
				'gpu-dashboard',
				GPU_PLUGIN_URL . 'assets/dashboard.css',
				array(),
				GPU_VERSION
			);
			wp_enqueue_script(
				'gpu-dashboard',
				GPU_PLUGIN_URL . 'assets/dashboard.js',
				array(),
				GPU_VERSION,
				true
			);
			wp_localize_script(
				'gpu-dashboard',
				'gpuDash',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'gpu_progress' ),
				)
			);
			wp_localize_script(
				'gpu-dashboard',
				'gpuProviders',
				GPU_Api_Providers::all()
			);
		}

		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script(
				'gpu-preview',
				GPU_PLUGIN_URL . 'assets/preview.js',
				array(),
				GPU_VERSION,
				true
			);
			wp_localize_script(
				'gpu-preview',
				'gpuPreview',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'gpu_preview' ),
				)
			);
		}
	}

	// ------------------------------------------------------------ actions

	/**
	 * Sync Now (admin-post): validates, queues, redirects back with a message.
	 *
	 * @return void
	 */
	public static function handle_sync_now() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gold-price-updater' ) );
		}
		check_admin_referer( 'gpu_sync_now' );

		$result = GPU_Sync::run( 'manual' );
		$type   = $result['ok'] ? 'updated' : 'error';

		self::redirect( array( 'gpu_msg' => rawurlencode( $result['message'] ), 'gpu_type' => $type ) );
	}

	/**
	 * Force sync (ignores the max-change guard) — separate capability-checked action.
	 *
	 * @return void
	 */
	public static function handle_force_sync() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gold-price-updater' ) );
		}
		check_admin_referer( 'gpu_force_sync' );

		$result = GPU_Sync::run( 'manual', true );
		$type   = $result['ok'] ? 'updated' : 'error';

		self::redirect( array( 'gpu_msg' => rawurlencode( $result['message'] ), 'gpu_type' => $type ) );
	}

	/**
	 * Test API Connection (admin-post): shows the outcome as an admin notice.
	 *
	 * @return void
	 */
	public static function handle_test_api() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gold-price-updater' ) );
		}
		check_admin_referer( 'gpu_test_api' );

		$settings = GPU_Settings::get();
		$auth     = (string) ( $settings['auth_method'] ?? 'none' );
		$key      = trim( (string) ( $settings['api_key'] ?? '' ) );

		// Validate credentials before making the request.
		if ( in_array( $auth, array( 'header', 'bearer', 'basic' ), true ) && '' === $key ) {
			GPU_Settings::set_api_status( false, 'Missing API key.', null, null );
			$message = __(
				'Connection failed: API key is required for this auth method. Please set your API key in the settings below.',
				'gold-price-updater'
			);
			self::redirect( array( 'gpu_msg' => rawurlencode( $message ), 'gpu_type' => 'error' ) );
		}

		$client = new GPU_Api_Client( $settings );
		$result = $client->test();

		if ( $result['ok'] ) {
			GPU_Settings::set_api_status( true, 'Connected', $result['price'], $result['http_code'] ?? null );
			$message = sprintf(
				/* translators: %s: price */
				__( 'Connected. Current price: %s', 'gold-price-updater' ),
				GPU_Formatter::number( (float) $result['price'] )
			);
		} else {
			GPU_Settings::set_api_status( false, $result['error'] ?? 'Unknown error.', null, $result['http_code'] ?? null );
			$message = sprintf(
				/* translators: %1$s: error, %2$d: http code */
				__( 'Connection failed: %1$s (HTTP %2$d)', 'gold-price-updater' ),
				(string) ( $result['error'] ?? 'unknown' ),
				(int) ( $result['http_code'] ?? 0 )
			);
		}

		self::redirect( array( 'gpu_msg' => rawurlencode( $message ), 'gpu_type' => $result['ok'] ? 'updated' : 'error' ) );
	}

	/**
	 * Cleanup + optimize (admin button): prune old rows, clear finished queue
	 * rows and OPTIMIZE the plugin tables. Confirmed on the page + nonced.
	 *
	 * @return void
	 */
	public static function handle_cleanup() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gold-price-updater' ) );
		}
		check_admin_referer( 'gpu_cleanup' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}

		$lock_before = GPU_DB::lock_status();
		$before_counts = GPU_Queue::counts();
		$before_stats  = GPU_DB::table_stats();

		$result  = GPU_DB::cleanup( true, true );
		$after_counts = GPU_Queue::counts();
		$after_stats  = GPU_DB::table_stats();
		$lock_after   = GPU_DB::lock_status();

		$deleted = (int) $result['queue'] + (int) $result['logs'] + (int) $result['history'];

		// Per-status deleted counts for the queue table.
		$deleted_status = array(
			'pending'    => max( 0, $before_counts['pending']    - $after_counts['pending'] ),
			'processing' => max( 0, $before_counts['processing'] - $after_counts['processing'] ),
			'updated'    => max( 0, $before_counts['updated']    - $after_counts['updated'] ),
			'skipped'    => max( 0, $before_counts['skipped']    - $after_counts['skipped'] ),
			'error'      => max( 0, $before_counts['error']      - $after_counts['error'] ),
		);

		$fmt = static function ( $s ) {
			return sprintf( '%d rows, %.2f MB', (int) ( $s['rows'] ?? 0 ), (float) ( $s['mb'] ?? 0 ) );
		};

		$message = sprintf(
			/* translators: 1: total deleted rows */
			__( 'Cleanup done — %1$d rows removed (queue %2$d, logs %3$d, history %4$d).', 'gold-price-updater' ),
			$deleted,
			(int) $result['queue'],
			(int) $result['logs'],
			(int) $result['history']
		);
		$message .= ' ' . sprintf(
			/* translators: queue status breakdown */
			__( 'Queue deleted by status: pending %1$d, processing %2$d, updated %3$d, skipped %4$d, error %5$d.', 'gold-price-updater' ),
			$deleted_status['pending'],
			$deleted_status['processing'],
			$deleted_status['updated'],
			$deleted_status['skipped'],
			$deleted_status['error']
		);
		$message .= ' ' . sprintf(
			__( 'Queue %1$s -> %2$s; Logs %3$s -> %4$s; History %5$s -> %6$s.', 'gold-price-updater' ),
			$fmt( $before_stats['queue'] ?? array() ),
			$fmt( $after_stats['queue'] ?? array() ),
			$fmt( $before_stats['logs'] ?? array() ),
			$fmt( $after_stats['logs'] ?? array() ),
			$fmt( $before_stats['history'] ?? array() ),
			$fmt( $after_stats['history'] ?? array() )
		);

		// Remaining rows + reason.
		$remaining = (int) ( $after_counts['total'] ?? 0 );
		if ( $remaining > 0 ) {
			$reason = '';
			if ( ( $after_counts['pending'] ?? 0 ) > 0 || ( $after_counts['processing'] ?? 0 ) > 0 ) {
				if ( $lock_after['held'] ) {
					$reason = __( 'Pending/processing rows remain because a sync lock is currently held.', 'gold-price-updater' );
				} else {
					$reason = __( 'Pending/processing rows remain (lock free — retry the button).', 'gold-price-updater' );
				}
			}
			$message .= ' ' . sprintf(
				__( 'Remaining: %1$d rows (pending %2$d, processing %3$d).', 'gold-price-updater' ),
				$remaining,
				(int) ( $after_counts['pending'] ?? 0 ),
				(int) ( $after_counts['processing'] ?? 0 )
			);
			if ( '' !== $reason ) {
				$message .= ' ' . $reason;
			}
		} else {
			$message .= ' ' . __( 'Queue is now empty.', 'gold-price-updater' );
		}

		if ( $lock_before['held'] ) {
			$message .= ' ' . sprintf(
				__( 'Lock before cleanup: held (age %1$ds, timeout %2$ds, stale %3$s).', 'gold-price-updater' ),
				(int) $lock_before['age'],
				(int) $lock_before['timeout'],
				$lock_before['stale'] ? 'yes' : 'no'
			);
		}

		if ( ! empty( $result['errors'] ) ) {
			$message .= ' ' . __( 'Errors:', 'gold-price-updater' ) . ' ' . implode( '; ', $result['errors'] );
		} else {
			$message .= ' ' . __( 'Plugin tables optimized.', 'gold-price-updater' );
		}

		// Persist the last report for the diagnostics panel.
		update_option(
			'gpu_last_cleanup_report',
			array(
				'time'            => time(),
				'deleted'         => $deleted,
				'deleted_status'  => $deleted_status,
				'remaining'       => $remaining,
				'after_counts'    => $after_counts,
				'errors'          => $result['errors'],
				'lock_before'     => $lock_before,
			),
			false
		);

		self::redirect( array( 'gpu_msg' => rawurlencode( $message ), 'gpu_type' => 'updated' ) );
	}

	/**
	 * Release a stale (or forced) sync lock from the admin panel.
	 *
	 * @return void
	 */
	public static function handle_release_lock() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gold-price-updater' ) );
		}
		check_admin_referer( 'gpu_release_lock' );

		$info = GPU_DB::lock_status();
		$force = isset( $_GET['force'] ) && '1' === (string) $_GET['force'];

		if ( ! $info['held'] ) {
			$message = __( 'No sync lock is currently held.', 'gold-price-updater' );
			$type = 'updated';
		} elseif ( ! $info['stale'] && ! $force ) {
			$message = sprintf(
				__( 'Sync lock is held and looks active (age %1$ds, timeout %2$ds). Not released. Add &force=1 to override.', 'gold-price-updater' ),
				(int) $info['age'],
				(int) $info['timeout']
			);
			$type = 'error';
		} else {
			GPU_DB::force_release_lock( true );
			$message = __( 'Sync lock released.', 'gold-price-updater' );
			$type = 'updated';
		}

		self::redirect( array( 'gpu_msg' => rawurlencode( $message ), 'gpu_type' => $type ) );
	}

	/**
	 * AJAX progress for the dashboard queue bar.
	 *
	 * @return void
	 */
	public static function ajax_progress() {
		check_ajax_referer( 'gpu_progress', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}

		wp_send_json_success( GPU_Queue::progress() );
	}

	/**
	 * Sticky warnings (max-change guard etc).
	 *
	 * @return void
	 */
	public static function sticky_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		foreach ( GPU_Settings::notices() as $key => $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' .
				esc_html( $notice['message'] ) . '</p></div>';
		}
	}

	// ------------------------------------------------------------ pages

	/**
	 * Dashboard + settings combined (status cards on top, settings below).
	 *
	 * @return void
	 */
	public static function render_dashboard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$message = isset( $_GET['gpu_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['gpu_msg'] ) ) : '';
		$msgtype = isset( $_GET['gpu_type'] ) ? sanitize_text_field( wp_unslash( $_GET['gpu_type'] ) ) : 'updated';

		// Handle settings save.
		if ( isset( $_POST['gpu_save'] ) ) {
			check_admin_referer( 'gpu_settings' );
			self::save_settings();
			$message = __( 'Settings saved.', 'gold-price-updater' );
			$msgtype = 'updated';
		}

		$settings  = GPU_Settings::get();
		$state     = GPU_Settings::state();
		$api       = GPU_Settings::api_status();
		$effective = GPU_Gold_Price_Service::effective_price();
		$source    = GPU_Gold_Price_Service::current_with_source();
		$progress  = GPU_Queue::progress();
		$counts    = $progress['counts'];
		$db_stats  = GPU_DB::table_stats();
		$lock_status = GPU_DB::lock_status();
		$last_cleanup_report = get_option( 'gpu_last_cleanup_report', array() );
		$last_hist = GPU_DB::history_last();
		$history   = GPU_DB::history_recent( 10 );
		$logs      = GPU_Logger::recent( 30 );
		$next_sync = wp_next_scheduled( GPU_Plugin::CRON_HOOK );
		$next_realtime = ! empty( $settings['realtime_enabled'] ) ? wp_next_scheduled( GPU_Plugin::REALTIME_HOOK ) : false;

		include GPU_PLUGIN_DIR . 'views/dashboard.php';
	}

	/**
	 * Persist posted settings (sanitized per field).
	 *
	 * @return void
	 */
	private static function save_settings() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- each field sanitized explicitly below.
		$post = $_POST;
		// phpcs:enable

		$values = array(
			// General.
			'enabled'          => empty( $post['gpu_enabled'] ) ? 0 : 1,
			'sale_mode'        => in_array( $post['gpu_sale_mode'] ?? '', array( 'regular_only', 'skip_on_sale' ), true )
				? sanitize_key( $post['gpu_sale_mode'] )
				: 'regular_only',

			// Gold price.
			'price_mode'       => in_array( $post['gpu_price_mode'] ?? '', array( 'api', 'manual', 'fallback' ), true )
				? sanitize_key( $post['gpu_price_mode'] )
				: 'fallback',
			'manual_price'     => max( 0.0, (float) ( $post['gpu_manual_price'] ?? 0 ) ),
			'buffer'           => max( 0.0, (float) ( $post['gpu_buffer'] ?? 0 ) ),
			'karat'            => sanitize_key( $post['gpu_karat'] ?? '18k' ),
			'target_currency'  => strtoupper( sanitize_key( $post['gpu_target_currency'] ?? 'IRR' ) ),
			'max_price_change' => max( 0.0, (float) ( $post['gpu_max_change'] ?? 20 ) ),

			// Pricing.
			'default_making_charge_pct' => min( 100.0, max( 0.0, (float) ( $post['gpu_default_mk'] ?? 0 ) ) ),
			'bullion_fee'      => max( 0.0, (float) ( $post['gpu_bullion_fee'] ?? 0 ) ),
			'seller_profit_pct' => min( 100.0, max( 0.0, (float) ( $post['gpu_profit'] ?? 7 ) ) ),
			'vat_pct'          => min( 100.0, max( 0.0, (float) ( $post['gpu_vat'] ?? 10 ) ) ),
			'round_mode'       => in_array( $post['gpu_round_mode'] ?? '', array( 'none', 'nearest', 'up', 'down' ), true )
				? sanitize_key( $post['gpu_round_mode'] )
				: 'none',
			'round_step'       => max( 0.0, (float) ( $post['gpu_round_step'] ?? 0 ) ),
			'decimals'         => min( 6, max( 0, (int) ( $post['gpu_decimals'] ?? 2 ) ) ),
			'thousand_sep'     => GPU_Formatter::sanitize_separator( $post['gpu_thousand_sep'] ?? '.', '.' ),
			'decimal_sep'      => GPU_Formatter::sanitize_separator( $post['gpu_decimal_sep'] ?? ',', ',' ),

			// Sync.
			'update_interval'  => max( 60, (int) ( $post['gpu_interval'] ?? 900 ) ),
			'realtime_enabled' => empty( $post['gpu_realtime_enabled'] ) ? 0 : 1,
			'realtime_interval' => max( 15, (int) ( $post['gpu_realtime_interval'] ?? 60 ) ),
			'batch_size'       => max( 1, min( 500, (int) ( $post['gpu_batch'] ?? 50 ) ) ),
			'retry_count'      => max( 0, min( 10, (int) ( $post['gpu_retries'] ?? 2 ) ) ),
			'retry_delay'      => max( 30, (int) ( $post['gpu_retry_delay'] ?? 60 ) ),
			'lock_timeout'     => max( 60, (int) ( $post['gpu_lock_timeout'] ?? 300 ) ),

			// API.
			'provider'         => sanitize_key( $post['gpu_provider'] ?? 'custom' ),
			'api_url'          => untrailingslashit( esc_url_raw( (string) ( $post['gpu_api_url'] ?? '' ) ) ),
			'api_key'          => sanitize_text_field( (string) ( $post['gpu_api_key'] ?? '' ) ),
			'api_secret'       => sanitize_text_field( (string) ( $post['gpu_api_secret'] ?? '' ) ),
			'auth_method'      => in_array( $post['gpu_auth'] ?? '', array( 'none', 'header', 'bearer', 'query', 'basic' ), true )
				? sanitize_key( $post['gpu_auth'] )
				: 'none',
			'request_method'   => 'POST' === strtoupper( (string) ( $post['gpu_method'] ?? 'GET' ) ) ? 'POST' : 'GET',
			'json_path'        => sanitize_text_field( (string) ( $post['gpu_json_path'] ?? '' ) ),
			'price_unit'       => sanitize_key( $post['gpu_price_unit'] ?? 'gram_18k' ),
			'api_currency'     => strtoupper( sanitize_key( $post['gpu_api_currency'] ?? 'IRR' ) ),
			'timeout'          => max( 2, min( 120, (int) ( $post['gpu_timeout'] ?? 15 ) ) ),

			// Notifications.
			'email_on_error'   => empty( $post['gpu_email_on_error'] ) ? 0 : 1,
			'error_email'      => sanitize_email( (string) ( $post['gpu_error_email'] ?? '' ) ),

			// Advanced.
			'debug'            => empty( $post['gpu_debug'] ) ? 0 : 1,
			'logging_enabled'  => empty( $post['gpu_logging'] ) ? 0 : 1,
			'log_retention_days' => max( 1, (int) ( $post['gpu_log_days'] ?? 30 ) ),
			'log_max_rows'     => max( 0, (int) ( $post['gpu_log_max_rows'] ?? 5000 ) ),
			'history_retention_days' => max( 1, (int) ( $post['gpu_history_days'] ?? 30 ) ),
			'history_max_rows' => max( 0, (int) ( $post['gpu_history_max_rows'] ?? 500 ) ),
			'queue_retention_days' => max( 1, (int) ( $post['gpu_queue_days'] ?? 1 ) ),
			'queue_max_rows'   => max( 0, (int) ( $post['gpu_queue_max_rows'] ?? 500 ) ),
			'maintenance_mode' => in_array( $post['gpu_maintenance_mode'] ?? '', array( 'auto', 'manual' ), true )
				? sanitize_key( $post['gpu_maintenance_mode'] )
				: 'auto',
			'github_repo'      => preg_match( '#^[\w.-]+/[\w.-]+$#', (string) ( $post['gpu_github_repo'] ?? '' ) )
				? sanitize_text_field( $post['gpu_github_repo'] )
				: '',
		);

		GPU_Settings::save( $values );
		GPU_Plugin::reschedule();
	}

	/**
	 * Redirect back to the dashboard with a message.
	 *
	 * @param array<string, string> $args
	 *
	 * @return void
	 */
	private static function redirect( array $args ) {
		wp_safe_redirect(
			add_query_arg(
				$args,
				admin_url( 'admin.php?page=gpu-dashboard' )
			)
		);
		exit;
	}
}
