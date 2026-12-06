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

	const MIN_SEATS = 1;
	const MAX_SEATS = 50;

	const HOLDING_STATUSES         = array( 'confirmed', 'pending_payment' );
	const RELEASED_STATUSES        = array( 'cancelled', 'refunded', 'expired' );
	const ALLOWED_BOOKING_STATUSES = array( 'confirmed', 'pending_payment', 'cancelled', 'refunded', 'expired' );
	const ALLOWED_DEP_STATUSES     = array( 'active', 'inactive', 'cancelled' );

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
			$booking_ref = self::generate_booking_ref();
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
				'created_at'       => $now,
				'updated_at'       => $now,
			);
			$formats     = array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' );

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

		return self::get_booking( $booking_id );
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

		$was_holding = in_array( $booking->status, self::HOLDING_STATUSES, true );
		$will_hold   = in_array( $status, self::HOLDING_STATUSES, true );
		$now         = gmdate( 'Y-m-d H:i:s' );

		if ( $was_holding && ! $will_hold ) {
			// ANSI SQL seat release compatible with both MySQL 8.0 and SQLite.
			$released = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$departures_table}
					 SET booked_seats = CASE WHEN booked_seats >= %d THEN booked_seats - %d ELSE 0 END,
					     version = version + 1,
					     updated_at = %s
					 WHERE id = %d",
					(int) $booking->seats,
					(int) $booking->seats,
					$now,
					(int) $booking->departure_id
				)
			);
			if ( false === $released ) {
				TB_Database::rollback();
				return new WP_Error(
					'seat_release_failed',
					__( 'Failed to release departure seats.', 'tour-booking' ),
					array( 'status' => 500 )
				);
			}
		} elseif ( ! $was_holding && $will_hold ) {
			$departure = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$departures_table} WHERE id = %d{$lock_clause}",
					(int) $booking->departure_id
				)
			);
			if ( ! $departure || 'active' !== $departure->status ) {
				TB_Database::rollback();
				return new WP_Error(
					'departure_inactive',
					__( 'Cannot re-confirm booking for an inactive departure.', 'tour-booking' ),
					array( 'status' => 409 )
				);
			}
			$departure_ts = strtotime( $departure->departure_date . ' UTC' );
			if ( false === $departure_ts || $departure_ts <= time() ) {
				TB_Database::rollback();
				return new WP_Error(
					'departure_in_past',
					__( 'Cannot re-confirm booking for a past departure.', 'tour-booking' ),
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
					(int) $booking->seats,
					$now,
					(int) $booking->departure_id,
					(int) $booking->seats
				)
			);
			if ( 1 !== (int) $reserved ) {
				TB_Database::rollback();
				return new WP_Error(
					'insufficient_seats',
					__( 'Insufficient remaining seats to re-confirm booking.', 'tour-booking' ),
					array( 'status' => 409 )
				);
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

		return self::get_booking( $booking_id );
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
			'id'              => (int) $row->id,
			'tour_id'         => (int) $row->tour_id,
			'departure_date'  => $row->departure_date,
			'price_cents'     => (int) $row->price_cents,
			'price_formatted' => self::format_price_cents( (int) $row->price_cents ),
			'capacity'        => $capacity,
			'booked_seats'    => $booked_seats,
			'remaining_seats' => $remaining,
			'is_sold_out'     => ( 0 === $remaining ),
			'is_past'         => $is_past,
			'status'          => $row->status,
			'version'         => (int) $row->version,
			'created_at'      => $row->created_at,
			'updated_at'      => $row->updated_at,
		);
	}

	/**
	 * Format a raw booking row (with joined tour/departure context if available).
	 */
	public static function format_booking( object $row ): array {
		$tour_title = isset( $row->tour_title ) ? (string) $row->tour_title : get_the_title( (int) $row->tour_id );
		return array(
			'id'               => (int) $row->id,
			'booking_ref'      => $row->booking_ref,
			'departure_id'     => (int) $row->departure_id,
			'tour_id'          => (int) $row->tour_id,
			'tour_title'       => $tour_title,
			'departure_date'   => isset( $row->departure_date ) ? $row->departure_date : null,
			'user_id'          => (int) $row->user_id,
			'customer_name'    => $row->customer_name,
			'customer_email'   => $row->customer_email,
			'customer_phone'   => $row->customer_phone,
			'seats'            => (int) $row->seats,
			'unit_price_cents' => (int) $row->unit_price_cents,
			'total_cents'      => (int) $row->total_cents,
			'total_formatted'  => self::format_price_cents( (int) $row->total_cents ),
			'status'           => $row->status,
			'notes'            => (string) ( $row->notes ?? '' ),
			'hold_expires_at'  => $row->hold_expires_at,
			'created_at'       => $row->created_at,
			'updated_at'       => $row->updated_at,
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

		$now   = gmdate( 'Y-m-d H:i:s' );
		$table = TB_Database::departures_table();

		$inserted = $wpdb->insert(
			$table,
			array(
				'tour_id'        => $tour_id,
				'departure_date' => $departure_date,
				'price_cents'    => $price_cents,
				'capacity'       => $capacity,
				'booked_seats'   => $booked_seats,
				'status'         => $status,
				'version'        => 1,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%d', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s' )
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

