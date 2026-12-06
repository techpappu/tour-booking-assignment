<?php
/**
 * Transactional booking and departure inventory service.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Booking_Service {

	const MIN_SEATS                 = 1;
	const MAX_SEATS                 = 50;
	const CANCELLATION_WINDOW_HOURS = 24;
	const HOLD_TTL_SECONDS          = 900;

	const HOLDING_STATUSES         = array( 'confirmed', 'pending_payment' );
	const RELEASED_STATUSES        = array( 'cancelled', 'refunded', 'expired', 'sync_conflict', 'refund_required' );
	const ALLOWED_BOOKING_STATUSES = array( 'confirmed', 'pending_payment', 'cancelled', 'refunded', 'expired', 'sync_conflict', 'refund_required' );
	const ALLOWED_DEP_STATUSES     = array( 'active', 'inactive', 'cancelled' );

	/**
	 * Get customer cancellation window in hours before departure.
	 */
	public static function get_cancellation_window_hours(): int {
		return defined( 'TB_CANCELLATION_WINDOW_HOURS' )
			? max( 0, (int) TB_CANCELLATION_WINDOW_HOURS )
			: self::CANCELLATION_WINDOW_HOURS;
	}

	/**
	 * Sanitize single-line plain text while preserving printable characters for proper output escaping.
	 */
	public static function sanitize_plain_text( $value, int $max_len = 190 ): string {
		$str = wp_check_invalid_utf8( (string) $value );
		$str = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $str );
		$str = trim( preg_replace( '/\s{2,}/', ' ', (string) $str ) );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $str, 0, $max_len, 'UTF-8' );
		}
		return substr( $str, 0, $max_len );
	}

	/**
	 * Format integer cents into USD display string.
	 */
	public static function format_price_cents( int $cents ): string {
		return '$' . number_format( $cents / 100, 2 );
	}

	/**
	 * Normalize a date/time string into UTC MySQL DATETIME (`Y-m-d H:i:s`).
	 */
	public static function normalize_datetime_utc( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		$utc     = new DateTimeZone( 'UTC' );
		$formats = array(
			'Y-m-d H:i:s',
			'Y-m-d H:i',
			'Y-m-d\TH:i:s',
			'Y-m-d\TH:i',
			DateTimeInterface::ATOM,
		);

		foreach ( $formats as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( $fmt, $raw, $utc );
			if ( $dt instanceof DateTimeImmutable ) {
				return $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			}
		}

		try {
			$dt = new DateTimeImmutable( $raw, $utc );
			return $dt->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Generate a collision-resistant booking reference.
	 */
	private static function generate_booking_ref(): string {
		try {
			$suffix = strtoupper( bin2hex( random_bytes( 3 ) ) );
		} catch ( Exception $e ) {
			$suffix = strtoupper( substr( wp_hash( wp_rand() . microtime() ), 0, 6 ) );
		}
		return 'TB-' . gmdate( 'ymd' ) . '-' . $suffix;
	}

	/**
	 * Create a booking atomically inside a database transaction.
	 *
	 * @param int   $departure_id Departure row ID.
	 * @param mixed $seats        Seat count (1..50).
	 * @param array $customer_data Customer details (customer_name, customer_email, customer_phone, notes).
	 * @param array $options      Optional user_id, status, hold_expires_at.
	 * @return array|WP_Error
	 */
	public static function create_booking( $departure_id, $seats, array $customer_data, array $options = array() ) {
		global $wpdb;

		$departure_id = absint( $departure_id );
		if ( $departure_id <= 0 ) {
			return new WP_Error(
				'invalid_departure',
				__( 'A valid departure ID is required.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		if ( is_bool( $seats ) || is_array( $seats ) || is_object( $seats ) || false === filter_var( $seats, FILTER_VALIDATE_INT ) ) {
			return new WP_Error(
				'invalid_seats',
				__( 'Seats must be an integer between 1 and 50.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}
		$seats = (int) $seats;
		if ( $seats < self::MIN_SEATS || $seats > self::MAX_SEATS ) {
			return new WP_Error(
				'invalid_seats',
				__( 'Seats must be between 1 and 50.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$customer_name  = self::sanitize_plain_text( $customer_data['customer_name'] ?? '', 190 );
		$customer_email = sanitize_email( (string) ( $customer_data['customer_email'] ?? '' ) );
		$customer_phone = self::sanitize_plain_text( $customer_data['customer_phone'] ?? '', 64 );
		$notes          = sanitize_textarea_field( (string) ( $customer_data['notes'] ?? '' ) );

		if ( '' === $customer_name ) {
			return new WP_Error(
				'invalid_customer_name',
				__( 'Customer name is required.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}
		if ( ! is_email( $customer_email ) ) {
			return new WP_Error(
				'invalid_customer_email',
				__( 'A valid customer email address is required.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$initial_status = isset( $options['status'] ) ? sanitize_key( (string) $options['status'] ) : 'confirmed';
		if ( ! in_array( $initial_status, self::HOLDING_STATUSES, true ) ) {
			return new WP_Error(
				'invalid_status',
				__( 'Invalid initial booking status.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$user_id         = isset( $options['user_id'] ) ? absint( $options['user_id'] ) : get_current_user_id();
		$wc_order_id     = isset( $options['wc_order_id'] ) ? absint( $options['wc_order_id'] ) : 0;
		$sync_status     = isset( $options['sync_status'] ) ? sanitize_key( (string) $options['sync_status'] ) : 'local';
		$custom_ref      = isset( $options['booking_ref'] ) ? strtoupper( sanitize_text_field( trim( (string) $options['booking_ref'] ) ) ) : '';
		$custom_ref      = preg_match( '/^[A-Z0-9\-]{4,32}$/', $custom_ref ) ? $custom_ref : '';
		$hold_expires_at = null;
		if ( ! empty( $options['hold_expires_at'] ) ) {
			$hold_expires_at = self::normalize_datetime_utc( (string) $options['hold_expires_at'] );
		}

		$departures_table = TB_Database::departures_table();
		$bookings_table   = TB_Database::bookings_table();

		if ( ! TB_Database::begin_transaction() ) {
			return new WP_Error(
				'transaction_failed',
				__( 'Could not start database transaction.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$departure   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$departures_table} WHERE id = %d{$lock_clause}",
				$departure_id
			)
		);

		if ( ! $departure ) {
			TB_Database::rollback();
			return new WP_Error(
				'departure_not_found',
				__( 'Departure not found.', 'tour-booking' ),
				array( 'status' => 404 )
			);
		}

		$tour_id = (int) $departure->tour_id;
		$tour    = get_post( $tour_id );
		if ( ! $tour || TB_Post_Types::POST_TYPE !== $tour->post_type || 'publish' !== $tour->post_status ) {
			TB_Database::rollback();
			return new WP_Error(
				'tour_unavailable',
				__( 'Tour is not available for booking.', 'tour-booking' ),
				array( 'status' => 404 )
			);
		}

		if ( 'active' !== $departure->status ) {
			TB_Database::rollback();
			return new WP_Error(
				'departure_inactive',
				__( 'This departure is not currently active.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}

		$departure_ts = strtotime( $departure->departure_date . ' UTC' );
		if ( false === $departure_ts || $departure_ts <= time() ) {
			TB_Database::rollback();
			return new WP_Error(
				'departure_in_past',
				__( 'Cannot book a departure that has already passed.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$now     = gmdate( 'Y-m-d H:i:s' );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$departures_table}
				 SET booked_seats = booked_seats + %d,
				     version = version + 1,
				     updated_at = %s
				 WHERE id = %d
				   AND status = 'active'
				   AND capacity >= (booked_seats + %d)",
				$seats,
				$now,
				$departure_id,
				$seats
			)
		);

		if ( 1 !== (int) $updated ) {
			TB_Database::rollback();
			return new WP_Error(
				'insufficient_seats',
				__( 'Not enough seats remaining for this departure.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}

		// Always calculate unit and total prices server-side from authoritative departure record.
		$unit_price_cents = (int) $departure->price_cents;
		$total_cents      = $unit_price_cents * $seats;

		$inserted   = false;
		$booking_id = 0;
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$booking_ref = ( 0 === $attempt && '' !== $custom_ref ) ? $custom_ref : self::generate_booking_ref();
			$insert_data = array(
				'booking_ref'      => $booking_ref,
				'departure_id'     => $departure_id,
				'tour_id'          => $tour_id,
				'user_id'          => $user_id,
				'customer_name'    => $customer_name,
				'customer_email'   => $customer_email,
				'customer_phone'   => $customer_phone,
				'seats'            => $seats,
				'unit_price_cents' => $unit_price_cents,
				'total_cents'      => $total_cents,
				'status'           => $initial_status,
				'notes'            => $notes,
				'wc_order_id'      => $wc_order_id,
				'sync_status'      => $sync_status,
				'created_at'       => $now,
				'updated_at'       => $now,
			);
			$formats     = array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s' );

			if ( null !== $hold_expires_at ) {
				$insert_data['hold_expires_at'] = $hold_expires_at;
				$formats[]                      = '%s';
			}

			$inserted = $wpdb->insert( $bookings_table, $insert_data, $formats );
			if ( false !== $inserted && $wpdb->insert_id > 0 ) {
				$booking_id = (int) $wpdb->insert_id;
				break;
			}
		}

		if ( false === $inserted || $booking_id <= 0 ) {
			TB_Database::rollback();
			return new WP_Error(
				'booking_insert_failed',
				__( 'Could not save booking record.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		if ( ! TB_Database::commit() ) {
			TB_Database::rollback();
			return new WP_Error(
				'transaction_commit_failed',
				__( 'Could not commit booking transaction.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		$created_booking = self::get_booking( $booking_id );
		$sup_dep_id      = isset( $departure->supplier_departure_id ) ? trim( (string) $departure->supplier_departure_id ) : '';
		if (
			$created_booking
			&& 'confirmed' === $initial_status
			&& empty( $options['skip_supplier_sync'] )
			&& '' !== $sup_dep_id
			&& class_exists( 'TB_Supplier_Sync' )
			&& TB_Supplier_Sync::is_configured()
		) {
			$dep_arr = self::get_departure( $departure_id );
			$sup_res = $dep_arr ? TB_Supplier_Sync::confirm_booking( $created_booking, $dep_arr ) : array( 'skipped' => true );
			if ( is_wp_error( $sup_res ) ) {
				$err_code = $sup_res->get_error_code();
				$err_data = $sup_res->get_error_data();
				if ( 'sync_conflict' === $err_code ) {
					$sup_dep_payload = is_array( $err_data['supplier_departure'] ?? null ) ? $err_data['supplier_departure'] : null;
					self::mark_booking_sync_conflict( $booking_id, 0, $sup_dep_id, $sup_dep_payload );
					return new WP_Error(
						'insufficient_seats',
						__( 'Not enough seats remaining for this departure at the supplier.', 'tour-booking' ),
						array( 'status' => 409 )
					);
				}

				self::mark_booking_sync_failed_and_release( $booking_id );
				return $sup_res;
			}

			if ( ! empty( $sup_res['ok'] ) ) {
				$wpdb->update(
					$bookings_table,
					array(
						'supplier_booking_id' => (string) ( $sup_res['supplier_booking_id'] ?? '' ),
						'sync_status'         => 'confirmed',
						'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'id' => $booking_id ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);
				$created_booking = self::get_booking( $booking_id );
			}
		}

		return $created_booking;
	}

	/**
	 * Idempotently cancel a booking and release reserved seats.
	 *
	 * @param int $booking_id Booking row ID.
	 * @return array|WP_Error
	 */
	public static function cancel_booking( int $booking_id ) {
		return self::update_status( $booking_id, 'cancelled' );
	}

	/**
	 * Release seats atomically inside an open transaction.
	 *
	 * @return true|WP_Error
	 */
	private static function release_seats_in_tx( int $departure_id, int $seats, string $now ) {
		global $wpdb;

		$departures_table = TB_Database::departures_table();
		// ANSI SQL seat release compatible with both MySQL 8.0 and SQLite.
		$released = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$departures_table}
				 SET booked_seats = CASE WHEN booked_seats >= %d THEN booked_seats - %d ELSE 0 END,
				     version = version + 1,
				     updated_at = %s
				 WHERE id = %d",
				$seats,
				$seats,
				$now,
				$departure_id
			)
		);
		if ( false === $released ) {
			return new WP_Error(
				'seat_release_failed',
				__( 'Failed to release departure seats.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}
		return true;
	}

	/**
	 * Reserve seats atomically for an active future departure inside an open transaction.
	 *
	 * @return true|WP_Error
	 */
	private static function reserve_seats_in_tx( int $departure_id, int $seats, string $now ) {
		global $wpdb;

		$departures_table = TB_Database::departures_table();
		$lock_clause      = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$departure        = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$departures_table} WHERE id = %d{$lock_clause}",
				$departure_id
			)
		);
		if ( ! $departure || 'active' !== $departure->status ) {
			return new WP_Error(
				'departure_inactive',
				__( 'Cannot confirm booking for an inactive departure.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}
		$departure_ts = strtotime( $departure->departure_date . ' UTC' );
		if ( false === $departure_ts || $departure_ts <= time() ) {
			return new WP_Error(
				'departure_in_past',
				__( 'Cannot confirm booking for a past departure.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}
		$reserved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$departures_table}
				 SET booked_seats = booked_seats + %d,
				     version = version + 1,
				     updated_at = %s
				 WHERE id = %d
				   AND status = 'active'
				   AND capacity >= (booked_seats + %d)",
				$seats,
				$now,
				$departure_id,
				$seats
			)
		);
		if ( 1 !== (int) $reserved ) {
			return new WP_Error(
				'insufficient_seats',
				__( 'Insufficient remaining seats to confirm booking.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}
		return true;
	}

	/**
	 * Transition booking status safely inside a transaction.
	 *
	 * @param int    $booking_id Booking row ID.
	 * @param string $status     Target booking status.
	 * @return array|WP_Error
	 */
	public static function update_status( int $booking_id, string $status ) {
		global $wpdb;

		$booking_id = absint( $booking_id );
		$status     = sanitize_key( $status );

		if ( $booking_id <= 0 ) {
			return new WP_Error(
				'invalid_booking',
				__( 'Invalid booking ID.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		if ( ! in_array( $status, self::ALLOWED_BOOKING_STATUSES, true ) ) {
			return new WP_Error(
				'invalid_status',
				__( 'Invalid booking status.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$bookings_table = TB_Database::bookings_table();

		if ( ! TB_Database::begin_transaction() ) {
			return new WP_Error(
				'transaction_failed',
				__( 'Could not start database transaction.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$booking     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$bookings_table} WHERE id = %d{$lock_clause}",
				$booking_id
			)
		);

		if ( ! $booking ) {
			TB_Database::rollback();
			return new WP_Error(
				'booking_not_found',
				__( 'Booking not found.', 'tour-booking' ),
				array( 'status' => 404 )
			);
		}

		// Idempotent no-op if already in target status.
		if ( $booking->status === $status ) {
			TB_Database::commit();
			return self::get_booking( $booking_id );
		}

		$was_holding         = in_array( $booking->status, self::HOLDING_STATUSES, true );
		$will_hold           = in_array( $status, self::HOLDING_STATUSES, true );
		$prev_sup_booking_id = (string) ( $booking->supplier_booking_id ?? '' );
		$prev_sync_status    = (string) ( $booking->sync_status ?? 'local' );
		$departure_id        = (int) $booking->departure_id;
		$now                 = gmdate( 'Y-m-d H:i:s' );

		if ( $was_holding && ! $will_hold ) {
			$released = self::release_seats_in_tx( $departure_id, (int) $booking->seats, $now );
			if ( is_wp_error( $released ) ) {
				TB_Database::rollback();
				return $released;
			}
		} elseif ( ! $was_holding && $will_hold ) {
			$reserved = self::reserve_seats_in_tx( $departure_id, (int) $booking->seats, $now );
			if ( is_wp_error( $reserved ) ) {
				TB_Database::rollback();
				return $reserved;
			}
		}

		$updated = $wpdb->update(
			$bookings_table,
			array(
				'status'     => $status,
				'updated_at' => $now,
			),
			array( 'id' => $booking_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			TB_Database::rollback();
			return new WP_Error(
				'booking_update_failed',
				__( 'Failed to update booking status.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		if ( ! TB_Database::commit() ) {
			TB_Database::rollback();
			return new WP_Error(
				'transaction_commit_failed',
				__( 'Failed to commit status update.', 'tour-booking' ),
				array( 'status' => 500 )
			);
		}

		$updated_booking = self::get_booking( $booking_id );

		if (
			$updated_booking
			&& $was_holding
			&& ! $will_hold
			&& in_array( $status, array( 'cancelled', 'refunded' ), true )
			&& ( 'confirmed' === $prev_sync_status || '' !== $prev_sup_booking_id )
			&& class_exists( 'TB_Supplier_Sync' )
			&& TB_Supplier_Sync::is_configured()
		) {
			$dep = self::get_departure( $departure_id );
			if ( $dep && '' !== (string) ( $dep['supplier_departure_id'] ?? '' ) ) {
				$rel = TB_Supplier_Sync::release_booking( $updated_booking, $dep );
				if ( ! is_wp_error( $rel ) && ! empty( $rel['ok'] ) ) {
					$wpdb->update(
						$bookings_table,
						array(
							'sync_status' => 'released',
							'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
						),
						array( 'id' => $booking_id ),
						array( '%s', '%s' ),
						array( '%d' )
					);
					$updated_booking = self::get_booking( $booking_id );
				}
			}
		}

		if (
			$updated_booking
			&& 'confirmed' === $status
			&& 'confirmed' !== $prev_sync_status
			&& class_exists( 'TB_Supplier_Sync' )
			&& TB_Supplier_Sync::is_configured()
		) {
			$dep = self::get_departure( $departure_id );
			if ( $dep && '' !== (string) ( $dep['supplier_departure_id'] ?? '' ) ) {
				$sup_res = TB_Supplier_Sync::confirm_booking( $updated_booking, $dep );
				if ( is_wp_error( $sup_res ) ) {
					if ( 'sync_conflict' === $sup_res->get_error_code() ) {
						$err_data        = $sup_res->get_error_data();
						$sup_dep_payload = is_array( $err_data['supplier_departure'] ?? null ) ? $err_data['supplier_departure'] : null;
						self::mark_booking_sync_conflict( $booking_id, 0, (string) $dep['supplier_departure_id'], $sup_dep_payload );
						return new WP_Error(
							'sync_conflict',
							__( 'Supplier returned 409 Conflict during booking confirmation.', 'tour-booking' ),
							array( 'status' => 409 )
						);
					}
					return $sup_res;
				}
				if ( ! empty( $sup_res['ok'] ) ) {
					$wpdb->update(
						$bookings_table,
						array(
							'supplier_booking_id' => (string) ( $sup_res['supplier_booking_id'] ?? '' ),
							'sync_status'         => 'confirmed',
							'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
						),
						array( 'id' => $booking_id ),
						array( '%s', '%s', '%s' ),
						array( '%d' )
					);
					$updated_booking = self::get_booking( $booking_id );
				}
			}
		}

		return $updated_booking;
	}

	/**
	 * Expire a single stale `pending_payment` booking atomically and release its held seats.
	 */
	public static function expire_hold_by_id( int $booking_id ): bool {
		global $wpdb;

		$booking_id = absint( $booking_id );
		if ( $booking_id <= 0 ) {
			return false;
		}

		$bookings_table = TB_Database::bookings_table();
		if ( ! TB_Database::begin_transaction() ) {
			return false;
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$booking     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$bookings_table} WHERE id = %d{$lock_clause}",
				$booking_id
			)
		);

		$now = gmdate( 'Y-m-d H:i:s' );
		if (
			! $booking
			|| 'pending_payment' !== $booking->status
			|| empty( $booking->hold_expires_at )
			|| $booking->hold_expires_at > $now
		) {
			TB_Database::commit();
			return false;
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$bookings_table}
				 SET status = 'expired', updated_at = %s
				 WHERE id = %d AND status = 'pending_payment'",
				$now,
				$booking_id
			)
		);
		if ( 1 !== (int) $updated ) {
			TB_Database::rollback();
			return false;
		}

		$released = self::release_seats_in_tx( (int) $booking->departure_id, (int) $booking->seats, $now );
		if ( is_wp_error( $released ) ) {
			TB_Database::rollback();
			return false;
		}

		if ( ! TB_Database::commit() ) {
			TB_Database::rollback();
			return false;
		}

		return true;
	}

	/**
	 * Atomically expire all stale `pending_payment` holds whose `hold_expires_at <= UTC_NOW`
	 * and release their held seats back to `tb_departures`. Idempotent and concurrency-safe.
	 *
	 * @param int $limit Maximum holds to process per run.
	 * @return array{expired_count: int, expired_ids: int[]}
	 */
	public static function expire_stale_holds( int $limit = 200 ): array {
		global $wpdb;

		$bookings_table = TB_Database::bookings_table();
		$now            = gmdate( 'Y-m-d H:i:s' );
		$limit          = max( 1, min( 500, $limit ) );

		$candidate_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id
				 FROM {$bookings_table}
				 WHERE status = 'pending_payment'
				   AND hold_expires_at IS NOT NULL
				   AND hold_expires_at <= %s
				 ORDER BY id ASC
				 LIMIT %d",
				$now,
				$limit
			)
		);

		$expired_ids = array();
		if ( is_array( $candidate_ids ) ) {
			foreach ( $candidate_ids as $bid ) {
				$bid = (int) $bid;
				if ( $bid > 0 && self::expire_hold_by_id( $bid ) ) {
					$expired_ids[] = $bid;
				}
			}
		}

		return array(
			'expired_count' => count( $expired_ids ),
			'expired_ids'   => $expired_ids,
		);
	}

	/**
	 * Update `hold_expires_at` (UTC) for an active `pending_payment` hold (admin/test helper).
	 *
	 * @return array|WP_Error
	 */
	public static function set_hold_expiry( int $booking_id, int $offset_seconds ) {
		global $wpdb;

		$booking_id = absint( $booking_id );
		$booking    = self::get_booking( $booking_id );
		if ( ! $booking ) {
			return new WP_Error( 'booking_not_found', __( 'Booking not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}
		if ( 'pending_payment' !== $booking['status'] ) {
			return new WP_Error( 'invalid_status', __( 'Only pending_payment bookings have a hold expiration.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$offset_seconds  = max( -86400, min( 86400, $offset_seconds ) );
		$hold_expires_at = gmdate( 'Y-m-d H:i:s', time() + $offset_seconds );
		$bookings_table  = TB_Database::bookings_table();

		$updated = $wpdb->update(
			$bookings_table,
			array(
				'hold_expires_at' => $hold_expires_at,
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $booking_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'booking_update_failed', __( 'Could not update hold expiry.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		return self::get_booking( $booking_id );
	}

	/**
	 * Attach a WooCommerce order ID to an existing booking record.
	 *
	 * @return array|WP_Error
	 */
	public static function attach_wc_order( int $booking_id, int $order_id ) {
		global $wpdb;

		$booking_id = absint( $booking_id );
		$order_id   = absint( $order_id );
		if ( $booking_id <= 0 || $order_id <= 0 ) {
			return new WP_Error( 'invalid_args', __( 'Valid booking ID and order ID are required.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$bookings_table = TB_Database::bookings_table();
		$existing       = self::get_booking( $booking_id );
		if ( ! $existing ) {
			return new WP_Error( 'booking_not_found', __( 'Booking not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		$updated = $wpdb->update(
			$bookings_table,
			array(
				'wc_order_id' => $order_id,
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $booking_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'booking_update_failed', __( 'Failed to link WooCommerce order.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		return self::get_booking( $booking_id );
	}

	/**
	 * Transition a booking to `sync_conflict`, release any local held seats,
	 * optionally sync the local departure from supplier payload, and bump conflict count.
	 *
	 * @return array|null
	 */
	public static function mark_booking_sync_conflict(
		int $booking_id,
		int $order_id = 0,
		string $supplier_dep_id = '',
		?array $supplier_dep_payload = null
	): ?array {
		global $wpdb;

		$booking_id     = absint( $booking_id );
		$bookings_table = TB_Database::bookings_table();
		$now            = gmdate( 'Y-m-d H:i:s' );

		if ( $booking_id > 0 && TB_Database::begin_transaction() ) {
			$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
			$booking     = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$bookings_table} WHERE id = %d{$lock_clause}",
					$booking_id
				)
			);

			if ( $booking ) {
				$was_holding = in_array( $booking->status, self::HOLDING_STATUSES, true );
				$update_data = array(
					'status'          => 'sync_conflict',
					'sync_status'     => 'sync_conflict',
					'hold_expires_at' => null,
					'updated_at'      => $now,
				);
				$formats     = array( '%s', '%s', '%s', '%s' );

				if ( $order_id > 0 ) {
					$update_data['wc_order_id'] = $order_id;
					$formats[]                  = '%d';
				}

				$wpdb->update(
					$bookings_table,
					$update_data,
					array( 'id' => $booking_id ),
					$formats,
					array( '%d' )
				);

				if ( $was_holding ) {
					self::release_seats_in_tx( (int) $booking->departure_id, (int) $booking->seats, $now );
				}
			}

			TB_Database::commit();
		}

		if ( '' !== $supplier_dep_id && is_array( $supplier_dep_payload ) && class_exists( 'TB_Supplier_Sync' ) ) {
			TB_Supplier_Sync::sync_departure_from_payload( $supplier_dep_id, $supplier_dep_payload, true );
		}

		if ( class_exists( 'TB_Supplier_Sync' ) ) {
			TB_Supplier_Sync::increment_conflict_count();
		}

		return $booking_id > 0 ? self::get_booking( $booking_id ) : null;
	}

	/**
	 * Release local seat hold and mark a direct booking as failed when supplier cannot confirm.
	 */
	private static function mark_booking_sync_failed_and_release( int $booking_id ): void {
		global $wpdb;

		$booking_id     = absint( $booking_id );
		$bookings_table = TB_Database::bookings_table();
		$now            = gmdate( 'Y-m-d H:i:s' );

		if ( $booking_id <= 0 || ! TB_Database::begin_transaction() ) {
			return;
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$booking     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$bookings_table} WHERE id = %d{$lock_clause}",
				$booking_id
			)
		);

		if ( $booking && in_array( $booking->status, self::HOLDING_STATUSES, true ) ) {
			$wpdb->update(
				$bookings_table,
				array(
					'status'      => 'cancelled',
					'sync_status' => 'sync_failed',
					'updated_at'  => $now,
				),
				array( 'id' => $booking_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			self::release_seats_in_tx( (int) $booking->departure_id, (int) $booking->seats, $now );
		}

		TB_Database::commit();
	}

	/**
	 * Idempotently confirm a booking upon WooCommerce payment/order completion.
	 * Handles active holds without double-counting seats and attempts atomic re-hold
	 * if the hold had already expired. Synchronizes confirmation with external supplier when linked.
	 *
	 * @return array|WP_Error
	 */
	public static function confirm_booking_from_wc_order( int $booking_id, int $order_id ) {
		global $wpdb;

		$booking_id = absint( $booking_id );
		$order_id   = absint( $order_id );
		if ( $booking_id <= 0 || $order_id <= 0 ) {
			return new WP_Error( 'invalid_args', __( 'Valid booking ID and order ID are required.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		// If the hold clock already elapsed while pending_payment, expire it cleanly first so seats re-enter pool before re-hold.
		self::expire_hold_by_id( $booking_id );

		$bookings_table   = TB_Database::bookings_table();
		$departures_table = TB_Database::departures_table();
		if ( ! TB_Database::begin_transaction() ) {
			return new WP_Error( 'transaction_failed', __( 'Could not start database transaction.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		$lock_clause = TB_Database::is_sqlite() ? '' : ' FOR UPDATE';
		$booking     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$bookings_table} WHERE id = %d{$lock_clause}",
				$booking_id
			)
		);

		if ( ! $booking ) {
			TB_Database::rollback();
			return new WP_Error( 'booking_not_found', __( 'Booking not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		if ( 'confirmed' === $booking->status ) {
			if ( (int) $booking->wc_order_id > 0 && (int) $booking->wc_order_id !== $order_id ) {
				TB_Database::rollback();
				return new WP_Error(
					'booking_order_conflict',
					__( 'Booking is already confirmed under a different WooCommerce order.', 'tour-booking' ),
					array( 'status' => 409 )
				);
			}
			if ( 0 === (int) $booking->wc_order_id ) {
				$wpdb->update(
					$bookings_table,
					array(
						'wc_order_id' => $order_id,
						'updated_at'  => $now,
					),
					array( 'id' => $booking_id ),
					array( '%d', '%s' ),
					array( '%d' )
				);
			}
			TB_Database::commit();
			return self::get_booking( $booking_id );
		}

		if ( in_array( $booking->status, array( 'cancelled', 'refunded', 'sync_conflict', 'refund_required' ), true ) ) {
			TB_Database::rollback();
			return new WP_Error(
				'booking_already_cancelled',
				__( 'Cancelled, refunded, or conflicted bookings cannot be confirmed.', 'tour-booking' ),
				array( 'status' => 409 )
			);
		}

		if ( 'expired' === $booking->status ) {
			$reheld = self::reserve_seats_in_tx( (int) $booking->departure_id, (int) $booking->seats, $now );
			if ( is_wp_error( $reheld ) ) {
				TB_Database::rollback();
				return new WP_Error(
					'hold_expired_no_seats',
					__( 'Reservation hold expired and seats are no longer available.', 'tour-booking' ),
					array( 'status' => 409 )
				);
			}
		}

		$departure = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$departures_table} WHERE id = %d", (int) $booking->departure_id )
		);

		$sup_dep_id             = ( $departure && ! empty( $departure->supplier_departure_id ) ) ? trim( (string) $departure->supplier_departure_id ) : '';
		$needs_supplier_confirm = ( '' !== $sup_dep_id && class_exists( 'TB_Supplier_Sync' ) && TB_Supplier_Sync::is_configured() );

		if ( ! $needs_supplier_confirm ) {
			// Local-only departure: transition directly to confirmed inside transaction.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$bookings_table}
					 SET status = 'confirmed',
					     wc_order_id = %d,
					     hold_expires_at = NULL,
					     updated_at = %s
					 WHERE id = %d",
					$order_id,
					$now,
					$booking_id
				)
			);

			if ( false === $updated ) {
				TB_Database::rollback();
				return new WP_Error( 'booking_update_failed', __( 'Failed to confirm booking.', 'tour-booking' ), array( 'status' => 500 ) );
			}

			if ( ! TB_Database::commit() ) {
				TB_Database::rollback();
				return new WP_Error( 'transaction_commit_failed', __( 'Failed to commit confirmation.', 'tour-booking' ), array( 'status' => 500 ) );
			}

			return self::get_booking( $booking_id );
		}

		// Persist order link and pending_payment state before releasing DB lock for outbound supplier HTTP call.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$bookings_table}
				 SET status = 'pending_payment',
				     wc_order_id = %d,
				     updated_at = %s
				 WHERE id = %d",
				$order_id,
				$now,
				$booking_id
			)
		);

		if ( ! TB_Database::commit() ) {
			TB_Database::rollback();
			return new WP_Error( 'transaction_commit_failed', __( 'Failed to prepare confirmation.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		$booking_arr = self::get_booking( $booking_id );
		$dep_arr     = self::get_departure( (int) $booking->departure_id );
		$sup_res     = ( $booking_arr && $dep_arr )
			? TB_Supplier_Sync::confirm_booking( $booking_arr, $dep_arr )
			: array( 'skipped' => true );

		if ( is_wp_error( $sup_res ) ) {
			if ( 'sync_conflict' === $sup_res->get_error_code() ) {
				$err_data         = $sup_res->get_error_data();
				$sup_dep_payload  = is_array( $err_data['supplier_departure'] ?? null ) ? $err_data['supplier_departure'] : null;
				$conflict_booking = self::mark_booking_sync_conflict( $booking_id, $order_id, $sup_dep_id, $sup_dep_payload );
				return new WP_Error(
					'sync_conflict',
					__( 'Supplier returned 409 Conflict: last seat(s) were sold by another channel.', 'tour-booking' ),
					array(
						'status'  => 409,
						'booking' => $conflict_booking,
					)
				);
			}

			$wpdb->update(
				$bookings_table,
				array(
					'sync_status' => 'sync_failed',
					'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $booking_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			return $sup_res;
		}

		$wpdb->update(
			$bookings_table,
			array(
				'status'              => 'confirmed',
				'wc_order_id'         => $order_id,
				'hold_expires_at'     => null,
				'supplier_booking_id' => sanitize_text_field( (string) ( $sup_res['supplier_booking_id'] ?? '' ) ),
				'sync_status'         => 'confirmed',
				'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $booking_id ),
			array( '%s', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		return self::get_booking( $booking_id );
	}

	/**
	 * Verify whether a booking satisfies the customer self-cancellation policy window.
	 *
	 * @return true|WP_Error
	 */
	public static function can_customer_cancel( array $booking ) {
		if ( ! in_array( (string) ( $booking['status'] ?? '' ), self::HOLDING_STATUSES, true ) ) {
			return new WP_Error(
				'cannot_cancel_status',
				__( 'Only active or pending bookings can be cancelled.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$dep_raw = (string) ( $booking['departure_date'] ?? '' );
		$dep_ts  = '' !== $dep_raw ? strtotime( $dep_raw . ' UTC' ) : false;
		if ( false === $dep_ts || $dep_ts <= time() ) {
			return new WP_Error(
				'cancellation_window_passed',
				__( 'Past departures cannot be cancelled.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$window_seconds = self::get_cancellation_window_hours() * HOUR_IN_SECONDS;
		if ( $dep_ts <= ( time() + $window_seconds ) ) {
			return new WP_Error(
				'cancellation_window_passed',
				sprintf(
					/* translators: %d: cancellation window in hours */
					__( 'Bookings can only be cancelled at least %d hours before departure.', 'tour-booking' ),
					self::get_cancellation_window_hours()
				),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Enforce strict ownership and cancellation window before cancelling a booking for a customer.
	 *
	 * @return array|WP_Error
	 */
	public static function customer_cancel_booking( int $booking_id, int $user_id ) {
		$booking_id = absint( $booking_id );
		$user_id    = absint( $user_id );

		if ( $user_id <= 0 ) {
			return new WP_Error( 'rest_not_logged_in', __( 'Authentication required.', 'tour-booking' ), array( 'status' => 401 ) );
		}

		$booking = self::get_booking( $booking_id );
		if ( ! $booking ) {
			return new WP_Error( 'booking_not_found', __( 'Booking not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		if ( (int) $booking['user_id'] !== $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'You are not authorized to cancel this booking.', 'tour-booking' ), array( 'status' => 403 ) );
		}

		$eligible = self::can_customer_cancel( $booking );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}

		return self::cancel_booking( $booking_id );
	}

	/**
	 * Format a raw departure row.
	 */
	public static function format_departure( object $row ): array {
		$capacity     = (int) $row->capacity;
		$booked_seats = (int) $row->booked_seats;
		$remaining    = max( 0, $capacity - $booked_seats );
		$dep_ts       = strtotime( $row->departure_date . ' UTC' );
		$is_past      = ( false === $dep_ts ) ? true : ( $dep_ts <= time() );

		return array(
			'id'                    => (int) $row->id,
			'tour_id'               => (int) $row->tour_id,
			'departure_date'        => $row->departure_date,
			'price_cents'           => (int) $row->price_cents,
			'price_formatted'       => self::format_price_cents( (int) $row->price_cents ),
			'capacity'              => $capacity,
			'booked_seats'          => $booked_seats,
			'remaining_seats'       => $remaining,
			'is_sold_out'           => ( 0 === $remaining ),
			'is_past'               => $is_past,
			'status'                => $row->status,
			'version'               => (int) $row->version,
			'supplier_departure_id' => isset( $row->supplier_departure_id ) ? (string) $row->supplier_departure_id : '',
			'supplier_version'      => isset( $row->supplier_version ) ? (int) $row->supplier_version : 0,
			'last_synced_at'        => $row->last_synced_at ?? null,
			'created_at'            => $row->created_at,
			'updated_at'            => $row->updated_at,
		);
	}

	/**
	 * Format a raw booking row (with joined tour/departure context if available).
	 */
	public static function format_booking( object $row ): array {
		$tour_title = isset( $row->tour_title ) ? (string) $row->tour_title : get_the_title( (int) $row->tour_id );
		return array(
			'id'                  => (int) $row->id,
			'booking_ref'         => $row->booking_ref,
			'departure_id'        => (int) $row->departure_id,
			'tour_id'             => (int) $row->tour_id,
			'tour_title'          => $tour_title,
			'departure_date'      => isset( $row->departure_date ) ? $row->departure_date : null,
			'user_id'             => (int) $row->user_id,
			'customer_name'       => $row->customer_name,
			'customer_email'      => $row->customer_email,
			'customer_phone'      => $row->customer_phone,
			'seats'               => (int) $row->seats,
			'unit_price_cents'    => (int) $row->unit_price_cents,
			'total_cents'         => (int) $row->total_cents,
			'total_formatted'     => self::format_price_cents( (int) $row->total_cents ),
			'status'              => $row->status,
			'notes'               => (string) ( $row->notes ?? '' ),
			'wc_order_id'         => isset( $row->wc_order_id ) ? (int) $row->wc_order_id : 0,
			'hold_expires_at'     => $row->hold_expires_at,
			'supplier_hold_id'    => isset( $row->supplier_hold_id ) ? (string) $row->supplier_hold_id : '',
			'supplier_booking_id' => isset( $row->supplier_booking_id ) ? (string) $row->supplier_booking_id : '',
			'sync_status'         => isset( $row->sync_status ) ? (string) $row->sync_status : 'local',
			'created_at'          => $row->created_at,
			'updated_at'          => $row->updated_at,
		);
	}

	/**
	 * Get a single departure by ID.
	 */
	public static function get_departure( int $departure_id ): ?array {
		global $wpdb;

		$departure_id = absint( $departure_id );
		if ( $departure_id <= 0 ) {
			return null;
		}

		$table = TB_Database::departures_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $departure_id ) );

		return $row ? self::format_departure( $row ) : null;
	}

	/**
	 * Get a single departure by external supplier_departure_id.
	 */
	public static function get_departure_by_supplier_id( string $supplier_departure_id ): ?array {
		global $wpdb;

		$supplier_departure_id = sanitize_text_field( trim( $supplier_departure_id ) );
		if ( '' === $supplier_departure_id ) {
			return null;
		}

		$table = TB_Database::departures_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE supplier_departure_id = %s", $supplier_departure_id ) );

		return $row ? self::format_departure( $row ) : null;
	}

	/**
	 * Get departures for a single tour.
	 */
	public static function get_departures_for_tour( int $tour_id, bool $include_past = false ): array {
		$grouped = self::get_departures_for_tours( array( $tour_id ), $include_past );
		return $grouped[ $tour_id ] ?? array();
	}

	/**
	 * Batch-load departures for multiple tour IDs to avoid N+1 queries.
	 *
	 * @param int[] $tour_ids
	 * @param bool  $include_past
	 * @return array<int, array>
	 */
	public static function get_departures_for_tours( array $tour_ids, bool $include_past = false ): array {
		global $wpdb;

		$tour_ids = array_values( array_unique( array_filter( array_map( 'absint', $tour_ids ) ) ) );
		if ( empty( $tour_ids ) ) {
			return array();
		}

		$table        = TB_Database::departures_table();
		$placeholders = implode( ',', array_fill( 0, count( $tour_ids ), '%d' ) );
		$params       = $tour_ids;

		$where = "tour_id IN ({$placeholders})";
		if ( ! $include_past ) {
			$where   .= " AND status = 'active' AND departure_date > %s";
			$params[] = gmdate( 'Y-m-d H:i:s' );
		}

		$sql  = $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY departure_date ASC", $params );
		$rows = $wpdb->get_results( $sql );

		$grouped = array();
		foreach ( $tour_ids as $tid ) {
			$grouped[ $tid ] = array();
		}
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$tid               = (int) $row->tour_id;
				$grouped[ $tid ][] = self::format_departure( $row );
			}
		}

		return $grouped;
	}

	/**
	 * Create a departure row for a tour.
	 *
	 * @param int   $tour_id Tour post ID.
	 * @param array $data    departure_date, price_cents, capacity, status.
	 * @return array|WP_Error
	 */
	public static function create_departure( int $tour_id, array $data ) {
		global $wpdb;

		$tour_id = absint( $tour_id );
		$post    = get_post( $tour_id );
		if ( ! $post || TB_Post_Types::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'invalid_tour', __( 'Tour post not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		$departure_date = self::normalize_datetime_utc( (string) ( $data['departure_date'] ?? '' ) );
		if ( null === $departure_date ) {
			return new WP_Error( 'invalid_departure_date', __( 'Valid departure date/time is required.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		if ( false === filter_var( $data['price_cents'] ?? null, FILTER_VALIDATE_INT ) || (int) $data['price_cents'] < 0 ) {
			return new WP_Error( 'invalid_price', __( 'Price in cents must be a non-negative integer.', 'tour-booking' ), array( 'status' => 400 ) );
		}
		$price_cents = (int) $data['price_cents'];

		if ( false === filter_var( $data['capacity'] ?? null, FILTER_VALIDATE_INT ) || (int) $data['capacity'] < 1 ) {
			return new WP_Error( 'invalid_capacity', __( 'Capacity must be at least 1.', 'tour-booking' ), array( 'status' => 400 ) );
		}
		$capacity = (int) $data['capacity'];

		$booked_seats = isset( $data['booked_seats'] ) ? max( 0, (int) $data['booked_seats'] ) : 0;
		if ( $booked_seats > $capacity ) {
			return new WP_Error( 'invalid_booked_seats', __( 'Booked seats cannot exceed capacity.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$status = isset( $data['status'] ) ? sanitize_key( (string) $data['status'] ) : 'active';
		if ( ! in_array( $status, self::ALLOWED_DEP_STATUSES, true ) ) {
			return new WP_Error( 'invalid_status', __( 'Invalid departure status.', 'tour-booking' ), array( 'status' => 400 ) );
		}

		$now              = gmdate( 'Y-m-d H:i:s' );
		$table            = TB_Database::departures_table();
		$sup_dep_id       = isset( $data['supplier_departure_id'] ) ? substr( sanitize_text_field( trim( (string) $data['supplier_departure_id'] ) ), 0, 64 ) : '';
		$sup_version      = isset( $data['supplier_version'] ) ? max( 0, (int) $data['supplier_version'] ) : ( '' !== $sup_dep_id ? 1 : 0 );
		$insert_data      = array(
			'tour_id'               => $tour_id,
			'departure_date'        => $departure_date,
			'price_cents'           => $price_cents,
			'capacity'              => $capacity,
			'booked_seats'          => $booked_seats,
			'status'                => $status,
			'version'               => 1,
			'supplier_departure_id' => $sup_dep_id,
			'supplier_version'      => $sup_version,
			'created_at'            => $now,
			'updated_at'            => $now,
		);
		$insert_formats   = array( '%d', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%d', '%s', '%s' );
		if ( '' !== $sup_dep_id ) {
			$insert_data['last_synced_at'] = $now;
			$insert_formats[]              = '%s';
		}

		$inserted = $wpdb->insert(
			$table,
			$insert_data,
			$insert_formats
		);

		if ( false === $inserted || $wpdb->insert_id <= 0 ) {
			return new WP_Error( 'departure_create_failed', __( 'Failed to create departure.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		return self::get_departure( (int) $wpdb->insert_id );
	}

	/**
	 * Update an existing departure row.
	 *
	 * @param int   $departure_id Departure ID.
	 * @param array $data         Fields to update.
	 * @return array|WP_Error
	 */
	public static function update_departure( int $departure_id, array $data ) {
		global $wpdb;

		$departure_id = absint( $departure_id );
		$table        = TB_Database::departures_table();
		$existing     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $departure_id ) );

		if ( ! $existing ) {
			return new WP_Error( 'departure_not_found', __( 'Departure not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		$fields  = array();
		$formats = array();

		if ( array_key_exists( 'departure_date', $data ) ) {
			$normalized = self::normalize_datetime_utc( (string) $data['departure_date'] );
			if ( null === $normalized ) {
				return new WP_Error( 'invalid_departure_date', __( 'Valid departure date/time is required.', 'tour-booking' ), array( 'status' => 400 ) );
			}
			$fields['departure_date'] = $normalized;
			$formats[]                = '%s';
		}

		if ( array_key_exists( 'price_cents', $data ) ) {
			if ( false === filter_var( $data['price_cents'], FILTER_VALIDATE_INT ) || (int) $data['price_cents'] < 0 ) {
				return new WP_Error( 'invalid_price', __( 'Price in cents must be a non-negative integer.', 'tour-booking' ), array( 'status' => 400 ) );
			}
			$fields['price_cents'] = (int) $data['price_cents'];
			$formats[]             = '%d';
		}

		if ( array_key_exists( 'capacity', $data ) ) {
			if ( false === filter_var( $data['capacity'], FILTER_VALIDATE_INT ) || (int) $data['capacity'] < 1 ) {
				return new WP_Error( 'invalid_capacity', __( 'Capacity must be at least 1.', 'tour-booking' ), array( 'status' => 400 ) );
			}
			$new_cap = (int) $data['capacity'];
			if ( $new_cap < (int) $existing->booked_seats ) {
				return new WP_Error(
					'capacity_below_booked',
					__( 'Capacity cannot be less than currently booked seats.', 'tour-booking' ),
					array( 'status' => 400 )
				);
			}
			$fields['capacity'] = $new_cap;
			$formats[]          = '%d';
		}

		if ( array_key_exists( 'status', $data ) ) {
			$status = sanitize_key( (string) $data['status'] );
			if ( ! in_array( $status, self::ALLOWED_DEP_STATUSES, true ) ) {
				return new WP_Error( 'invalid_status', __( 'Invalid departure status.', 'tour-booking' ), array( 'status' => 400 ) );
			}
			$fields['status'] = $status;
			$formats[]        = '%s';
		}

		if ( array_key_exists( 'supplier_departure_id', $data ) ) {
			$fields['supplier_departure_id'] = substr( sanitize_text_field( trim( (string) $data['supplier_departure_id'] ) ), 0, 64 );
			$formats[]                       = '%s';
		}

		if ( array_key_exists( 'supplier_version', $data ) ) {
			$fields['supplier_version'] = max( 0, (int) $data['supplier_version'] );
			$formats[]                  = '%d';
		}

		if ( empty( $fields ) ) {
			return self::format_departure( $existing );
		}

		$fields['version']    = (int) $existing->version + 1;
		$formats[]            = '%d';
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$formats[]            = '%s';

		$updated = $wpdb->update( $table, $fields, array( 'id' => $departure_id ), $formats, array( '%d' ) );
		if ( false === $updated ) {
			return new WP_Error( 'departure_update_failed', __( 'Failed to update departure.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		return self::get_departure( $departure_id );
	}

	/**
	 * List departures across tours for admin overview.
	 */
	public static function list_departures( array $args = array() ): array {
		global $wpdb;

		$table   = TB_Database::departures_table();
		$where   = array( '1=1' );
		$params  = array();
		$tour_id = isset( $args['tour_id'] ) ? absint( $args['tour_id'] ) : 0;
		$status  = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';

		if ( $tour_id > 0 ) {
			$where[]  = 'd.tour_id = %d';
			$params[] = $tour_id;
		}
		if ( '' !== $status && in_array( $status, self::ALLOWED_DEP_STATUSES, true ) ) {
			$where[]  = 'd.status = %s';
			$params[] = $status;
		}

		$where_sql = implode( ' AND ', $where );
		$limit     = isset( $args['per_page'] ) ? max( 1, min( 200, absint( $args['per_page'] ) ) ) : 100;
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$offset    = ( $page - 1 ) * $limit;

		$sql = "SELECT d.*, p.post_title AS tour_title
				FROM {$table} d
				LEFT JOIN {$wpdb->posts} p ON p.ID = d.tour_id
				WHERE {$where_sql}
				ORDER BY d.departure_date ASC
				LIMIT %d OFFSET %d";

		$query_params = array_merge( $params, array( $limit, $offset ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ) );

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$dep               = self::format_departure( $row );
				$dep['tour_title'] = (string) ( $row->tour_title ?? '' );
				$items[]           = $dep;
			}
		}

		return $items;
	}

	/**
	 * Fetch a booking by ID.
	 */
	public static function get_booking( int $booking_id ): ?array {
		global $wpdb;

		$booking_id = absint( $booking_id );
		if ( $booking_id <= 0 ) {
			return null;
		}

		$bookings_table   = TB_Database::bookings_table();
		$departures_table = TB_Database::departures_table();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.*, d.departure_date, p.post_title AS tour_title
				 FROM {$bookings_table} b
				 LEFT JOIN {$departures_table} d ON d.id = b.departure_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id
				 WHERE b.id = %d",
				$booking_id
			)
		);

		return $row ? self::format_booking( $row ) : null;
	}

	/**
	 * Fetch a booking by booking_ref.
	 */
	public static function get_booking_by_ref( string $ref ): ?array {
		global $wpdb;

		$ref = strtoupper( sanitize_text_field( trim( $ref ) ) );
		if ( '' === $ref ) {
			return null;
		}

		$bookings_table   = TB_Database::bookings_table();
		$departures_table = TB_Database::departures_table();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT b.*, d.departure_date, p.post_title AS tour_title
				 FROM {$bookings_table} b
				 LEFT JOIN {$departures_table} d ON d.id = b.departure_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id
				 WHERE b.booking_ref = %s",
				$ref
			)
		);

		return $row ? self::format_booking( $row ) : null;
	}

	/**
	 * Fetch bookings filtered by an integer column using joined tour and departure data.
	 */
	private static function query_bookings_by_column( string $column, int $value, string $order_by ): array {
		global $wpdb;

		$value = absint( $value );
		if ( $value <= 0 || ! in_array( $column, array( 'user_id', 'wc_order_id' ), true ) ) {
			return array();
		}

		$bookings_table   = TB_Database::bookings_table();
		$departures_table = TB_Database::departures_table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*, d.departure_date, p.post_title AS tour_title
				 FROM {$bookings_table} b
				 LEFT JOIN {$departures_table} d ON d.id = b.departure_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id
				 WHERE b.{$column} = %d
				 ORDER BY {$order_by}",
				$value
			)
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = self::format_booking( $row );
			}
		}

		return $items;
	}

	/**
	 * Fetch all bookings belonging to a given WordPress user ID.
	 */
	public static function get_bookings_for_user( int $user_id ): array {
		return self::query_bookings_by_column( 'user_id', $user_id, 'b.created_at DESC, b.id DESC' );
	}

	/**
	 * Fetch all bookings linked to a WooCommerce order ID.
	 */
	public static function get_bookings_by_order( int $order_id ): array {
		return self::query_bookings_by_column( 'wc_order_id', $order_id, 'b.id ASC' );
	}

	/**
	 * Query bookings with filters and pagination.
	 */
	public static function get_bookings( array $args = array() ): array {
		global $wpdb;

		$bookings_table   = TB_Database::bookings_table();
		$departures_table = TB_Database::departures_table();

		$where  = array( '1=1' );
		$params = array();

		$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		if ( '' !== $status && 'all' !== $status && in_array( $status, self::ALLOWED_BOOKING_STATUSES, true ) ) {
			$where[]  = 'b.status = %s';
			$params[] = $status;
		}

		if ( ! empty( $args['departure_id'] ) ) {
			$where[]  = 'b.departure_id = %d';
			$params[] = absint( $args['departure_id'] );
		}

		if ( ! empty( $args['tour_id'] ) ) {
			$where[]  = 'b.tour_id = %d';
			$params[] = absint( $args['tour_id'] );
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( sanitize_text_field( (string) $args['search'] ) ) . '%';
			$where[]  = '(b.booking_ref LIKE %s OR b.customer_name LIKE %s OR b.customer_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$per_page  = isset( $args['per_page'] ) ? max( 1, min( 500, absint( $args['per_page'] ) ) ) : 25;
		$page      = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$offset    = ( $page - 1 ) * $per_page;

		$count_sql = "SELECT COUNT(*) FROM {$bookings_table} b WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$list_sql = "SELECT b.*, d.departure_date, p.post_title AS tour_title
					 FROM {$bookings_table} b
					 LEFT JOIN {$departures_table} d ON d.id = b.departure_id
					 LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id
					 WHERE {$where_sql}
					 ORDER BY b.created_at DESC, b.id DESC
					 LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				$list_sql,
				array_merge( $params, array( $per_page, $offset ) )
			)
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = self::format_booking( $row );
			}
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}
}

