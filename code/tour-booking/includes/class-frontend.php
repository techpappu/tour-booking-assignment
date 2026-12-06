<?php
/**
 * Frontend rendering, shortcodes, asset loading, and non-JS form fallback.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Frontend {

	/**
	 * Guard against recursive `the_content` filtering.
	 *
	 * @var bool
	 */
	private static $is_rendering_content = false;

	/**
	 * Initialize frontend hooks.
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_and_enqueue_assets' ) );
		add_filter( 'the_content', array( __CLASS__, 'filter_tour_content' ), 20 );
		add_filter( 'render_block', array( __CLASS__, 'filter_archive_excerpt_block' ), 10, 2 );

		add_shortcode( 'tour_booking_list', array( __CLASS__, 'shortcode_tour_list' ) );
		add_shortcode( 'tour_booking_form', array( __CLASS__, 'shortcode_tour_form' ) );

		add_action( 'admin_post_tb_public_create_booking', array( __CLASS__, 'handle_public_booking_post' ) );
		add_action( 'admin_post_nopriv_tb_public_create_booking', array( __CLASS__, 'handle_public_booking_post' ) );
	}

	/**
	 * Register CSS/JS and enqueue when viewing tours or pages with tour shortcodes.
	 */
	public static function register_and_enqueue_assets(): void {
		wp_register_style(
			'tb-tour-booking',
			TB_PLUGIN_URL . 'assets/css/tour-booking.css',
			array(),
			TB_VERSION
		);

		wp_register_script(
			'tb-booking-form',
			TB_PLUGIN_URL . 'assets/js/booking-form.js',
			array(),
			TB_VERSION,
			true
		);

		wp_localize_script(
			'tb-booking-form',
			'tbBookingConfig',
			array(
				'restUrl'   => esc_url_raw( rest_url( TB_REST_API::REST_NAMESPACE . '/bookings' ) ),
				'restNonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'i18n'      => array(
					'submitting'      => __( 'Submitting booking...', 'tour-booking' ),
					'submitLabel'     => __( 'Complete Booking', 'tour-booking' ),
					'bookingSuccess'  => __( 'Booking confirmed!', 'tour-booking' ),
					'referenceLabel'  => __( 'Reference:', 'tour-booking' ),
					'totalLabel'      => __( 'Total:', 'tour-booking' ),
					'bookingError'    => __( 'Could not complete booking. Please review your details and try again.', 'tour-booking' ),
					'seatsAvailable'  => __( 'seats left', 'tour-booking' ),
					'soldOut'         => __( 'Sold Out', 'tour-booking' ),
				),
			)
		);

		$should_enqueue = is_singular( TB_Post_Types::POST_TYPE )
			|| is_post_type_archive( TB_Post_Types::POST_TYPE )
			|| is_tax( TB_Post_Types::TAXONOMY_DEST );

		if ( ! $should_enqueue && is_singular() ) {
			$post = get_post();
			if ( $post instanceof WP_Post ) {
				if ( has_shortcode( $post->post_content, 'tour_booking_list' ) || has_shortcode( $post->post_content, 'tour_booking_form' ) ) {
					$should_enqueue = true;
				}
			}
		}

		if ( $should_enqueue ) {
			wp_enqueue_style( 'tb-tour-booking' );
			wp_enqueue_script( 'tb-booking-form' );
		}
	}

	/**
	 * Ensure assets are enqueued when invoked via shortcodes.
	 */
	private static function ensure_assets_enqueued(): void {
		if ( ! wp_style_is( 'tb-tour-booking', 'registered' ) || ! wp_script_is( 'tb-booking-form', 'registered' ) ) {
			self::register_and_enqueue_assets();
		}
		wp_enqueue_style( 'tb-tour-booking' );
		wp_enqueue_script( 'tb-booking-form' );
	}

	/**
	 * Append tour metadata, departures, and booking form to single `tour` posts.
	 */
	public static function filter_tour_content( string $content ): string {
		if ( self::$is_rendering_content || is_admin() || is_feed() ) {
			return $content;
		}
		if ( ! is_singular( TB_Post_Types::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$tour_id = get_the_ID();
		if ( ! $tour_id ) {
			return $content;
		}

		self::$is_rendering_content = true;
		self::ensure_assets_enqueued();
		$extra_html                 = self::render_single_tour_panel( (int) $tour_id );
		self::$is_rendering_content = false;

		return $content . $extra_html;
	}

	/**
	 * Enrich tour archive cards inside block themes (Twenty Twenty-Four / Twenty Twenty-Five).
	 */
	public static function filter_archive_excerpt_block( string $block_content, array $block ): string {
		if ( is_admin() || ! isset( $block['blockName'] ) || 'core/post-excerpt' !== $block['blockName'] ) {
			return $block_content;
		}
		if ( ! is_post_type_archive( TB_Post_Types::POST_TYPE ) && ! is_tax( TB_Post_Types::TAXONOMY_DEST ) ) {
			return $block_content;
		}
		$tour_id = get_the_ID();
		if ( ! $tour_id || TB_Post_Types::POST_TYPE !== get_post_type( $tour_id ) ) {
			return $block_content;
		}

		self::ensure_assets_enqueued();
		$summary = self::render_tour_archive_meta( (int) $tour_id );
		return $block_content . $summary;
	}

	/**
	 * Render compact meta summary for archive cards.
	 */
	private static function render_tour_archive_meta( int $tour_id ): string {
		$meta       = TB_Post_Types::get_editorial_meta( $tour_id );
		$dests      = TB_Post_Types::get_destinations( $tour_id );
		$departures = TB_Booking_Service::get_departures_for_tour( $tour_id, false );

		$min_price = null;
		foreach ( $departures as $dep ) {
			if ( null === $min_price || $dep['price_cents'] < $min_price ) {
				$min_price = (int) $dep['price_cents'];
			}
		}

		return TB_Templates::render(
			'frontend/tour-archive-meta.php',
			array(
				'tour_id'      => $tour_id,
				'meta'         => $meta,
				'destinations' => $dests,
				'min_price'    => $min_price,
				'permalink'    => (string) get_permalink( $tour_id ),
			),
			true
		);
	}

	/**
	 * Render editorial details, departures list, and booking form for a single tour.
	 */
	public static function render_single_tour_panel( int $tour_id ): string {
		return TB_Templates::render(
			'frontend/single-tour.php',
			array(
				'flash'             => self::consume_flash_notice(),
				'destinations'      => TB_Post_Types::get_destinations( $tour_id ),
				'meta'              => TB_Post_Types::get_editorial_meta( $tour_id ),
				'booking_form_html' => self::render_booking_form_html( $tour_id ),
			),
			true
		);
	}

	/**
	 * Render departures table + booking form for a tour.
	 */
	public static function render_booking_form_html( int $tour_id ): string {
		$departures      = TB_Booking_Service::get_departures_for_tour( $tour_id, false );
		$available_deps  = array_values(
			array_filter(
				$departures,
				static fn( array $d ): bool => (int) $d['remaining_seats'] > 0
			)
		);
		$first_available = $available_deps[0] ?? null;

		return TB_Templates::render(
			'frontend/booking-form.php',
			array(
				'tour_id'         => $tour_id,
				'departures'      => $departures,
				'available_deps'  => $available_deps,
				'first_available' => $first_available,
			),
			true
		);
	}

	/**
	 * `[tour_booking_list]` shortcode: renders filterable tour catalog.
	 */
	public static function shortcode_tour_list( $atts = array() ): string {
		self::ensure_assets_enqueued();

		$atts = shortcode_atts(
			array(
				'destination' => '',
				'per_page'    => 24,
			),
			$atts,
			'tour_booking_list'
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected_dest = isset( $_GET['tb_dest'] ) ? sanitize_title( wp_unslash( $_GET['tb_dest'] ) ) : sanitize_title( (string) $atts['destination'] );

		$query_args = array(
			'post_type'      => TB_Post_Types::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, min( 50, absint( $atts['per_page'] ) ) ),
			'orderby'        => 'title',
			'order'          => 'ASC',
		);

		if ( '' !== $selected_dest ) {
			$query_args['tax_query'] = array(
				array(
					'taxonomy' => TB_Post_Types::TAXONOMY_DEST,
					'field'    => 'slug',
					'terms'    => $selected_dest,
				),
			);
		}

		$query        = new WP_Query( $query_args );
		$posts        = is_array( $query->posts ) ? $query->posts : array();
		$tour_ids     = array_map( static fn( WP_Post $p ): int => (int) $p->ID, $posts );
		$departures   = TB_Booking_Service::get_departures_for_tours( $tour_ids, false );
		$destinations = get_terms(
			array(
				'taxonomy'   => TB_Post_Types::TAXONOMY_DEST,
				'hide_empty' => true,
			)
		);

		$cards = array();
		foreach ( $posts as $post ) {
			$tid        = (int) $post->ID;
			$meta       = TB_Post_Types::get_editorial_meta( $tid );
			$tour_deps  = $departures[ $tid ] ?? array();
			$min_price  = null;
			$open_count = 0;
			foreach ( $tour_deps as $d ) {
				if ( null === $min_price || $d['price_cents'] < $min_price ) {
					$min_price = (int) $d['price_cents'];
				}
				if ( ! $d['is_sold_out'] ) {
					$open_count++;
				}
			}
			$cards[] = array(
				'id'            => $tid,
				'title'         => get_the_title( $post ),
				'permalink'     => (string) get_permalink( $tid ),
				'destinations'  => TB_Post_Types::get_destinations( $tid ),
				'duration_days' => (int) $meta['duration_days'],
				'excerpt'       => has_excerpt( $post ) ? get_the_excerpt( $post ) : wp_trim_words( wp_strip_all_tags( $post->post_content ), 22 ),
				'min_price'     => $min_price,
				'open_count'    => $open_count,
			);
		}

		return TB_Templates::render(
			'frontend/tours-catalog.php',
			array(
				'destinations'  => $destinations,
				'selected_dest' => $selected_dest,
				'cards'         => $cards,
			),
			true
		);
	}

	/**
	 * `[tour_booking_form]` shortcode.
	 */
	public static function shortcode_tour_form( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'tour_booking_form'
		);

		$tour_id = absint( $atts['id'] );
		if ( $tour_id <= 0 ) {
			$tour_id = get_the_ID();
		}
		if ( ! $tour_id || TB_Post_Types::POST_TYPE !== get_post_type( $tour_id ) ) {
			return '';
		}

		self::ensure_assets_enqueued();
		return self::render_booking_form_html( (int) $tour_id );
	}

	/**
	 * Handle non-JS fallback booking POST via admin-post.php.
	 */
	public static function handle_public_booking_post(): void {
		check_admin_referer( 'tb_public_booking', 'tb_booking_nonce' );

		$tour_id      = isset( $_POST['tour_id'] ) ? absint( wp_unslash( $_POST['tour_id'] ) ) : 0;
		$departure_id = isset( $_POST['departure_id'] ) ? absint( wp_unslash( $_POST['departure_id'] ) ) : 0;
		$seats        = isset( $_POST['seats'] ) ? wp_unslash( $_POST['seats'] ) : '';

		$customer_data = array(
			'customer_name'  => isset( $_POST['customer_name'] ) ? wp_unslash( $_POST['customer_name'] ) : '',
			'customer_email' => isset( $_POST['customer_email'] ) ? wp_unslash( $_POST['customer_email'] ) : '',
			'customer_phone' => isset( $_POST['customer_phone'] ) ? wp_unslash( $_POST['customer_phone'] ) : '',
			'notes'          => isset( $_POST['notes'] ) ? wp_unslash( $_POST['notes'] ) : '',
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

		try {
			$token = bin2hex( random_bytes( 12 ) );
		} catch ( Exception $e ) {
			$token = substr( wp_hash( wp_rand() . microtime() ), 0, 24 );
		}

		if ( is_wp_error( $booking ) ) {
			set_transient(
				'tb_flash_' . $token,
				array(
					'type'    => 'error',
					'message' => $booking->get_error_message(),
				),
				60
			);
		} else {
			set_transient(
				'tb_flash_' . $token,
				array(
					'type'            => 'success',
					'booking_ref'     => $booking['booking_ref'],
					'seats'           => $booking['seats'],
					'total_formatted' => $booking['total_formatted'],
				),
				60
			);
		}

		$redirect = ( $tour_id > 0 && get_permalink( $tour_id ) ) ? get_permalink( $tour_id ) : wp_get_referer();
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}

		wp_safe_redirect( add_query_arg( 'tb_notice', $token, $redirect ) );
		exit;
	}

	/**
	 * Read and delete one-time flash notice transient from query string.
	 */
	private static function consume_flash_notice(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['tb_notice'] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = preg_replace( '/[^a-f0-9]/i', '', (string) wp_unslash( $_GET['tb_notice'] ) );
		if ( '' === $token ) {
			return null;
		}
		$data = get_transient( 'tb_flash_' . $token );
		if ( ! is_array( $data ) ) {
			return null;
		}
		delete_transient( 'tb_flash_' . $token );
		return $data;
	}
}

