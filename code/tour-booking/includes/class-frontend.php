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
	 * Counter for generating unique catalog element IDs.
	 *
	 * @var int
	 */
	private static $catalog_instance = 0;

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
				'restUrl'         => esc_url_raw( rest_url( TB_REST_API::REST_NAMESPACE . '/bookings' ) ),
				'checkoutHoldUrl' => esc_url_raw( rest_url( TB_REST_API::REST_NAMESPACE . '/checkout/hold' ) ),
				'wooEnabled'      => class_exists( 'TB_WooCommerce' ) && TB_WooCommerce::is_woocommerce_active(),
				'restNonce'       => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'i18n'            => array(
					'submitting'      => __( 'Submitting booking...', 'tour-booking' ),
					'reservingHold'   => __( 'Creating checkout hold...', 'tour-booking' ),
					'submitLabel'     => __( 'Complete Booking', 'tour-booking' ),
					'wooSubmitLabel'  => __( 'Reserve & Pay via WooCommerce', 'tour-booking' ),
					'bookingSuccess'  => __( 'Booking confirmed!', 'tour-booking' ),
					'referenceLabel'  => __( 'Reference:', 'tour-booking' ),
					'totalLabel'      => __( 'Total:', 'tour-booking' ),
					'bookingError'    => __( 'Could not complete booking. Please review your details and try again.', 'tour-booking' ),
					'seatsAvailable'  => __( 'seats left', 'tour-booking' ),
					'soldOut'         => __( 'Sold Out', 'tour-booking' ),
				),
			)
		);

		wp_register_script(
			'tb-tour-search',
			TB_PLUGIN_URL . 'assets/js/tour-search.js',
			array(),
			TB_VERSION,
			true
		);

		wp_localize_script(
			'tb-tour-search',
			'tbSearchConfig',
			array(
				'searchUrl' => esc_url_raw( rest_url( TB_REST_API::REST_NAMESPACE . '/tours/search' ) ),
				'i18n'      => array(
					'loading'        => __( 'Searching tours...', 'tour-booking' ),
					'noResults'      => __( 'No bookable tours match your filters.', 'tour-booking' ),
					'fromPrice'      => __( 'From %s', 'tour-booking' ),
					'bookTour'       => __( 'Book Tour', 'tour-booking' ),
					'daySingular'    => __( '%d Day', 'tour-booking' ),
					'dayPlural'      => __( '%d Days', 'tour-booking' ),
					'openSingular'   => __( '%d open departure', 'tour-booking' ),
					'openPlural'     => __( '%d open departures', 'tour-booking' ),
					'nextDeparture'  => __( 'Next:', 'tour-booking' ),
					'showingResults' => __( 'Showing %1$d of %2$d bookable tours', 'tour-booking' ),
					'invalidDates'   => __( 'Start date cannot be after end date.', 'tour-booking' ),
					'invalidPrices'  => __( 'Minimum price cannot exceed maximum price.', 'tour-booking' ),
					'negativePrice'  => __( 'Prices cannot be negative.', 'tour-booking' ),
					'searchError'    => __( 'Could not load tours. Please check your filter values.', 'tour-booking' ),
					'previous'       => __( 'Previous', 'tour-booking' ),
					'next'           => __( 'Next', 'tour-booking' ),
					'pageOf'         => __( 'Page %1$d of %2$d', 'tour-booking' ),
				),
			)
		);

		$should_enqueue = is_singular( TB_Post_Types::POST_TYPE )
			|| is_post_type_archive( TB_Post_Types::POST_TYPE )
			|| is_tax( TB_Post_Types::TAXONOMY_DEST );

		if ( ! $should_enqueue && is_singular() ) {
			$post = get_post();
			if ( $post instanceof WP_Post ) {
				if (
					has_shortcode( $post->post_content, 'tour_booking_list' )
					|| has_shortcode( $post->post_content, 'tour_booking_form' )
					|| ( function_exists( 'has_block' ) && has_block( 'tour-booking/tours-grid', $post ) )
				) {
					$should_enqueue = true;
				}
			}
		}

		if ( $should_enqueue ) {
			wp_enqueue_style( 'tb-tour-booking' );
			wp_enqueue_script( 'tb-booking-form' );
			wp_enqueue_script( 'tb-tour-search' );
		}
	}

	/**
	 * Ensure assets are enqueued when invoked via shortcodes or blocks.
	 */
	public static function ensure_assets_enqueued(): void {
		if ( ! wp_style_is( 'tb-tour-booking', 'registered' ) || ! wp_script_is( 'tb-booking-form', 'registered' ) || ! wp_script_is( 'tb-tour-search', 'registered' ) ) {
			self::register_and_enqueue_assets();
		}
		wp_enqueue_style( 'tb-tour-booking' );
		wp_enqueue_script( 'tb-booking-form' );
		wp_enqueue_script( 'tb-tour-search' );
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
				'woo_enabled'     => class_exists( 'TB_WooCommerce' ) && TB_WooCommerce::is_woocommerce_active(),
			),
			true
		);
	}

	/**
	 * `[tour_booking_list]` shortcode: renders filterable tour catalog.
	 */
	public static function shortcode_tour_list( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'destination'  => '',
				'date_from'    => '',
				'date_to'      => '',
				'min_price'    => '',
				'max_price'    => '',
				'search'       => '',
				'sort'         => TB_Search_Service::DEFAULT_SORT,
				'per_page'     => 24,
				'layout'       => 'grid',
				'columns'      => 3,
				'show_filters' => 'true',
			),
			$atts,
			'tour_booking_list'
		);

		return self::render_tour_catalog(
			array(
				'destination'      => (string) $atts['destination'],
				'date_from'        => (string) $atts['date_from'],
				'date_to'          => (string) $atts['date_to'],
				'min_price'        => (string) $atts['min_price'],
				'max_price'        => (string) $atts['max_price'],
				'search'           => (string) $atts['search'],
				'sort'             => (string) $atts['sort'],
				'per_page'         => absint( $atts['per_page'] ),
				'layout'           => (string) $atts['layout'],
				'columns'          => absint( $atts['columns'] ),
				'show_filters'     => filter_var( $atts['show_filters'], FILTER_VALIDATE_BOOLEAN ),
				'use_query_params' => true,
			)
		);
	}

	/**
	 * Render the filterable tour catalog (used by `[tour_booking_list]` and Gutenberg block).
	 *
	 * @param array $args Catalog options and default filters.
	 * @return string
	 */
	public static function render_tour_catalog( array $args = array() ): string {
		self::ensure_assets_enqueued();

		$defaults = array(
			'destination'        => '',
			'date_from'          => '',
			'date_to'            => '',
			'min_price'          => '',
			'max_price'          => '',
			'search'             => '',
			'sort'               => TB_Search_Service::DEFAULT_SORT,
			'page'               => 1,
			'per_page'           => 24,
			'layout'             => 'grid',
			'columns'            => 3,
			'show_filters'       => true,
			'use_query_params'   => true,
			'wrapper_attributes' => '',
		);
		$opts = wp_parse_args( $args, $defaults );

		$layout       = in_array( $opts['layout'], array( 'grid', 'list' ), true ) ? (string) $opts['layout'] : 'grid';
		$columns      = max( 1, min( 4, absint( $opts['columns'] ) ?: 3 ) );
		$per_page     = max( 1, min( TB_Search_Service::MAX_PER_PAGE, absint( $opts['per_page'] ) ?: 24 ) );
		$show_filters = (bool) $opts['show_filters'];
		$use_get      = (bool) $opts['use_query_params'];

		$destination = trim( (string) $opts['destination'] );
		$date_from   = trim( (string) $opts['date_from'] );
		$date_to     = trim( (string) $opts['date_to'] );
		$min_price   = trim( (string) $opts['min_price'] );
		$max_price   = trim( (string) $opts['max_price'] );
		$search      = trim( (string) $opts['search'] );
		$sort        = TB_Search_Service::validate_sort( (string) $opts['sort'], false );
		$page        = max( 1, absint( $opts['page'] ) ?: 1 );

		if ( $use_get ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['tb_dest'] ) ) {
				$destination = sanitize_text_field( wp_unslash( $_GET['tb_dest'] ) );
			}
			if ( isset( $_GET['tb_date_from'] ) ) {
				$date_from = sanitize_text_field( wp_unslash( $_GET['tb_date_from'] ) );
			}
			if ( isset( $_GET['tb_date_to'] ) ) {
				$date_to = sanitize_text_field( wp_unslash( $_GET['tb_date_to'] ) );
			}
			if ( isset( $_GET['tb_min_price'] ) ) {
				$min_price = sanitize_text_field( wp_unslash( $_GET['tb_min_price'] ) );
			}
			if ( isset( $_GET['tb_max_price'] ) ) {
				$max_price = sanitize_text_field( wp_unslash( $_GET['tb_max_price'] ) );
			}
			if ( isset( $_GET['tb_q'] ) ) {
				$search = sanitize_text_field( wp_unslash( $_GET['tb_q'] ) );
			}
			if ( isset( $_GET['tb_sort'] ) ) {
				$sort = TB_Search_Service::validate_sort( sanitize_text_field( wp_unslash( $_GET['tb_sort'] ) ), false );
			}
			if ( isset( $_GET['tb_page'] ) ) {
				$page = max( 1, absint( wp_unslash( $_GET['tb_page'] ) ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		$search_result = TB_Search_Service::search(
			array(
				'destination' => $destination,
				'date_from'   => $date_from,
				'date_to'     => $date_to,
				'min_price'   => $min_price,
				'max_price'   => $max_price,
				'search'      => $search,
				'sort'        => $sort,
				'strict_sort' => false,
				'page'        => $page,
				'per_page'    => $per_page,
			)
		);

		$validation_error = '';
		$tours            = array();
		$total            = 0;
		$total_pages      = 0;

		if ( is_wp_error( $search_result ) ) {
			$validation_error = $search_result->get_error_message();
		} else {
			$tours       = $search_result['tours'];
			$total       = (int) $search_result['total'];
			$total_pages = (int) $search_result['total_pages'];
			$page        = (int) $search_result['page'];
		}

		$destinations = get_terms(
			array(
				'taxonomy'   => TB_Post_Types::TAXONOMY_DEST,
				'hide_empty' => true,
			)
		);
		if ( is_wp_error( $destinations ) || ! is_array( $destinations ) ) {
			$destinations = array();
		}

		$instance_id  = 'tb-cat-' . ( ++self::$catalog_instance );
		$filter_keys  = array( 'tb_dest', 'tb_date_from', 'tb_date_to', 'tb_min_price', 'tb_max_price', 'tb_q', 'tb_sort', 'tb_page' );
		$reset_url    = remove_query_arg( $filter_keys );
		if ( '' === $reset_url ) {
			$reset_url = home_url( '/' );
		}

		$sort_labels = array(
			'date_asc'   => __( 'Soonest Departure', 'tour-booking' ),
			'price_asc'  => __( 'Price: Low to High', 'tour-booking' ),
			'price_desc' => __( 'Price: High to Low', 'tour-booking' ),
			'title_asc'  => __( 'Title: A–Z', 'tour-booking' ),
		);

		$selected_dest_slug = '';
		if ( '' !== $destination ) {
			if ( ctype_digit( $destination ) ) {
				$matched_term = get_term_by( 'id', (int) $destination, TB_Post_Types::TAXONOMY_DEST );
				if ( $matched_term instanceof WP_Term ) {
					$selected_dest_slug = $matched_term->slug;
				}
			} else {
				$selected_dest_slug = strtolower( $destination );
			}
		}

		return TB_Templates::render(
			'frontend/tours-catalog.php',
			array(
				'opts'               => $opts,
				'layout'             => $layout,
				'columns'            => $columns,
				'per_page'           => $per_page,
				'show_filters'       => $show_filters,
				'instance_id'        => $instance_id,
				'reset_url'          => $reset_url,
				'destinations'       => $destinations,
				'selected_dest_slug' => $selected_dest_slug,
				'destination'        => $destination,
				'date_from'          => $date_from,
				'date_to'            => $date_to,
				'min_price'          => $min_price,
				'max_price'          => $max_price,
				'search'             => $search,
				'sort'               => $sort,
				'sort_labels'        => $sort_labels,
				'validation_error'   => $validation_error,
				'tours'              => $tours,
				'total'              => $total,
				'total_pages'        => $total_pages,
				'page'               => $page,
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

		$checkout_mode = isset( $_POST['tb_checkout_mode'] ) ? sanitize_key( wp_unslash( $_POST['tb_checkout_mode'] ) ) : 'direct';
		if ( 'woocommerce' === $checkout_mode && class_exists( 'TB_WooCommerce' ) ) {
			TB_WooCommerce::handle_checkout_hold_post();
			return;
		}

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

		if ( is_wp_error( $booking ) ) {
			self::redirect_with_flash_error( $tour_id, $booking->get_error_message() );
			return;
		}

		self::redirect_with_flash(
			$tour_id,
			array(
				'type'            => 'success',
				'booking_ref'     => $booking['booking_ref'],
				'seats'           => $booking['seats'],
				'total_formatted' => $booking['total_formatted'],
			)
		);
	}

	/**
	 * Redirect back to a tour page with an error flash notice.
	 */
	public static function redirect_with_flash_error( int $tour_id, string $message ): void {
		self::redirect_with_flash(
			$tour_id,
			array(
				'type'    => 'error',
				'message' => $message,
			)
		);
	}

	/**
	 * Persist a one-time flash notice transient and redirect back to the tour page.
	 */
	private static function redirect_with_flash( int $tour_id, array $payload ): void {
		try {
			$token = bin2hex( random_bytes( 12 ) );
		} catch ( Exception $e ) {
			$token = substr( wp_hash( wp_rand() . microtime() ), 0, 24 );
		}

		set_transient( 'tb_flash_' . $token, $payload, 60 );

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

