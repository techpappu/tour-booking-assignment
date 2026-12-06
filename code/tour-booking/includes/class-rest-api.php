<?php
/**
 * REST API endpoints under namespace `tour-booking/v1`.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_REST_API {

	const REST_NAMESPACE = 'tour-booking/v1';

	/**
	 * Initialize REST hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register plugin REST routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'get_health' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/tours',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'get_tours' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/tours/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'search_tours' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/tours/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'get_tour' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/bookings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'create_booking' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/bookings/(?P<ref>[A-Za-z0-9\-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( __CLASS__, 'check_booking_lookup_permission' ),
				'callback'            => array( __CLASS__, 'get_booking_by_ref' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/bookings',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => array( __CLASS__, 'check_admin_permission' ),
				'callback'            => array( __CLASS__, 'admin_list_bookings' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/bookings/(?P<id>\d+)/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( __CLASS__, 'check_admin_permission' ),
				'callback'            => array( __CLASS__, 'admin_cancel_booking' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/bookings/(?P<id>\d+)/confirm',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( __CLASS__, 'check_admin_permission' ),
				'callback'            => array( __CLASS__, 'admin_confirm_booking' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/admin/departures',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( __CLASS__, 'check_admin_permission' ),
					'callback'            => array( __CLASS__, 'admin_list_departures' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => array( __CLASS__, 'check_admin_permission' ),
					'callback'            => array( __CLASS__, 'admin_save_departure' ),
				),
			)
		);
	}

	/**
	 * Permission callback for admin-only endpoints.
	 */
	public static function check_admin_permission() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_not_logged_in',
				__( 'Authentication required.', 'tour-booking' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Insufficient permissions.', 'tour-booking' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Permission callback for customer booking lookup by ref.
	 * Requires either `manage_options` or matching `email` query parameter.
	 */
	public static function check_booking_lookup_permission( WP_REST_Request $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'A matching customer email query parameter is required.', 'tour-booking' ),
				array( 'status' => 403 )
			);
		}

		$ref     = (string) $request->get_param( 'ref' );
		$booking = TB_Booking_Service::get_booking_by_ref( $ref );

		if ( ! $booking || 0 !== strcasecmp( $email, (string) $booking['customer_email'] ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not authorized to view this booking.', 'tour-booking' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Format a tour post + editorial metadata + destinations + departures.
	 */
	private static function format_tour( WP_Post $post, array $departures ): array {
		return TB_Search_Service::format_tour_item( $post, $departures );
	}

	/**
	 * GET /health
	 */
	public static function get_health(): WP_REST_Response {
		global $wpdb;

		$db_ready        = TB_Database::tables_exist();
		$counts          = wp_count_posts( TB_Post_Types::POST_TYPE );
		$tour_count      = isset( $counts->publish ) ? (int) $counts->publish : 0;
		$departure_count = 0;

		if ( $db_ready ) {
			$departures_table = TB_Database::departures_table();
			$departure_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$departures_table}" );
		}

		return rest_ensure_response(
			array(
				'ok'              => true,
				'woocommerce'     => class_exists( 'WooCommerce' ),
				'seeded'          => (bool) get_option( 'tb_seeded_v1', false ),
				'db_ready'        => $db_ready,
				'tour_count'      => $tour_count,
				'departure_count' => $departure_count,
			)
		);
	}

	/**
	 * GET /tours
	 */
	public static function get_tours( WP_REST_Request $request ): WP_REST_Response {
		$per_page = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$page     = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );
		$search   = sanitize_text_field( (string) ( $request->get_param( 'search' ) ?? '' ) );
		$dest     = sanitize_text_field( (string) ( $request->get_param( 'destination' ) ?? '' ) );

		$include_past = false;
		if ( current_user_can( 'manage_options' ) && filter_var( $request->get_param( 'include_past' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$include_past = true;
		}

		$query_args = array(
			'post_type'      => TB_Post_Types::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);

		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		if ( '' !== $dest ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => TB_Post_Types::TAXONOMY_DEST,
					'field'    => is_numeric( $dest ) ? 'term_id' : 'slug',
					'terms'    => is_numeric( $dest ) ? absint( $dest ) : sanitize_title( $dest ),
				),
			);
		}

		$query    = new WP_Query( $query_args );
		$posts    = is_array( $query->posts ) ? $query->posts : array();
		$tour_ids = array_map( static fn( WP_Post $p ): int => (int) $p->ID, $posts );
		$grouped  = TB_Booking_Service::get_departures_for_tours( $tour_ids, $include_past );

		$tours = array();
		foreach ( $posts as $post ) {
			$tours[] = self::format_tour( $post, $grouped[ (int) $post->ID ] ?? array() );
		}

		return rest_ensure_response(
			array(
				'tours'    => $tours,
				'total'    => (int) $query->found_posts,
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
	}

	/**
	 * GET /tours/search
	 */
	public static function search_tours( WP_REST_Request $request ) {
		$search_param = $request->get_param( 'search' );
		if ( null === $search_param ) {
			$search_param = $request->get_param( 'q' );
		}

		$result = TB_Search_Service::search(
			array(
				'destination'     => $request->get_param( 'destination' ),
				'date_from'       => $request->get_param( 'date_from' ),
				'date_to'         => $request->get_param( 'date_to' ),
				'min_price'       => $request->get_param( 'min_price' ),
				'max_price'       => $request->get_param( 'max_price' ),
				'min_price_cents' => $request->get_param( 'min_price_cents' ),
				'max_price_cents' => $request->get_param( 'max_price_cents' ),
				'search'          => $search_param,
				'sort'            => $request->get_param( 'sort' ),
				'strict_sort'     => true,
				'page'            => $request->get_param( 'page' ) ?? 1,
				'per_page'        => $request->get_param( 'per_page' ) ?? TB_Search_Service::DEFAULT_PER_PAGE,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * GET /tours/(?P<id>\d+)
	 */
	public static function get_tour( WP_REST_Request $request ) {
		$tour_id = absint( $request->get_param( 'id' ) );
		$post    = get_post( $tour_id );

		if ( ! $post || TB_Post_Types::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'tour_not_found', __( 'Tour not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}
		if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $tour_id ) ) {
			return new WP_Error( 'tour_not_found', __( 'Tour not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		$include_past = current_user_can( 'manage_options' ) && filter_var( $request->get_param( 'include_past' ), FILTER_VALIDATE_BOOLEAN );
		$departures   = TB_Booking_Service::get_departures_for_tour( $tour_id, $include_past );

		return rest_ensure_response( self::format_tour( $post, $departures ) );
	}

	/**
	 * POST /bookings
	 */
	public static function create_booking( WP_REST_Request $request ) {
		$departure_id = $request->get_param( 'departure_id' );
		$seats        = $request->get_param( 'seats' );

		// Price/total fields supplied by the client are intentionally ignored; server calculates pricing.
		$customer_data = array(
			'customer_name'  => $request->get_param( 'customer_name' ),
			'customer_email' => $request->get_param( 'customer_email' ),
			'customer_phone' => $request->get_param( 'customer_phone' ),
			'notes'          => $request->get_param( 'notes' ),
		);

		$booking = TB_Booking_Service::create_booking(
			$departure_id,
			$seats,
			$customer_data,
			array(
				'user_id' => get_current_user_id(),
				'status'  => 'confirmed',
			)
		);

		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		$departure = TB_Booking_Service::get_departure( (int) $booking['departure_id'] );

		return new WP_REST_Response(
			array(
				'booking'   => $booking,
				'departure' => $departure,
			),
			201
		);
	}

	/**
	 * GET /bookings/(?P<ref>[A-Za-z0-9\-]+)
	 */
	public static function get_booking_by_ref( WP_REST_Request $request ) {
		$ref     = (string) $request->get_param( 'ref' );
		$booking = TB_Booking_Service::get_booking_by_ref( $ref );

		if ( ! $booking ) {
			return new WP_Error( 'booking_not_found', __( 'Booking not found.', 'tour-booking' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( array( 'booking' => $booking ) );
	}

	/**
	 * GET /admin/bookings
	 */
	public static function admin_list_bookings( WP_REST_Request $request ): WP_REST_Response {
		$res = TB_Booking_Service::get_bookings(
			array(
				'status'       => (string) ( $request->get_param( 'status' ) ?? 'all' ),
				'departure_id' => absint( $request->get_param( 'departure_id' ) ),
				'tour_id'      => absint( $request->get_param( 'tour_id' ) ),
				'search'       => (string) ( $request->get_param( 'search' ) ?? '' ),
				'page'         => max( 1, absint( $request->get_param( 'page' ) ?: 1 ) ),
				'per_page'     => max( 1, min( 200, absint( $request->get_param( 'per_page' ) ?: 25 ) ) ),
			)
		);

		return rest_ensure_response(
			array(
				'bookings' => $res['items'],
				'total'    => $res['total'],
				'page'     => $res['page'],
				'per_page' => $res['per_page'],
			)
		);
	}

	/**
	 * POST /admin/bookings/(?P<id>\d+)/cancel
	 */
	public static function admin_cancel_booking( WP_REST_Request $request ) {
		$booking_id = absint( $request->get_param( 'id' ) );
		$result     = TB_Booking_Service::cancel_booking( $booking_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'booking'   => $result,
				'departure' => TB_Booking_Service::get_departure( (int) $result['departure_id'] ),
			)
		);
	}

	/**
	 * POST /admin/bookings/(?P<id>\d+)/confirm
	 */
	public static function admin_confirm_booking( WP_REST_Request $request ) {
		$booking_id = absint( $request->get_param( 'id' ) );
		$result     = TB_Booking_Service::update_status( $booking_id, 'confirmed' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response(
			array(
				'booking'   => $result,
				'departure' => TB_Booking_Service::get_departure( (int) $result['departure_id'] ),
			)
		);
	}

	/**
	 * GET /admin/departures
	 */
	public static function admin_list_departures( WP_REST_Request $request ): WP_REST_Response {
		$items = TB_Booking_Service::list_departures(
			array(
				'tour_id'  => absint( $request->get_param( 'tour_id' ) ),
				'status'   => (string) ( $request->get_param( 'status' ) ?? '' ),
				'page'     => max( 1, absint( $request->get_param( 'page' ) ?: 1 ) ),
				'per_page' => max( 1, min( 200, absint( $request->get_param( 'per_page' ) ?: 100 ) ) ),
			)
		);

		return rest_ensure_response( array( 'departures' => $items ) );
	}

	/**
	 * POST /admin/departures (create or update a departure)
	 */
	public static function admin_save_departure( WP_REST_Request $request ) {
		$dep_id = absint( $request->get_param( 'id' ) );
		$data   = array();

		if ( null !== $request->get_param( 'departure_date' ) ) {
			$data['departure_date'] = (string) $request->get_param( 'departure_date' );
		}
		if ( null !== $request->get_param( 'price_cents' ) ) {
			$data['price_cents'] = $request->get_param( 'price_cents' );
		}
		if ( null !== $request->get_param( 'capacity' ) ) {
			$data['capacity'] = $request->get_param( 'capacity' );
		}
		if ( null !== $request->get_param( 'status' ) ) {
			$data['status'] = (string) $request->get_param( 'status' );
		}

		if ( $dep_id > 0 ) {
			$res = TB_Booking_Service::update_departure( $dep_id, $data );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return new WP_REST_Response( array( 'departure' => $res ), 200 );
		}

		$tour_id = absint( $request->get_param( 'tour_id' ) );
		$res     = TB_Booking_Service::create_departure( $tour_id, $data );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return new WP_REST_Response( array( 'departure' => $res ), 201 );
	}
}

