<?php
/**
 * Indexed relational search service for bookable tours and departures.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Search_Service {

	const ALLOWED_SORTS    = array( 'date_asc', 'price_asc', 'price_desc', 'title_asc' );
	const DEFAULT_SORT     = 'date_asc';
	const MAX_PER_PAGE     = 50;
	const DEFAULT_PER_PAGE = 20;

	/**
	 * Search published tours that have active, future, bookable departures.
	 *
	 * @param array $args {
	 *     Optional search filters.
	 *
	 *     @type string|int $destination     Destination term slug or term_id.
	 *     @type string     $date_from       Start date (YYYY-MM-DD, UTC).
	 *     @type string     $date_to         End date (YYYY-MM-DD, UTC).
	 *     @type mixed      $min_price       Minimum price in USD.
	 *     @type mixed      $max_price       Maximum price in USD.
	 *     @type mixed      $min_price_cents Minimum price in integer cents.
	 *     @type mixed      $max_price_cents Maximum price in integer cents.
	 *     @type string     $search          Keyword search against tour title/excerpt.
	 *     @type string     $sort            One of date_asc, price_asc, price_desc, title_asc.
	 *     @type bool       $strict_sort     Whether unknown non-empty sort returns 400 (REST mode).
	 *     @type int        $page            1-based page number.
	 *     @type int        $per_page        Results per page (clamped 1..50).
	 * }
	 * @return array|WP_Error
	 */
	public static function search( array $args = array() ) {
		global $wpdb;

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$raw_pp   = ( isset( $args['per_page'] ) && '' !== trim( (string) $args['per_page'] ) ) ? (int) $args['per_page'] : self::DEFAULT_PER_PAGE;
		$per_page = max( 1, min( self::MAX_PER_PAGE, $raw_pp ) );

		$strict_sort = ! empty( $args['strict_sort'] );
		$sort        = self::validate_sort( $args['sort'] ?? '', $strict_sort );
		if ( is_wp_error( $sort ) ) {
			return $sort;
		}

		$date_from = self::validate_date_ymd( $args['date_from'] ?? null, 'date_from' );
		if ( is_wp_error( $date_from ) ) {
			return $date_from;
		}

		$date_to = self::validate_date_ymd( $args['date_to'] ?? null, 'date_to' );
		if ( is_wp_error( $date_to ) ) {
			return $date_to;
		}

		if ( null !== $date_from && null !== $date_to && $date_from > $date_to ) {
			return new WP_Error(
				'invalid_date_range',
				__( 'Start date cannot be after end date.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$min_price_cents = self::parse_price_cents(
			$args['min_price'] ?? null,
			$args['min_price_cents'] ?? null,
			'min_price'
		);
		if ( is_wp_error( $min_price_cents ) ) {
			return $min_price_cents;
		}

		$max_price_cents = self::parse_price_cents(
			$args['max_price'] ?? null,
			$args['max_price_cents'] ?? null,
			'max_price'
		);
		if ( is_wp_error( $max_price_cents ) ) {
			return $max_price_cents;
		}

		if ( null !== $min_price_cents && null !== $max_price_cents && $min_price_cents > $max_price_cents ) {
			return new WP_Error(
				'invalid_price_range',
				__( 'Minimum price cannot exceed maximum price.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$search_raw = $args['search'] ?? '';
		if ( is_bool( $search_raw ) || is_array( $search_raw ) || is_object( $search_raw ) ) {
			return new WP_Error(
				'invalid_search',
				__( 'Search parameter must be a text string.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}
		$search = sanitize_text_field( trim( (string) $search_raw ) );

		$dest_raw = $args['destination'] ?? '';
		if ( is_bool( $dest_raw ) || is_array( $dest_raw ) || is_object( $dest_raw ) ) {
			return new WP_Error(
				'invalid_destination',
				__( 'Destination parameter must be a slug or term ID.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}

		$dest_str      = trim( (string) $dest_raw );
		$dest_term_ids = array();
		if ( '' !== $dest_str ) {
			$resolved = self::resolve_destination_term_ids( $dest_str );
			if ( empty( $resolved ) ) {
				return self::empty_result( $page, $per_page );
			}
			$dest_term_ids = $resolved;
		}

		$departures_table = TB_Database::departures_table();
		$utc_now          = gmdate( 'Y-m-d H:i:s' );

		$dep_where  = array(
			"d.status = 'active'",
			'd.departure_date > %s',
			'd.capacity > d.booked_seats',
		);
		$dep_params = array( $utc_now );

		if ( null !== $date_from ) {
			$dep_where[]  = 'd.departure_date >= %s';
			$dep_params[] = $date_from . ' 00:00:00';
		}
		if ( null !== $date_to ) {
			$dep_where[]  = 'd.departure_date <= %s';
			$dep_params[] = $date_to . ' 23:59:59';
		}
		if ( null !== $min_price_cents ) {
			$dep_where[]  = 'd.price_cents >= %d';
			$dep_params[] = $min_price_cents;
		}
		if ( null !== $max_price_cents ) {
			$dep_where[]  = 'd.price_cents <= %d';
			$dep_params[] = $max_price_cents;
		}

		$joins       = "INNER JOIN {$wpdb->posts} p ON p.ID = d.tour_id";
		$tour_where  = array(
			'p.post_type = %s',
			"p.post_status = 'publish'",
		);
		$tour_params = array( TB_Post_Types::POST_TYPE );

		if ( ! empty( $dest_term_ids ) ) {
			$joins        .= " INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID"
				. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id";
			$placeholders  = implode( ',', array_fill( 0, count( $dest_term_ids ), '%d' ) );
			$tour_where[]  = "tt.taxonomy = %s AND tt.term_id IN ({$placeholders})";
			$tour_params[] = TB_Post_Types::TAXONOMY_DEST;
			foreach ( $dest_term_ids as $tid ) {
				$tour_params[] = $tid;
			}
		}

		if ( '' !== $search ) {
			$like          = '%' . $wpdb->esc_like( $search ) . '%';
			$tour_where[]  = '(p.post_title LIKE %s OR p.post_excerpt LIKE %s)';
			$tour_params[] = $like;
			$tour_params[] = $like;
		}

		$all_where_sql = implode( ' AND ', array_merge( $dep_where, $tour_where ) );
		$all_params    = array_merge( $dep_params, $tour_params );

		$count_sql = "SELECT COUNT(DISTINCT d.tour_id)
					  FROM {$departures_table} d
					  {$joins}
					  WHERE {$all_where_sql}";

		$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $all_params ) );
		if ( $total <= 0 ) {
			return self::empty_result( $page, $per_page );
		}

		$total_pages = (int) ceil( $total / $per_page );
		$offset      = ( $page - 1 ) * $per_page;
		$order_by    = self::build_order_by( $sort );

		$list_sql = "SELECT p.ID AS tour_id,
							MIN(d.departure_date) AS next_departure_date,
							MIN(d.price_cents) AS min_price_cents,
							COUNT(d.id) AS open_departures_count
					 FROM {$departures_table} d
					 {$joins}
					 WHERE {$all_where_sql}
					 GROUP BY p.ID, p.post_title
					 ORDER BY {$order_by}
					 LIMIT %d OFFSET %d";

		$list_params = array_merge( $all_params, array( $per_page, $offset ) );
		$tour_rows   = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ) );

		if ( ! is_array( $tour_rows ) || empty( $tour_rows ) ) {
			return array(
				'tours'       => array(),
				'total'       => $total,
				'total_pages' => $total_pages,
				'page'        => $page,
				'per_page'    => $per_page,
			);
		}

		$ordered_tour_ids = array_values(
			array_map( static fn( object $r ): int => (int) $r->tour_id, $tour_rows )
		);

		$posts_by_id         = self::batch_load_tour_posts( $ordered_tour_ids );
		$departures_by_tour  = self::batch_load_matching_departures( $ordered_tour_ids, $dep_where, $dep_params );
		$tours               = array();

		foreach ( $ordered_tour_ids as $tid ) {
			if ( ! isset( $posts_by_id[ $tid ] ) ) {
				continue;
			}
			$matching_deps = $departures_by_tour[ $tid ] ?? array();
			if ( empty( $matching_deps ) ) {
				continue;
			}
			$item                          = self::format_tour_item( $posts_by_id[ $tid ], $matching_deps );
			$item['next_departure_date']   = $matching_deps[0]['departure_date'];
			$item['open_departures_count'] = count( $matching_deps );
			$tours[]                       = $item;
		}

		return array(
			'tours'       => $tours,
			'total'       => $total,
			'total_pages' => $total_pages,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}

	/**
	 * Format a tour post + editorial metadata + destinations + departures.
	 *
	 * @param WP_Post $post       Tour post object.
	 * @param array   $departures Formatted departure rows.
	 * @return array
	 */
	public static function format_tour_item( WP_Post $post, array $departures ): array {
		$meta      = TB_Post_Types::get_editorial_meta( $post->ID );
		$min_price = null;
		foreach ( $departures as $dep ) {
			if ( 'active' === $dep['status'] && ( null === $min_price || $dep['price_cents'] < $min_price ) ) {
				$min_price = (int) $dep['price_cents'];
			}
		}

		$thumb_url = get_the_post_thumbnail_url( $post->ID, 'medium_large' );

		return array(
			'id'                  => (int) $post->ID,
			'title'               => get_the_title( $post ),
			'slug'                => $post->post_name,
			'excerpt'             => has_excerpt( $post ) ? get_the_excerpt( $post ) : wp_trim_words( wp_strip_all_tags( $post->post_content ), 28 ),
			'description'         => wp_strip_all_tags( $post->post_content ),
			'permalink'           => get_permalink( $post ),
			'thumbnail_url'       => $thumb_url ? $thumb_url : '',
			'duration_days'       => $meta['duration_days'],
			'meeting_point'       => $meta['meeting_point'],
			'highlights'          => $meta['highlights'],
			'destinations'        => TB_Post_Types::get_destinations( $post->ID ),
			'min_price_cents'     => $min_price,
			'min_price_formatted' => null !== $min_price ? TB_Booking_Service::format_price_cents( $min_price ) : null,
			'departures'          => $departures,
		);
	}

	/**
	 * Validate sort parameter against strict allowlist.
	 *
	 * @param mixed $raw_sort Raw sort value.
	 * @param bool  $strict   Return WP_Error if unknown non-empty value when true.
	 * @return string|WP_Error
	 */
	public static function validate_sort( $raw_sort, bool $strict = false ) {
		if ( null === $raw_sort ) {
			return self::DEFAULT_SORT;
		}
		if ( is_bool( $raw_sort ) || is_array( $raw_sort ) || is_object( $raw_sort ) ) {
			return $strict
				? new WP_Error( 'invalid_sort', __( 'Invalid sort parameter.', 'tour-booking' ), array( 'status' => 400 ) )
				: self::DEFAULT_SORT;
		}

		$sort = trim( (string) $raw_sort );
		if ( '' === $sort ) {
			return self::DEFAULT_SORT;
		}
		if ( in_array( $sort, self::ALLOWED_SORTS, true ) ) {
			return $sort;
		}

		return $strict
			? new WP_Error( 'invalid_sort', __( 'Unsupported sort option.', 'tour-booking' ), array( 'status' => 400 ) )
			: self::DEFAULT_SORT;
	}

	/**
	 * Strictly validate a YYYY-MM-DD calendar date.
	 *
	 * @param mixed  $raw   Raw date input.
	 * @param string $field Field name for error context.
	 * @return string|null|WP_Error
	 */
	public static function validate_date_ymd( $raw, string $field = 'date' ) {
		if ( null === $raw ) {
			return null;
		}
		if ( is_bool( $raw ) || is_array( $raw ) || is_object( $raw ) ) {
			return new WP_Error(
				'invalid_date',
				sprintf( __( 'Invalid %s format. Expected YYYY-MM-DD.', 'tour-booking' ), $field ),
				array( 'status' => 400 )
			);
		}

		$str = trim( (string) $raw );
		if ( '' === $str ) {
			return null;
		}

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m ) ) {
			return new WP_Error(
				'invalid_date',
				sprintf( __( 'Invalid %s format. Expected YYYY-MM-DD.', 'tour-booking' ), $field ),
				array( 'status' => 400 )
			);
		}

		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return new WP_Error(
				'invalid_date',
				sprintf( __( 'Invalid %s calendar date.', 'tour-booking' ), $field ),
				array( 'status' => 400 )
			);
		}

		return $str;
	}

	/**
	 * Parse USD price or integer cents into validated non-negative cents.
	 *
	 * @param mixed  $raw_usd   Numeric USD value.
	 * @param mixed  $raw_cents Integer cents value.
	 * @param string $field     Field label for errors.
	 * @return int|null|WP_Error
	 */
	public static function parse_price_cents( $raw_usd, $raw_cents, string $field = 'price' ) {
		$has_cents = ( null !== $raw_cents && ! ( is_string( $raw_cents ) && '' === trim( $raw_cents ) ) );
		$has_usd   = ( null !== $raw_usd && ! ( is_string( $raw_usd ) && '' === trim( $raw_usd ) ) );

		$parsed_cents = null;
		if ( $has_cents ) {
			if ( is_bool( $raw_cents ) || is_array( $raw_cents ) || is_object( $raw_cents ) ) {
				return new WP_Error(
					'invalid_price',
					sprintf( __( '%s must be a non-negative integer in cents.', 'tour-booking' ), $field ),
					array( 'status' => 400 )
				);
			}
			$s = trim( (string) $raw_cents );
			if ( ! preg_match( '/^-?\d+$/', $s ) || false === filter_var( $s, FILTER_VALIDATE_INT ) || (int) $s < 0 ) {
				return new WP_Error(
					'invalid_price',
					sprintf( __( '%s must be a non-negative integer in cents.', 'tour-booking' ), $field ),
					array( 'status' => 400 )
				);
			}
			$parsed_cents = (int) $s;
		}

		$parsed_usd_cents = null;
		if ( $has_usd ) {
			if ( is_bool( $raw_usd ) || is_array( $raw_usd ) || is_object( $raw_usd ) ) {
				return new WP_Error(
					'invalid_price',
					sprintf( __( '%s must be a valid non-negative number.', 'tour-booking' ), $field ),
					array( 'status' => 400 )
				);
			}
			$s = trim( (string) $raw_usd );
			if ( ! preg_match( '/^-?\d+(?:\.\d+)?$/', $s ) ) {
				return new WP_Error(
					'invalid_price',
					sprintf( __( '%s must be a valid non-negative number.', 'tour-booking' ), $field ),
					array( 'status' => 400 )
				);
			}
			$float_val = (float) $s;
			if ( ! is_finite( $float_val ) || $float_val < 0 || $float_val > 1000000000 ) {
				return new WP_Error(
					'invalid_price',
					sprintf( __( '%s must be a valid non-negative number.', 'tour-booking' ), $field ),
					array( 'status' => 400 )
				);
			}
			$parsed_usd_cents = (int) round( $float_val * 100 );
		}

		return null !== $parsed_cents ? $parsed_cents : $parsed_usd_cents;
	}

	/**
	 * Resolve destination slug or numeric term_id into term IDs (including children).
	 *
	 * @param string $dest_str Non-empty trimmed destination slug or numeric term ID.
	 * @return int[]
	 */
	private static function resolve_destination_term_ids( string $dest_str ): array {
		$term = null;
		if ( preg_match( '/^\d+$/', $dest_str ) ) {
			$term_id = (int) $dest_str;
			if ( $term_id > 0 ) {
				$found = get_term_by( 'id', $term_id, TB_Post_Types::TAXONOMY_DEST );
				if ( $found instanceof WP_Term ) {
					$term = $found;
				}
			}
		} elseif ( preg_match( '/^[a-z0-9\-_]+$/i', $dest_str ) ) {
			$found = get_term_by( 'slug', strtolower( $dest_str ), TB_Post_Types::TAXONOMY_DEST );
			if ( $found instanceof WP_Term ) {
				$term = $found;
			}
		}

		if ( ! ( $term instanceof WP_Term ) ) {
			return array();
		}

		$term_ids = array( (int) $term->term_id );
		$children = get_term_children( (int) $term->term_id, TB_Post_Types::TAXONOMY_DEST );
		if ( is_array( $children ) ) {
			foreach ( $children as $child_id ) {
				$cid = (int) $child_id;
				if ( $cid > 0 ) {
					$term_ids[] = $cid;
				}
			}
		}

		return array_values( array_unique( $term_ids ) );
	}

	/**
	 * Map validated sort key to safe SQL ORDER BY clause.
	 */
	private static function build_order_by( string $sort ): string {
		switch ( $sort ) {
			case 'price_asc':
				return 'min_price_cents ASC, next_departure_date ASC, p.ID ASC';
			case 'price_desc':
				return 'min_price_cents DESC, next_departure_date ASC, p.ID ASC';
			case 'title_asc':
				return 'p.post_title ASC, p.ID ASC';
			case 'date_asc':
			default:
				return 'next_departure_date ASC, p.post_title ASC, p.ID ASC';
		}
	}

	/**
	 * Batch-load WP_Post objects, editorial postmeta, destination term caches, and thumbnail caches.
	 *
	 * @param int[] $tour_ids Ordered tour IDs.
	 * @return array<int, WP_Post>
	 */
	private static function batch_load_tour_posts( array $tour_ids ): array {
		$tour_ids = array_values( array_unique( array_filter( array_map( 'absint', $tour_ids ) ) ) );
		if ( empty( $tour_ids ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => TB_Post_Types::POST_TYPE,
				'post_status'            => 'publish',
				'post__in'               => $tour_ids,
				'posts_per_page'         => count( $tour_ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
				'ignore_sticky_posts'    => true,
			)
		);

		if ( function_exists( 'update_post_thumbnail_cache' ) ) {
			update_post_thumbnail_cache( $query );
		}

		$by_id = array();
		if ( is_array( $query->posts ) ) {
			foreach ( $query->posts as $post ) {
				if ( $post instanceof WP_Post ) {
					$by_id[ (int) $post->ID ] = $post;
				}
			}
		}

		return $by_id;
	}

	/**
	 * Batch-load only matching bookable departures for the matched tour IDs.
	 *
	 * @param int[]    $tour_ids   Tour IDs.
	 * @param string[] $dep_where  Departure SQL predicates (aliased as `d`).
	 * @param array    $dep_params Bound parameters matching `$dep_where`.
	 * @return array<int, array>
	 */
	private static function batch_load_matching_departures( array $tour_ids, array $dep_where, array $dep_params ): array {
		global $wpdb;

		$tour_ids = array_values( array_unique( array_filter( array_map( 'absint', $tour_ids ) ) ) );
		if ( empty( $tour_ids ) ) {
			return array();
		}

		$departures_table = TB_Database::departures_table();
		$placeholders     = implode( ',', array_fill( 0, count( $tour_ids ), '%d' ) );
		$where_clauses    = array_merge( array( "d.tour_id IN ({$placeholders})" ), $dep_where );
		$where_sql        = implode( ' AND ', $where_clauses );
		$params           = array_merge( $tour_ids, $dep_params );

		$sql  = $wpdb->prepare(
			"SELECT d.*
			 FROM {$departures_table} d
			 WHERE {$where_sql}
			 ORDER BY d.departure_date ASC, d.price_cents ASC",
			$params
		);
		$rows = $wpdb->get_results( $sql );

		$grouped = array();
		foreach ( $tour_ids as $tid ) {
			$grouped[ $tid ] = array();
		}
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$tid               = (int) $row->tour_id;
				$grouped[ $tid ][] = TB_Booking_Service::format_departure( $row );
			}
		}

		return $grouped;
	}

	/**
	 * Build an empty paginated response envelope.
	 */
	private static function empty_result( int $page, int $per_page ): array {
		return array(
			'tours'       => array(),
			'total'       => 0,
			'total_pages' => 0,
			'page'        => $page,
			'per_page'    => $per_page,
		);
	}
}
