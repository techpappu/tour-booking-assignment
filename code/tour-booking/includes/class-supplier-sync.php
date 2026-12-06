<?php
/**
 * Three-layer supplier inventory synchronization engine:
 * - Layer A: Signed inbound webhooks (HMAC-SHA256, replay window, event deduplication, monotonic versioning)
 * - Layer B: Outbound booking/release sync with Idempotency-Key retries and 409 conflict handling
 * - Layer C: Scheduled drift reconciliation pull and admin observability logs
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Supplier_Sync {

	const CRON_RECONCILE_HOOK      = 'tb_reconcile_supplier_inventory';
	const OPTION_CONFLICT_COUNT    = 'tb_sync_conflict_count';
	const MAX_TIMESTAMP_SKEW       = 300;
	const MAX_RETRY_ATTEMPTS       = 4; // Initial attempt + up to 3 retries with identical Idempotency-Key.
	const RECONCILE_INTERVAL_SECS  = 300;

	/**
	 * Register scheduled reconciliation hooks.
	 */
	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_interval' ) );
		add_action( self::CRON_RECONCILE_HOOK, array( __CLASS__, 'reconcile_all' ) );
		add_action( 'init', array( __CLASS__, 'ensure_reconcile_scheduled' ), 30 );
	}

	/**
	 * Register a 5-minute WP-Cron schedule for fallback inventory reconciliation.
	 *
	 * @param array $schedules Existing WP-Cron schedules.
	 * @return array
	 */
	public static function register_cron_interval( array $schedules ): array {
		if ( ! isset( $schedules['tb_every_5_minutes'] ) ) {
			$schedules['tb_every_5_minutes'] = array(
				'interval' => self::RECONCILE_INTERVAL_SECS,
				'display'  => __( 'Every 5 Minutes (Tour Booking Supplier Reconciliation)', 'tour-booking' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensure recurring 300s supplier reconciliation job is scheduled via Action Scheduler or WP-Cron.
	 */
	public static function ensure_reconcile_scheduled(): void {
		if (
			function_exists( 'as_next_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& class_exists( 'ActionScheduler' )
			&& method_exists( 'ActionScheduler', 'is_initialized' )
			&& ActionScheduler::is_initialized()
		) {
			if ( false === as_next_scheduled_action( self::CRON_RECONCILE_HOOK, array(), 'tour-booking' ) ) {
				as_schedule_recurring_action( time() + self::RECONCILE_INTERVAL_SECS, self::RECONCILE_INTERVAL_SECS, self::CRON_RECONCILE_HOOK, array(), 'tour-booking' );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::CRON_RECONCILE_HOOK ) ) {
			wp_schedule_event( time() + self::RECONCILE_INTERVAL_SECS, 'tb_every_5_minutes', self::CRON_RECONCILE_HOOK );
		}
	}

	/**
	 * Resolve configured supplier base URL.
	 */
	public static function get_supplier_url(): string {
		if ( defined( 'TB_SUPPLIER_URL' ) && '' !== trim( (string) TB_SUPPLIER_URL ) ) {
			return untrailingslashit( trim( (string) TB_SUPPLIER_URL ) );
		}
		$env = getenv( 'TB_SUPPLIER_URL' );
		if ( is_string( $env ) && '' !== trim( $env ) ) {
			return untrailingslashit( trim( $env ) );
		}
		return untrailingslashit( trim( (string) get_option( 'tb_supplier_url', '' ) ) );
	}

	/**
	 * Resolve configured webhook HMAC secret.
	 */
	public static function get_webhook_secret(): string {
		if ( defined( 'TB_SUPPLIER_WEBHOOK_SECRET' ) && '' !== (string) TB_SUPPLIER_WEBHOOK_SECRET ) {
			return (string) TB_SUPPLIER_WEBHOOK_SECRET;
		}
		$env = getenv( 'TB_SUPPLIER_WEBHOOK_SECRET' );
		if ( is_string( $env ) && '' !== $env ) {
			return $env;
		}
		return (string) get_option( 'tb_supplier_webhook_secret', '' );
	}

	/**
	 * Resolve configured supplier API key.
	 */
	public static function get_api_key(): string {
		if ( defined( 'TB_SUPPLIER_API_KEY' ) && '' !== (string) TB_SUPPLIER_API_KEY ) {
			return (string) TB_SUPPLIER_API_KEY;
		}
		$env = getenv( 'TB_SUPPLIER_API_KEY' );
		if ( is_string( $env ) && '' !== $env ) {
			return $env;
		}
		return (string) get_option( 'tb_supplier_api_key', '' );
	}

	/**
	 * Determine whether supplier API integration is configured.
	 */
	public static function is_configured(): bool {
		return '' !== self::get_supplier_url();
	}

	/**
	 * Increment admin sync conflict alert counter.
	 */
	public static function increment_conflict_count(): int {
		$count = self::get_conflict_count() + 1;
		update_option( self::OPTION_CONFLICT_COUNT, $count );
		return $count;
	}

	/**
	 * Get recorded sync conflict notice counter.
	 */
	public static function get_conflict_count(): int {
		return max( 0, (int) get_option( self::OPTION_CONFLICT_COUNT, 0 ) );
	}

	/**
	 * Record an entry in `tb_sync_logs`.
	 */
	public static function log_event(
		string $direction,
		string $action,
		string $supplier_departure_id = '',
		int $booking_id = 0,
		int $http_status = 0,
		string $status = 'ok',
		string $message = ''
	): void {
		global $wpdb;

		if ( ! TB_Database::tables_exist() ) {
			return;
		}

		$table = TB_Database::sync_logs_table();
		$wpdb->insert(
			$table,
			array(
				'direction'             => substr( sanitize_key( $direction ), 0, 16 ),
				'action'                => substr( sanitize_key( $action ), 0, 64 ),
				'supplier_departure_id' => substr( sanitize_text_field( $supplier_departure_id ), 0, 64 ),
				'booking_id'            => absint( $booking_id ),
				'http_status'           => max( 0, $http_status ),
				'status'                => substr( sanitize_key( $status ), 0, 32 ),
				'message'               => sanitize_textarea_field( $message ),
				'created_at'            => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Query `tb_sync_logs` with optional filters and pagination.
	 */
	public static function get_sync_logs( array $args = array() ): array {
		global $wpdb;

		$table  = TB_Database::sync_logs_table();
		$where  = array( '1=1' );
		$params = array();

		$direction = isset( $args['direction'] ) ? sanitize_key( (string) $args['direction'] ) : '';
		if ( '' !== $direction ) {
			$where[]  = 'direction = %s';
			$params[] = $direction;
		}

		$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		if ( '' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$sup_dep_id = isset( $args['supplier_departure_id'] ) ? sanitize_text_field( (string) $args['supplier_departure_id'] ) : '';
		if ( '' !== $sup_dep_id ) {
			$where[]  = 'supplier_departure_id = %s';
			$params[] = $sup_dep_id;
		}

		$where_sql = implode( ' AND ', $where );
		$per_page  = isset( $args['per_page'] ) ? max( 1, min( 200, absint( $args['per_page'] ) ) ) : 50;
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$offset    = ( $page - 1 ) * $per_page;

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$list_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows     = $wpdb->get_results(
			$wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) )
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = array(
					'id'                    => (int) $row->id,
					'direction'             => (string) $row->direction,
					'action'                => (string) $row->action,
					'supplier_departure_id' => (string) $row->supplier_departure_id,
					'booking_id'            => (int) $row->booking_id,
					'http_status'           => (int) $row->http_status,
					'status'                => (string) $row->status,
					'message'               => (string) ( $row->message ?? '' ),
					'created_at'            => (string) $row->created_at,
				);
			}
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Execute an outbound HTTP request to the supplier with optional retries on transient 5xx/timeouts.
	 */
	private static function request_supplier(
		string $method,
		string $path,
		?array $body = null,
		array $extra_headers = array(),
		int $max_attempts = 1
	): array {
		$base_url = self::get_supplier_url();
		if ( '' === $base_url ) {
			return array(
				'ok'          => false,
				'http_status' => 0,
				'data'        => null,
				'raw'         => '',
				'error'       => 'Supplier URL is not configured.',
				'attempts'    => 0,
			);
		}

		$url     = $base_url . $path;
		$headers = $extra_headers;
		$api_key = self::get_api_key();
		if ( '' !== $api_key ) {
			$headers['X-Supplier-Api-Key'] = $api_key;
		}

		$args = array(
			'method'             => strtoupper( $method ),
			'headers'            => $headers,
			'timeout'            => (int) apply_filters( 'tb_supplier_http_timeout', 5 ),
			'sslverify'          => false,
			'reject_unsafe_urls' => false,
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$max_attempts = max( 1, min( 6, $max_attempts ) );
		$last_status  = 0;
		$last_raw     = '';
		$last_data    = null;
		$last_error   = '';

		for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
			$res = wp_remote_request( $url, $args );

			if ( is_wp_error( $res ) ) {
				$last_status = 0;
				$last_error  = $res->get_error_message();
				$last_raw    = '';
				$last_data   = null;
			} else {
				$last_status = (int) wp_remote_retrieve_response_code( $res );
				$last_raw    = (string) wp_remote_retrieve_body( $res );
				$decoded     = json_decode( $last_raw, true );
				$last_data   = is_array( $decoded ) ? $decoded : null;
				$last_error  = is_array( $last_data ) && ! empty( $last_data['message'] )
					? (string) $last_data['message']
					: '';

				if ( $last_status >= 200 && $last_status < 300 ) {
					return array(
						'ok'          => true,
						'http_status' => $last_status,
						'data'        => $last_data,
						'raw'         => $last_raw,
						'error'       => '',
						'attempts'    => $attempt,
					);
				}

				// Non-transient 4xx errors must not be retried.
				if ( $last_status >= 400 && $last_status < 500 ) {
					return array(
						'ok'          => false,
						'http_status' => $last_status,
						'data'        => $last_data,
						'raw'         => $last_raw,
						'error'       => $last_error ?: sprintf( 'Supplier returned HTTP %d.', $last_status ),
						'attempts'    => $attempt,
					);
				}
			}

			if ( $attempt < $max_attempts ) {
				usleep( 100000 * $attempt );
			}
		}

		return array(
			'ok'          => false,
			'http_status' => $last_status,
			'data'        => $last_data,
			'raw'         => $last_raw,
			'error'       => $last_error ?: 'Supplier request failed after retries.',
			'attempts'    => $max_attempts,
		);
	}

	/**
	 * Monotonically synchronize a local departure row from a supplier departure payload.
	 */
	public static function sync_departure_from_payload(
		string $supplier_dep_id,
		array $payload,
		bool $allow_same_version_drift_heal = true
	): array {
		global $wpdb;

		$supplier_dep_id = trim( $supplier_dep_id );
		if ( '' === $supplier_dep_id ) {
			return array( 'outcome' => 'invalid' );
		}

		$incoming_version = isset( $payload['version'] ) ? (int) $payload['version'] : 0;
		$departures_table = TB_Database::departures_table();

		if ( ! TB_Database::begin_transaction() ) {
			return array( 'outcome' => 'tx_failed' );
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$dep         = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$departures_table} WHERE supplier_departure_id = %s{$lock_clause}",
				$supplier_dep_id
			)
		);

		if ( ! $dep ) {
			TB_Database::commit();
			return array( 'outcome' => 'unknown_departure' );
		}

		$current_version = (int) $dep->supplier_version;
		$new_cap         = ( isset( $payload['capacity'] ) && (int) $payload['capacity'] >= 1 )
			? (int) $payload['capacity']
			: (int) $dep->capacity;

		if ( isset( $payload['booked_seats'] ) ) {
			$new_booked = max( 0, min( $new_cap, (int) $payload['booked_seats'] ) );
		} elseif ( isset( $payload['remaining_seats'] ) ) {
			$rem        = max( 0, min( $new_cap, (int) $payload['remaining_seats'] ) );
			$new_booked = max( 0, $new_cap - $rem );
		} else {
			$new_booked = (int) $dep->booked_seats;
		}

		$incoming_status = isset( $payload['status'] ) ? sanitize_key( (string) $payload['status'] ) : '';
		$new_status      = in_array( $incoming_status, TB_Booking_Service::ALLOWED_DEP_STATUSES, true )
			? $incoming_status
			: (string) $dep->status;

		if ( $incoming_version < $current_version ) {
			TB_Database::commit();
			return array(
				'outcome'         => 'ignored_stale',
				'current_version' => $current_version,
			);
		}

		if ( $incoming_version === $current_version ) {
			$has_drift = $allow_same_version_drift_heal && (
				$new_cap !== (int) $dep->capacity
				|| $new_booked !== (int) $dep->booked_seats
				|| $new_status !== (string) $dep->status
			);
			if ( ! $has_drift ) {
				TB_Database::commit();
				return array(
					'outcome'         => $allow_same_version_drift_heal ? 'unchanged' : 'ignored_stale',
					'current_version' => $current_version,
				);
			}
		}

		$target_sup_version = max( $current_version, $incoming_version );
		$now                = gmdate( 'Y-m-d H:i:s' );

		$updated = $wpdb->update(
			$departures_table,
			array(
				'capacity'         => $new_cap,
				'booked_seats'     => $new_booked,
				'status'           => $new_status,
				'supplier_version' => $target_sup_version,
				'last_synced_at'   => $now,
				'version'          => (int) $dep->version + 1,
				'updated_at'       => $now,
			),
			array( 'id' => (int) $dep->id ),
			array( '%d', '%d', '%s', '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			TB_Database::rollback();
			return array( 'outcome' => 'update_failed' );
		}

		TB_Database::commit();

		return array(
			'outcome'               => 'updated',
			'departure_id'          => (int) $dep->id,
			'supplier_departure_id' => $supplier_dep_id,
			'capacity'              => $new_cap,
			'booked_seats'          => $new_booked,
			'remaining_seats'       => max( 0, $new_cap - $new_booked ),
			'supplier_version'      => $target_sup_version,
		);
	}

	/**
	 * Layer A: Handle inbound HMAC-SHA256 signed supplier webhook.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_webhook( WP_REST_Request $request ) {
		global $wpdb;

		$raw_body   = (string) $request->get_body();
		$ts_header  = trim( (string) $request->get_header( 'x-supplier-timestamp' ) );
		$sig_header = trim( (string) $request->get_header( 'x-supplier-signature' ) );
		$evt_header = trim( (string) $request->get_header( 'x-supplier-event-id' ) );

		// 1. Validate timestamp replay window (±300 seconds).
		if ( '' === $ts_header || ! preg_match( '/^\d+$/', $ts_header ) ) {
			self::log_event( 'inbound', 'webhook', '', 0, 401, 'unauthorized', 'Missing or malformed X-Supplier-Timestamp.' );
			return new WP_Error( 'invalid_timestamp', __( 'Missing or malformed webhook timestamp.', 'tour-booking' ), array( 'status' => 401 ) );
		}

		$timestamp = (int) $ts_header;
		if ( abs( time() - $timestamp ) > self::MAX_TIMESTAMP_SKEW ) {
			self::log_event( 'inbound', 'webhook', '', 0, 401, 'unauthorized', sprintf( 'Webhook timestamp %d outside ±%ds window.', $timestamp, self::MAX_TIMESTAMP_SKEW ) );
			return new WP_Error( 'expired_timestamp', __( 'Webhook timestamp is outside the allowed replay window.', 'tour-booking' ), array( 'status' => 401 ) );
		}

		// 2. Verify HMAC-SHA256 signature over `${timestamp}.${rawBody}`.
		$secret = self::get_webhook_secret();
		if ( '' === $secret || '' === $sig_header ) {
			self::log_event( 'inbound', 'webhook', '', 0, 401, 'unauthorized', 'Missing webhook signature or secret.' );
			return new WP_Error( 'invalid_signature', __( 'Missing webhook signature.', 'tour-booking' ), array( 'status' => 401 ) );
		}

		$expected_sig = 'sha256=' . hash_hmac( 'sha256', $ts_header . '.' . $raw_body, $secret );
		if ( ! hash_equals( strtolower( $expected_sig ), strtolower( $sig_header ) ) ) {
			self::log_event( 'inbound', 'webhook', '', 0, 401, 'unauthorized', 'Invalid HMAC-SHA256 webhook signature.' );
			return new WP_Error( 'invalid_signature', __( 'Invalid webhook signature.', 'tour-booking' ), array( 'status' => 401 ) );
		}

		// 3. Parse JSON payload.
		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			self::log_event( 'inbound', 'webhook', '', 0, 400, 'error', 'Malformed webhook JSON body.' );
			return new WP_Error( 'invalid_payload', __( 'Invalid webhook JSON payload.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$event_id    = sanitize_text_field( trim( (string) ( $payload['event_id'] ?? $evt_header ) ) );
		$event_type  = sanitize_key( (string) ( $payload['event_type'] ?? 'inventory_updated' ) );
		$sup_dep_id  = sanitize_text_field( trim( (string) ( $payload['supplier_departure_id'] ?? '' ) ) );
		$version     = isset( $payload['version'] ) ? (int) $payload['version'] : 0;

		if ( '' === $event_id || '' === $sup_dep_id || $version <= 0 ) {
			self::log_event( 'inbound', 'webhook', $sup_dep_id, 0, 400, 'error', 'Missing event_id, supplier_departure_id, or positive version.' );
			return new WP_Error( 'invalid_payload', __( 'Webhook requires event_id, supplier_departure_id, and positive version.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$webhook_table    = TB_Database::webhook_events_table();
		$departures_table = TB_Database::departures_table();
		$payload_hash     = hash( 'sha256', $raw_body );
		$now              = gmdate( 'Y-m-d H:i:s' );

		if ( ! TB_Database::begin_transaction() ) {
			return new WP_Error( 'transaction_failed', __( 'Could not start webhook transaction.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		// 4. Deduplicate event_id atomically inside transaction.
		$existing_event_id = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$webhook_table} WHERE event_id = %s", $event_id )
		);
		if ( $existing_event_id ) {
			TB_Database::commit();
			self::log_event( 'inbound', 'webhook', $sup_dep_id, 0, 200, 'duplicate', sprintf( 'Duplicate webhook event %s ignored.', $event_id ) );
			return rest_ensure_response(
				array(
					'ok'        => true,
					'duplicate' => true,
					'event_id'  => $event_id,
				)
			);
		}

		$inserted = $wpdb->insert(
			$webhook_table,
			array(
				'event_id'              => substr( $event_id, 0, 96 ),
				'event_type'            => substr( $event_type, 0, 64 ),
				'supplier_departure_id' => substr( $sup_dep_id, 0, 64 ),
				'supplier_version'      => $version,
				'payload_hash'          => $payload_hash,
				'status'                => 'received',
				'created_at'            => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			TB_Database::rollback();
			self::log_event( 'inbound', 'webhook', $sup_dep_id, 0, 200, 'duplicate', sprintf( 'Duplicate webhook event %s race ignored.', $event_id ) );
			return rest_ensure_response(
				array(
					'ok'        => true,
					'duplicate' => true,
					'event_id'  => $event_id,
				)
			);
		}

		// 5. Lock departure row and enforce monotonic version guard.
		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$dep         = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$departures_table} WHERE supplier_departure_id = %s{$lock_clause}",
				$sup_dep_id
			)
		);

		if ( ! $dep ) {
			$wpdb->update(
				$webhook_table,
				array( 'status' => 'unknown_departure' ),
				array( 'event_id' => $event_id ),
				array( '%s' ),
				array( '%s' )
			);
			TB_Database::commit();
			self::log_event( 'inbound', 'webhook', $sup_dep_id, 0, 200, 'ignored_unknown', sprintf( 'No local departure mapped to %s.', $sup_dep_id ) );
			return rest_ensure_response(
				array(
					'ok'       => true,
					'ignored'  => true,
					'event_id' => $event_id,
				)
			);
		}

		$current_version = (int) $dep->supplier_version;
		if ( $version <= $current_version ) {
			$wpdb->update(
				$webhook_table,
				array( 'status' => 'ignored_stale' ),
				array( 'event_id' => $event_id ),
				array( '%s' ),
				array( '%s' )
			);
			TB_Database::commit();
			self::log_event(
				'inbound',
				'webhook',
				$sup_dep_id,
				0,
				200,
				'ignored_stale',
				sprintf( 'Ignored stale version %d <= local supplier_version %d.', $version, $current_version )
			);
			return rest_ensure_response(
				array(
					'ok'              => true,
					'ignored_stale'   => true,
					'event_id'        => $event_id,
					'version'         => $version,
					'current_version' => $current_version,
				)
			);
		}

		$new_cap = ( isset( $payload['capacity'] ) && (int) $payload['capacity'] >= 1 )
			? (int) $payload['capacity']
			: (int) $dep->capacity;

		if ( isset( $payload['booked_seats'] ) ) {
			$new_booked = max( 0, min( $new_cap, (int) $payload['booked_seats'] ) );
		} elseif ( isset( $payload['remaining_seats'] ) ) {
			$rem        = max( 0, min( $new_cap, (int) $payload['remaining_seats'] ) );
			$new_booked = max( 0, $new_cap - $rem );
		} else {
			$new_booked = (int) $dep->booked_seats;
		}

		$incoming_status = isset( $payload['status'] ) ? sanitize_key( (string) $payload['status'] ) : '';
		$new_status      = in_array( $incoming_status, TB_Booking_Service::ALLOWED_DEP_STATUSES, true )
			? $incoming_status
			: (string) $dep->status;

		$dep_updated = $wpdb->update(
			$departures_table,
			array(
				'capacity'         => $new_cap,
				'booked_seats'     => $new_booked,
				'status'           => $new_status,
				'supplier_version' => $version,
				'last_synced_at'   => $now,
				'version'          => (int) $dep->version + 1,
				'updated_at'       => $now,
			),
			array( 'id' => (int) $dep->id ),
			array( '%d', '%d', '%s', '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $dep_updated ) {
			TB_Database::rollback();
			self::log_event( 'inbound', 'webhook', $sup_dep_id, 0, 500, 'error', 'Failed to update local departure during webhook.' );
			return new WP_Error( 'departure_update_failed', __( 'Failed to update departure inventory.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		$wpdb->update(
			$webhook_table,
			array( 'status' => 'processed' ),
			array( 'event_id' => $event_id ),
			array( '%s' ),
			array( '%s' )
		);

		if ( ! TB_Database::commit() ) {
			TB_Database::rollback();
			return new WP_Error( 'transaction_commit_failed', __( 'Failed to commit webhook update.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		self::log_event(
			'inbound',
			'webhook',
			$sup_dep_id,
			0,
			200,
			'ok',
			sprintf( 'Applied webhook %s v%d (%d/%d booked).', $event_id, $version, $new_booked, $new_cap )
		);

		return rest_ensure_response(
			array(
				'ok'                    => true,
				'synced'                => true,
				'event_id'              => $event_id,
				'supplier_departure_id' => $sup_dep_id,
				'supplier_version'      => $version,
				'capacity'              => $new_cap,
				'booked_seats'          => $new_booked,
				'remaining_seats'       => max( 0, $new_cap - $new_booked ),
			)
		);
	}

	/**
	 * Layer B pre-hold availability check against live supplier departure endpoint.
	 *
	 * @return true|WP_Error
	 */
	public static function check_live_availability( array $departure, int $seats ) {
		$sup_dep_id = trim( (string) ( $departure['supplier_departure_id'] ?? '' ) );
		if ( '' === $sup_dep_id || ! self::is_configured() ) {
			return true;
		}

		$resp = self::request_supplier(
			'GET',
			'/v1/departures/' . rawurlencode( $sup_dep_id ),
			null,
			array(),
			1
		);

		if ( 404 === (int) $resp['http_status'] ) {
			return true;
		}

		if ( ! $resp['ok'] || ! is_array( $resp['data'] ) ) {
			self::log_event( 'outbound', 'availability_check', $sup_dep_id, 0, (int) $resp['http_status'], 'error', (string) $resp['error'] );
			return true;
		}

		$sup_dep = is_array( $resp['data']['departure'] ?? null ) ? $resp['data']['departure'] : $resp['data'];
		self::sync_departure_from_payload( $sup_dep_id, $sup_dep, true );

		$sup_status    = sanitize_key( (string) ( $sup_dep['status'] ?? 'active' ) );
		$sup_remaining = isset( $sup_dep['remaining_seats'] )
			? (int) $sup_dep['remaining_seats']
			: max( 0, (int) ( $sup_dep['capacity'] ?? 0 ) - (int) ( $sup_dep['booked_seats'] ?? 0 ) );

		if ( 'active' !== $sup_status || $sup_remaining < $seats ) {
			self::log_event(
				'outbound',
				'availability_check',
				$sup_dep_id,
				0,
				409,
				'conflict',
				sprintf( 'Supplier has %d remaining seats, requested %d.', $sup_remaining, $seats )
			);
			return new WP_Error(
				'insufficient_seats',
				__( 'Not enough seats remaining for this departure at the supplier.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}

		self::log_event(
			'outbound',
			'availability_check',
			$sup_dep_id,
			0,
			200,
			'ok',
			sprintf( 'Live supplier check OK (%d remaining >= %d requested).', $sup_remaining, $seats )
		);

		return true;
	}

	/**
	 * Layer B outbound booking confirmation with deterministic Idempotency-Key and retries.
	 *
	 * @return array|WP_Error
	 */
	public static function confirm_booking( array $booking, array $departure ) {
		$sup_dep_id = trim( (string) ( $departure['supplier_departure_id'] ?? '' ) );
		if ( '' === $sup_dep_id || ! self::is_configured() ) {
			return array( 'skipped' => true );
		}

		$booking_id  = (int) ( $booking['id'] ?? 0 );
		$booking_ref = (string) ( $booking['booking_ref'] ?? '' );
		$seats       = max( 1, (int) ( $booking['seats'] ?? 1 ) );
		$idem_key    = 'tb-confirm-' . $booking_ref;

		$payload = array(
			'supplier_departure_id' => $sup_dep_id,
			'booking_ref'           => $booking_ref,
			'seats'                 => $seats,
		);
		if ( ! empty( $booking['supplier_hold_id'] ) ) {
			$payload['hold_id'] = (string) $booking['supplier_hold_id'];
		}

		$resp = self::request_supplier(
			'POST',
			'/v1/bookings/confirm',
			$payload,
			array( 'Idempotency-Key' => $idem_key ),
			self::MAX_RETRY_ATTEMPTS
		);

		if ( $resp['ok'] && is_array( $resp['data'] ) ) {
			if ( is_array( $resp['data']['departure'] ?? null ) ) {
				self::sync_departure_from_payload( $sup_dep_id, $resp['data']['departure'], true );
			}
			$sup_booking_id = sanitize_text_field( (string) ( $resp['data']['supplier_booking_id'] ?? '' ) );
			self::log_event(
				'outbound',
				'confirm_booking',
				$sup_dep_id,
				$booking_id,
				(int) $resp['http_status'],
				'ok',
				sprintf( 'Confirmed booking %s on supplier (%s) in %d attempt(s).', $booking_ref, $sup_booking_id, (int) $resp['attempts'] )
			);
			return array(
				'ok'                  => true,
				'supplier_booking_id' => $sup_booking_id,
				'departure'           => $resp['data']['departure'] ?? null,
			);
		}

		if ( 409 === (int) $resp['http_status'] ) {
			$sup_dep = null;
			if ( is_array( $resp['data'] ?? null ) ) {
				if ( is_array( $resp['data']['departure'] ?? null ) ) {
					$sup_dep = $resp['data']['departure'];
				} elseif ( isset( $resp['data']['remaining_seats'] ) || isset( $resp['data']['booked_seats'] ) ) {
					$sup_dep = $resp['data'];
				}
			}

			self::log_event(
				'conflict',
				'confirm_booking',
				$sup_dep_id,
				$booking_id,
				409,
				'conflict',
				sprintf( '409 Conflict confirming %s on supplier: %s', $booking_ref, (string) $resp['error'] )
			);

			return new WP_Error(
				'sync_conflict',
				__( 'Supplier reported insufficient seats (409 Conflict) during confirmation.', 'tour-booking' ),
				array(
					'status'             => 409,
					'supplier_data'      => $resp['data'],
					'supplier_departure' => $sup_dep,
				)
			);
		}

		self::log_event(
			'outbound',
			'confirm_booking',
			$sup_dep_id,
			$booking_id,
			(int) $resp['http_status'],
			'error',
			sprintf( 'Failed confirming %s after %d attempt(s): %s', $booking_ref, (int) $resp['attempts'], (string) $resp['error'] )
		);

		return new WP_Error(
			'supplier_sync_failed',
			__( 'Could not confirm booking with external supplier.', 'tour-booking' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Layer B outbound booking release/cancellation with deterministic Idempotency-Key.
	 *
	 * @return array|WP_Error
	 */
	public static function release_booking( array $booking, array $departure ) {
		$sup_dep_id = trim( (string) ( $departure['supplier_departure_id'] ?? '' ) );
		if ( '' === $sup_dep_id || ! self::is_configured() ) {
			return array( 'skipped' => true );
		}

		$booking_id     = (int) ( $booking['id'] ?? 0 );
		$booking_ref    = (string) ( $booking['booking_ref'] ?? '' );
		$sup_booking_id = (string) ( $booking['supplier_booking_id'] ?? '' );
		$sup_hold_id    = (string) ( $booking['supplier_hold_id'] ?? '' );
		$sync_status    = (string) ( $booking['sync_status'] ?? 'local' );

		if ( '' === $sup_booking_id && '' === $sup_hold_id && 'confirmed' !== $sync_status ) {
			return array( 'skipped' => true );
		}

		$idem_key = 'tb-release-' . $booking_ref;
		$resp     = self::request_supplier(
			'POST',
			'/v1/bookings/release',
			array(
				'supplier_booking_id'   => $sup_booking_id,
				'hold_id'               => $sup_hold_id,
				'booking_ref'           => $booking_ref,
				'supplier_departure_id' => $sup_dep_id,
				'seats'                 => max( 1, (int) ( $booking['seats'] ?? 1 ) ),
			),
			array( 'Idempotency-Key' => $idem_key ),
			self::MAX_RETRY_ATTEMPTS
		);

		if ( $resp['ok'] && is_array( $resp['data'] ) ) {
			if ( is_array( $resp['data']['departure'] ?? null ) ) {
				self::sync_departure_from_payload( $sup_dep_id, $resp['data']['departure'], true );
			}
			self::log_event(
				'outbound',
				'release_booking',
				$sup_dep_id,
				$booking_id,
				(int) $resp['http_status'],
				'ok',
				sprintf( 'Released booking %s at supplier.', $booking_ref )
			);
			return array(
				'ok'        => true,
				'departure' => $resp['data']['departure'] ?? null,
			);
		}

		self::log_event(
			'outbound',
			'release_booking',
			$sup_dep_id,
			$booking_id,
			(int) $resp['http_status'],
			'error',
			sprintf( 'Failed releasing %s: %s', $booking_ref, (string) $resp['error'] )
		);

		return new WP_Error(
			'supplier_release_failed',
			__( 'Failed to release booking seats at supplier.', 'tour-booking' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Fetch live supplier /health status for Admin diagnostics.
	 */
	public static function get_supplier_health(): array {
		if ( ! self::is_configured() ) {
			return array(
				'configured' => false,
				'reachable'  => false,
				'url'        => '',
				'error'      => 'TB_SUPPLIER_URL is not configured.',
			);
		}

		$resp = self::request_supplier( 'GET', '/health', null, array(), 1 );
		return array(
			'configured'  => true,
			'reachable'   => (bool) $resp['ok'],
			'http_status' => (int) $resp['http_status'],
			'url'         => self::get_supplier_url(),
			'data'        => $resp['data'],
			'error'       => $resp['ok'] ? '' : (string) $resp['error'],
		);
	}

	/**
	 * Layer C: Pull all departures from supplier and reconcile any version or seat drift.
	 *
	 * @return array|WP_Error
	 */
	public static function reconcile_all() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'supplier_not_configured', __( 'Supplier URL is not configured.', 'tour-booking' ), array( 'status' => 503 ) );
		}

		$resp = self::request_supplier( 'GET', '/v1/departures', null, array(), 2 );
		if ( ! $resp['ok'] || ! is_array( $resp['data'] ) || ! is_array( $resp['data']['departures'] ?? null ) ) {
			self::log_event(
				'reconcile',
				'reconcile_pull',
				'',
				0,
				(int) $resp['http_status'],
				'error',
				'Failed to fetch departures from supplier: ' . (string) $resp['error']
			);
			return new WP_Error(
				'supplier_unreachable',
				__( 'Could not retrieve departures from supplier.', 'tour-booking' ),
				array( 'status' => 502 )
			);
		}

		$checked            = 0;
		$reconciled         = 0;
		$updated_departures = array();

		foreach ( $resp['data']['departures'] as $sup_dep ) {
			if ( ! is_array( $sup_dep ) || empty( $sup_dep['supplier_departure_id'] ) ) {
				continue;
			}
			$checked++;
			$sup_dep_id = sanitize_text_field( (string) $sup_dep['supplier_departure_id'] );
			$res        = self::sync_departure_from_payload( $sup_dep_id, $sup_dep, true );

			if ( 'updated' === ( $res['outcome'] ?? '' ) ) {
				$reconciled++;
				$updated_departures[] = $res;
				self::log_event(
					'reconcile',
					'reconcile_pull',
					$sup_dep_id,
					0,
					200,
					'reconciled',
					sprintf(
						'Healed drift to supplier v%d (%d/%d booked).',
						(int) $res['supplier_version'],
						(int) $res['booked_seats'],
						(int) $res['capacity']
					)
				);
			}
		}

		self::log_event(
			'reconcile',
			'reconcile_pull',
			'',
			0,
			200,
			'ok',
			sprintf( 'Reconcile pull checked %d supplier departures; updated %d.', $checked, $reconciled )
		);

		return array(
			'ok'                 => true,
			'checked'            => $checked,
			'reconciled'         => $reconciled,
			'updated_departures' => $updated_departures,
		);
	}
}
