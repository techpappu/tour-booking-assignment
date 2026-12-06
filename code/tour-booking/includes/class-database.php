<?php
/**
 * Database schema, migrations, and transaction helpers.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Database {

	/**
	 * Current schema version.
	 */
	const DB_VERSION = '1.2.0';

	/**
	 * Option name storing installed schema version.
	 */
	const OPTION_DB_VERSION = 'tb_db_version';

	/**
	 * Register runtime hooks.
	 */
	public static function init(): void {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ), 5 );
	}

	/**
	 * Get departures table name.
	 */
	public static function departures_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tb_departures';
	}

	/**
	 * Get bookings table name.
	 */
	public static function bookings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tb_bookings';
	}

	/**
	 * Get inbound webhook deduplication table name.
	 */
	public static function webhook_events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tb_webhook_events';
	}

	/**
	 * Get supplier sync logs table name.
	 */
	public static function sync_logs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'tb_sync_logs';
	}

	/**
	 * Detect whether WordPress is running on SQLite (e.g. WordPress Playground).
	 */
	public static function is_sqlite(): bool {
		global $wpdb;

		if ( defined( 'SQLITE_DB_DROPIN_VERSION' ) || defined( 'PDO_ENGINE_VERSION' ) ) {
			return true;
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) DB_ENGINE ) ) {
			return true;
		}
		if ( defined( 'DATABASE_TYPE' ) && 'sqlite' === strtolower( (string) DATABASE_TYPE ) ) {
			return true;
		}
		if ( class_exists( 'WP_SQLite_DB', false ) || class_exists( 'WP_SQLite_Translator', false ) ) {
			return true;
		}
		if ( is_object( $wpdb ) ) {
			$class_name = strtolower( get_class( $wpdb ) );
			if ( false !== strpos( $class_name, 'sqlite' ) ) {
				return true;
			}
			if ( property_exists( $wpdb, 'dbh' ) && $wpdb->dbh instanceof PDO ) {
				try {
					if ( 'sqlite' === $wpdb->dbh->getAttribute( PDO::ATTR_DRIVER_NAME ) ) {
						return true;
					}
				} catch ( \Throwable $e ) {
					// Ignore attribute errors.
				}
			}
		}

		return false;
	}

	/**
	 * Run table installation on activation.
	 */
	public static function activate(): void {
		self::install_tables();
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Ensure tables are created/migrated if DB version changed or tables are missing.
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::OPTION_DB_VERSION, '' );
		if ( self::DB_VERSION === $installed && self::tables_exist() ) {
			return;
		}

		self::install_tables();
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Check whether all custom tables exist.
	 */
	public static function tables_exist(): bool {
		global $wpdb;

		$departures = self::departures_table();
		$bookings   = self::bookings_table();
		$webhooks   = self::webhook_events_table();
		$logs       = self::sync_logs_table();

		$dep_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $departures ) );
		$bk_exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bookings ) );
		$wh_exists  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $webhooks ) );
		$log_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs ) );

		return (
			$dep_exists === $departures
			&& $bk_exists === $bookings
			&& $wh_exists === $webhooks
			&& $log_exists === $logs
		);
	}

	/**
	 * Create or update custom tables using dbDelta().
	 */
	public static function install_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate      = $wpdb->get_charset_collate();
		$departures_table     = self::departures_table();
		$bookings_table       = self::bookings_table();
		$webhook_events_table = self::webhook_events_table();
		$sync_logs_table      = self::sync_logs_table();

		$sql_departures = "CREATE TABLE {$departures_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tour_id bigint(20) unsigned NOT NULL,
			departure_date datetime NOT NULL,
			price_cents bigint(20) unsigned NOT NULL,
			capacity int(10) unsigned NOT NULL,
			booked_seats int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active',
			version int(10) unsigned NOT NULL DEFAULT 1,
			supplier_departure_id varchar(64) NOT NULL DEFAULT '',
			supplier_version bigint(20) unsigned NOT NULL DEFAULT 0,
			last_synced_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY tour_date (tour_id, departure_date),
			KEY search_idx (status, departure_date, price_cents, capacity, booked_seats),
			KEY supplier_dep_id (supplier_departure_id)
		) {$charset_collate};";

		$sql_bookings = "CREATE TABLE {$bookings_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			booking_ref varchar(32) NOT NULL,
			departure_id bigint(20) unsigned NOT NULL,
			tour_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(191) NOT NULL,
			customer_email varchar(191) NOT NULL,
			customer_phone varchar(64) NOT NULL DEFAULT '',
			seats int(10) unsigned NOT NULL,
			unit_price_cents bigint(20) unsigned NOT NULL,
			total_cents bigint(20) unsigned NOT NULL,
			status varchar(32) NOT NULL DEFAULT 'confirmed',
			notes text NULL,
			wc_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hold_expires_at datetime DEFAULT NULL,
			supplier_hold_id varchar(64) NOT NULL DEFAULT '',
			supplier_booking_id varchar(64) NOT NULL DEFAULT '',
			sync_status varchar(32) NOT NULL DEFAULT 'local',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY booking_ref (booking_ref),
			KEY departure_id (departure_id),
			KEY user_id (user_id),
			KEY wc_order_id (wc_order_id),
			KEY status_expires (status, hold_expires_at),
			KEY sync_status (sync_status)
		) {$charset_collate};";

		$sql_webhook_events = "CREATE TABLE {$webhook_events_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(96) NOT NULL,
			event_type varchar(64) NOT NULL DEFAULT '',
			supplier_departure_id varchar(64) NOT NULL DEFAULT '',
			supplier_version bigint(20) unsigned NOT NULL DEFAULT 0,
			payload_hash varchar(64) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'processed',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY supplier_dep (supplier_departure_id)
		) {$charset_collate};";

		$sql_sync_logs = "CREATE TABLE {$sync_logs_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			direction varchar(16) NOT NULL,
			action varchar(64) NOT NULL,
			supplier_departure_id varchar(64) NOT NULL DEFAULT '',
			booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
			http_status int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(32) NOT NULL,
			message text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY direction_status (direction, status),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_departures );
		dbDelta( $sql_bookings );
		dbDelta( $sql_webhook_events );
		dbDelta( $sql_sync_logs );
	}

	/**
	 * Begin a database transaction safely for MySQL 8.0 or SQLite.
	 */
	public static function begin_transaction(): bool {
		global $wpdb;

		if ( self::is_sqlite() ) {
			// WP_MySQL_On_SQLite parses MySQL syntax and executes SQLite BEGIN IMMEDIATE internally.
			$start_sql = ( class_exists( 'WP_MySQL_On_SQLite', false ) || class_exists( 'WP_SQLite_Driver', false ) )
				? 'START TRANSACTION'
				: 'BEGIN IMMEDIATE';

			$attempts = 20;
			for ( $i = 0; $i < $attempts; $i++ ) {
				$wpdb->last_error = '';
				$result           = $wpdb->query( $start_sql );
				if ( false !== $result ) {
					return true;
				}
				$err = strtolower( (string) $wpdb->last_error );
				if ( false === strpos( $err, 'locked' ) && false === strpos( $err, 'busy' ) ) {
					if ( 'BEGIN IMMEDIATE' === $start_sql ) {
						$start_sql = 'START TRANSACTION';
						continue;
					}
					return false;
				}
				usleep( 25000 );
			}
			return false;
		}

		$result = $wpdb->query( 'START TRANSACTION' );
		return false !== $result;
	}

	/**
	 * Commit current database transaction.
	 */
	public static function commit(): bool {
		global $wpdb;
		return false !== $wpdb->query( 'COMMIT' );
	}

	/**
	 * Rollback current database transaction.
	 */
	public static function rollback(): bool {
		global $wpdb;
		return false !== $wpdb->query( 'ROLLBACK' );
	}
}
