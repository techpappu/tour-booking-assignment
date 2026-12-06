<?php
/**
 * WooCommerce integration: virtual booking product, checkout holds, HPOS order hooks,
 * Action Scheduler hold expiry cleanup, and My Account customer self-service.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_WooCommerce {

	const OPTION_PRODUCT_ID       = '_tb_booking_product_id';
	const BOOKING_PRODUCT_SKU     = 'tb-tour-booking-seat';
	const MY_ACCOUNT_ENDPOINT     = 'tour-bookings';
	const CRON_EXPIRE_HOLDS_HOOK  = 'tb_expire_stale_holds';

	/**
	 * Register WooCommerce, My Account, and cron hooks.
	 */
	public static function init(): void {
		// My Account endpoint & query vars must register early during WP init.
		add_action( 'init', array( __CLASS__, 'add_my_account_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'add_query_vars' ) );
		add_filter( 'woocommerce_endpoint_' . self::MY_ACCOUNT_ENDPOINT . '_title', array( __CLASS__, 'filter_endpoint_title' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_account_menu_item' ) );
		add_action( 'woocommerce_account_' . self::MY_ACCOUNT_ENDPOINT . '_endpoint', array( __CLASS__, 'render_my_account_bookings' ) );

		// Customer admin-post handlers (authenticated + explicit nopriv 401).
		add_action( 'admin_post_tb_customer_cancel_booking', array( __CLASS__, 'handle_customer_cancel_post' ) );
		add_action( 'admin_post_nopriv_tb_customer_cancel_booking', array( __CLASS__, 'handle_nopriv_unauthorized' ) );

		add_action( 'admin_post_tb_wc_checkout_booking', array( __CLASS__, 'handle_checkout_hold_post' ) );
		add_action( 'admin_post_nopriv_tb_wc_checkout_booking', array( __CLASS__, 'handle_checkout_hold_post' ) );

		// Cart pricing, quantity locking, and item display.
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_authoritative_cart_pricing' ), 20, 1 );
		add_filter( 'woocommerce_cart_item_name', array( __CLASS__, 'filter_cart_item_name' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'filter_cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'filter_cart_item_quantity' ), 10, 3 );
		add_filter( 'woocommerce_update_cart_validation', array( __CLASS__, 'validate_cart_update_quantity' ), 10, 4 );
		add_filter( 'woocommerce_store_api_cart_item_quantity_validation', array( __CLASS__, 'validate_store_api_quantity' ), 10, 4 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( __CLASS__, 'filter_store_api_quantity_editable' ), 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( __CLASS__, 'filter_store_api_quantity_max' ), 10, 3 );

		// Cart & checkout hold validity enforcement (classic + Store API / Checkout block).
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'validate_classic_cart_holds' ) );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'validate_store_api_cart_holds' ), 10, 2 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_classic_checkout_holds' ) );

		// Order line item & order meta sync (HPOS-safe).
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'add_order_line_item_meta' ), 10, 4 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'sync_order_booking_meta' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'sync_store_api_order_meta' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'handle_classic_checkout_order_processed' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_store_api_checkout_order_processed' ), 10, 1 );

		// Idempotent payment & order status lifecycle hooks.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'handle_payment_complete' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'handle_order_processing' ), 10, 2 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'handle_order_completed' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'handle_order_cancelled' ), 10, 2 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'handle_order_failed' ), 10, 2 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'handle_order_refunded' ), 10, 2 );

		// Recurring stale hold expiration via Action Scheduler (with WP-Cron fallback).
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_interval' ) );
		add_action( self::CRON_EXPIRE_HOLDS_HOOK, array( 'TB_Booking_Service', 'expire_stale_holds' ) );
		add_action( 'init', array( __CLASS__, 'ensure_hold_cleanup_scheduled' ), 30 );
	}

	/**
	 * Check whether WooCommerce core is active and loaded.
	 */
	public static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}

	/**
	 * Register `tour-bookings` rewrite endpoint for WooCommerce My Account.
	 */
	public static function add_my_account_endpoint(): void {
		add_rewrite_endpoint( self::MY_ACCOUNT_ENDPOINT, EP_ROOT | EP_PAGES );
	}

	/**
	 * Register `tour-bookings` in WooCommerce query vars so endpoint detection & routing work cleanly.
	 *
	 * @param array $vars Existing WC query vars.
	 * @return array
	 */
	public static function add_query_vars( array $vars ): array {
		$vars[ self::MY_ACCOUNT_ENDPOINT ] = self::MY_ACCOUNT_ENDPOINT;
		return $vars;
	}

	/**
	 * Page title for the My Account Tour Bookings tab.
	 */
	public static function filter_endpoint_title(): string {
		return __( 'Tour Bookings', 'tour-booking' );
	}

	/**
	 * Insert "Tour Bookings" tab into WooCommerce My Account navigation.
	 *
	 * @param array $items Existing menu items.
	 * @return array
	 */
	public static function add_account_menu_item( array $items ): array {
		$updated  = array();
		$inserted = false;

		foreach ( $items as $key => $label ) {
			$updated[ $key ] = $label;
			if ( 'orders' === $key ) {
				$updated[ self::MY_ACCOUNT_ENDPOINT ] = __( 'Tour Bookings', 'tour-booking' );
				$inserted                             = true;
			}
		}

		if ( ! $inserted ) {
			$updated[ self::MY_ACCOUNT_ENDPOINT ] = __( 'Tour Bookings', 'tour-booking' );
		}

		return $updated;
	}

	/**
	 * Register a 1-minute WP-Cron schedule for fallback hold cleanup.
	 *
	 * @param array $schedules Existing WP-Cron schedules.
	 * @return array
	 */
	public static function register_cron_interval( array $schedules ): array {
		if ( ! isset( $schedules['tb_every_minute'] ) ) {
			$schedules['tb_every_minute'] = array(
				'interval' => 60,
				'display'  => __( 'Every Minute (Tour Booking Hold Cleanup)', 'tour-booking' ),
			);
		}
		return $schedules;
	}

	/**
	 * Ensure recurring 60s stale hold cleanup is scheduled via Action Scheduler or WP-Cron.
	 */
	public static function ensure_hold_cleanup_scheduled(): void {
		if (
			function_exists( 'as_next_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& class_exists( 'ActionScheduler' )
			&& method_exists( 'ActionScheduler', 'is_initialized' )
			&& ActionScheduler::is_initialized()
		) {
			if ( false === as_next_scheduled_action( self::CRON_EXPIRE_HOLDS_HOOK, array(), 'tour-booking' ) ) {
				as_schedule_recurring_action( time() + 60, 60, self::CRON_EXPIRE_HOLDS_HOOK, array(), 'tour-booking' );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::CRON_EXPIRE_HOLDS_HOOK ) ) {
			wp_schedule_event( time() + 60, 'tb_every_minute', self::CRON_EXPIRE_HOLDS_HOOK );
		}
	}

	/**
	 * Ensure the hidden virtual WooCommerce booking product exists and is properly configured.
	 */
	public static function ensure_booking_product(): int {
		if ( ! self::is_woocommerce_active() || ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}

		$product_id = absint( get_option( self::OPTION_PRODUCT_ID, 0 ) );
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : false;

		if ( ! $product || 'trash' === get_post_status( $product_id ) ) {
			$by_sku = function_exists( 'wc_get_product_id_by_sku' ) ? absint( wc_get_product_id_by_sku( self::BOOKING_PRODUCT_SKU ) ) : 0;
			if ( $by_sku > 0 && 'trash' !== get_post_status( $by_sku ) ) {
				$product_id = $by_sku;
				$product    = wc_get_product( $product_id );
			}
		}

		if ( ! $product ) {
			$product = new WC_Product_Simple();
			$product->set_name( __( 'Tour Booking Reservation', 'tour-booking' ) );
			$product->set_sku( self::BOOKING_PRODUCT_SKU );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_virtual( true );
			$product->set_sold_individually( true );
			$product->set_regular_price( '0' );
			$product->set_price( '0' );
			$product->set_tax_status( 'none' );
			$product->set_manage_stock( false );
			$product_id = (int) $product->save();
			if ( $product_id > 0 ) {
				update_option( self::OPTION_PRODUCT_ID, $product_id );
			}
			return $product_id;
		}

		$dirty = false;
		if ( ! $product->is_virtual() ) {
			$product->set_virtual( true );
			$dirty = true;
		}
		if ( 'hidden' !== $product->get_catalog_visibility() ) {
			$product->set_catalog_visibility( 'hidden' );
			$dirty = true;
		}
		if ( ! $product->is_sold_individually() ) {
			$product->set_sold_individually( true );
			$dirty = true;
		}
		if ( 'publish' !== $product->get_status() ) {
			$product->set_status( 'publish' );
			$dirty = true;
		}
		if ( 'none' !== $product->get_tax_status() ) {
			$product->set_tax_status( 'none' );
			$dirty = true;
		}
		if ( $dirty ) {
			$product->save();
		}

		if ( absint( get_option( self::OPTION_PRODUCT_ID, 0 ) ) !== (int) $product->get_id() ) {
			update_option( self::OPTION_PRODUCT_ID, (int) $product->get_id() );
		}

		return (int) $product->get_id();
	}

	/**
	 * Initialize WooCommerce session & cart safely in both frontend and REST API contexts.
	 */
	public static function ensure_wc_cart_loaded(): bool {
		if ( ! self::is_woocommerce_active() ) {
			return false;
		}
		if ( ! did_action( 'before_woocommerce_init' ) || doing_action( 'before_woocommerce_init' ) ) {
			return false;
		}

		if ( null === WC()->session || null === WC()->cart ) {
			if ( function_exists( 'wc_load_cart' ) ) {
				wc_load_cart();
			} else {
				WC()->initialize_session();
				WC()->initialize_cart();
			}
		}

		if ( null === WC()->session || null === WC()->cart ) {
			return false;
		}

		// Hydrate cart contents from session if `wp_loaded` fired prior to `wc_load_cart()`.
		WC()->cart->get_cart();
		return true;
	}

	/**
	 * Create a `pending_payment` seat hold and add the tour booking item to the WooCommerce cart.
	 *
	 * @param int   $departure_id  Departure ID.
	 * @param mixed $seats         Requested seat count.
	 * @param array $customer_data Customer name/email/phone/notes.
	 * @param int   $user_id       Optional WP user ID.
	 * @param int   $hold_seconds  Hold TTL in seconds (default 900s = 15 minutes).
	 * @return array|WP_Error
	 */
	public static function start_checkout_hold( $departure_id, $seats, array $customer_data, int $user_id = 0, int $hold_seconds = TB_Booking_Service::HOLD_TTL_SECONDS ) {
		if ( ! self::is_woocommerce_active() ) {
			return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is required for online checkout.', 'tour-booking' ), array( 'status' => 503 ) );
		}

		$hold_seconds    = max( 1, min( 86400, (int) $hold_seconds ) );
		$hold_expires_at = gmdate( 'Y-m-d H:i:s', time() + $hold_seconds );
		$effective_uid   = $user_id > 0 ? $user_id : get_current_user_id();

		// Pre-hold live supplier check when departure is synced with an external supplier.
		$dep_id_int = absint( $departure_id );
		if (
			$dep_id_int > 0
			&& ! is_bool( $seats )
			&& ! is_array( $seats )
			&& ! is_object( $seats )
			&& false !== filter_var( $seats, FILTER_VALIDATE_INT )
			&& (int) $seats >= TB_Booking_Service::MIN_SEATS
			&& class_exists( 'TB_Supplier_Sync' )
			&& TB_Supplier_Sync::is_configured()
		) {
			$dep_check = TB_Booking_Service::get_departure( $dep_id_int );
			if ( $dep_check && '' !== (string) ( $dep_check['supplier_departure_id'] ?? '' ) ) {
				$avail = TB_Supplier_Sync::check_live_availability( $dep_check, (int) $seats );
				if ( is_wp_error( $avail ) ) {
					return $avail;
				}
			}
		}

		$booking = TB_Booking_Service::create_booking(
			$departure_id,
			$seats,
			$customer_data,
			array(
				'status'          => 'pending_payment',
				'hold_expires_at' => $hold_expires_at,
				'user_id'         => $effective_uid,
			)
		);

		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		$product_id = self::ensure_booking_product();
		if ( $product_id <= 0 || ! self::ensure_wc_cart_loaded() ) {
			TB_Booking_Service::cancel_booking( (int) $booking['id'] );
			return new WP_Error( 'wc_cart_unavailable', __( 'Could not initialize WooCommerce checkout session.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		WC()->cart->empty_cart();

		$cart_item_data = array(
			'tb_booking_id'      => (int) $booking['id'],
			'tb_booking_ref'     => (string) $booking['booking_ref'],
			'tb_departure_id'    => (int) $booking['departure_id'],
			'tb_tour_id'         => (int) $booking['tour_id'],
			'tb_tour_title'      => (string) $booking['tour_title'],
			'tb_departure_date'  => (string) ( $booking['departure_date'] ?? '' ),
			'tb_seats'           => (int) $booking['seats'],
			'tb_hold_expires_at' => (string) $booking['hold_expires_at'],
			'unique_key'         => md5( $booking['id'] . '|' . $booking['booking_ref'] ),
		);

		$cart_item_key = WC()->cart->add_to_cart( $product_id, 1, 0, array(), $cart_item_data );
		if ( ! $cart_item_key ) {
			TB_Booking_Service::cancel_booking( (int) $booking['id'] );
			return new WP_Error( 'wc_cart_add_failed', __( 'Could not add reservation to cart.', 'tour-booking' ), array( 'status' => 500 ) );
		}

		// Pre-populate WC customer billing details from booking when empty.
		if ( WC()->customer ) {
			$name_parts = preg_split( '/\s+/', trim( (string) $booking['customer_name'] ), 2 );
			$first_name = is_array( $name_parts ) && ! empty( $name_parts[0] ) ? $name_parts[0] : '';
			$last_name  = is_array( $name_parts ) && ! empty( $name_parts[1] ) ? $name_parts[1] : '';

			if ( '' === (string) WC()->customer->get_billing_email() && is_email( $booking['customer_email'] ) ) {
				WC()->customer->set_billing_email( $booking['customer_email'] );
			}
			if ( '' === (string) WC()->customer->get_billing_first_name() && '' !== $first_name ) {
				WC()->customer->set_billing_first_name( $first_name );
			}
			if ( '' === (string) WC()->customer->get_billing_last_name() && '' !== $last_name ) {
				WC()->customer->set_billing_last_name( $last_name );
			}
			if ( '' === (string) WC()->customer->get_billing_phone() && '' !== (string) $booking['customer_phone'] ) {
				WC()->customer->set_billing_phone( $booking['customer_phone'] );
			}
			WC()->customer->save();
		}

		WC()->cart->calculate_totals();
		WC()->cart->set_session();
		WC()->cart->maybe_set_cart_cookies();

		$cart_token = '';
		if ( WC()->session ) {
			if ( method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
				WC()->session->set_customer_session_cookie( true );
			}
			if ( method_exists( WC()->session, 'save_data' ) ) {
				WC()->session->save_data();
			}
			if (
				class_exists( '\Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils' )
				&& method_exists( WC()->session, 'get_customer_id' )
			) {
				$cid = (string) WC()->session->get_customer_id();
				if ( '' !== $cid ) {
					$cart_token = \Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils::get_cart_token( $cid );
				}
			}
		}

		return array(
			'booking'         => $booking,
			'departure'       => TB_Booking_Service::get_departure( (int) $booking['departure_id'] ),
			'checkout_url'    => wc_get_checkout_url(),
			'cart_item_key'   => (string) $cart_item_key,
			'cart_token'      => $cart_token,
			'store_api_nonce' => wp_create_nonce( 'wc_store_api' ),
		);
	}

	/**
	 * Enforce authoritative server-side booking pricing and quantity=1 inside WooCommerce cart totals.
	 *
	 * @param WC_Cart $cart WooCommerce cart object.
	 */
	public static function apply_authoritative_cart_pricing( $cart ): void {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		if ( is_admin() && ! defined( 'DOING_AJAX' ) && ! wp_doing_ajax() ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( empty( $cart_item['tb_booking_id'] ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}

			$booking = TB_Booking_Service::get_booking( (int) $cart_item['tb_booking_id'] );
			if ( ! $booking ) {
				continue;
			}

			$authoritative_total = ( (int) $booking['total_cents'] ) / 100;
			$cart_item['data']->set_price( $authoritative_total );
			$cart_item['data']->set_regular_price( (string) $authoritative_total );
			$cart_item['data']->set_name(
				sprintf(
					/* translators: 1: tour title, 2: booking ref */
					__( '%1$s (%2$s)', 'tour-booking' ),
					$booking['tour_title'],
					$booking['booking_ref']
				)
			);

			// Lock cart item quantity to 1 to prevent client quantity/price manipulation.
			if ( 1 !== (int) ( $cart_item['quantity'] ?? 1 ) && isset( $cart->cart_contents[ $cart_item_key ] ) ) {
				$cart->cart_contents[ $cart_item_key ]['quantity'] = 1;
			}
		}
	}

	/**
	 * Render readable tour title for booking cart items.
	 */
	public static function filter_cart_item_name( string $name, array $cart_item, string $cart_item_key ): string {
		if ( empty( $cart_item['tb_booking_id'] ) ) {
			return $name;
		}

		$booking    = TB_Booking_Service::get_booking( (int) $cart_item['tb_booking_id'] );
		$tour_title = $booking ? (string) $booking['tour_title'] : (string) ( $cart_item['tb_tour_title'] ?? '' );
		if ( '' === $tour_title ) {
			return $name;
		}

		return esc_html( $tour_title );
	}

	/**
	 * Display tour booking metadata lines in Cart & Checkout.
	 */
	public static function filter_cart_item_data( array $item_data, array $cart_item ): array {
		if ( empty( $cart_item['tb_booking_id'] ) ) {
			return $item_data;
		}

		$booking = TB_Booking_Service::get_booking( (int) $cart_item['tb_booking_id'] );
		$ref     = $booking ? $booking['booking_ref'] : (string) ( $cart_item['tb_booking_ref'] ?? '' );
		$date    = $booking ? (string) ( $booking['departure_date'] ?? '' ) : (string) ( $cart_item['tb_departure_date'] ?? '' );
		$seats   = $booking ? (int) $booking['seats'] : (int) ( $cart_item['tb_seats'] ?? 1 );
		$expires = $booking ? (string) ( $booking['hold_expires_at'] ?? '' ) : (string) ( $cart_item['tb_hold_expires_at'] ?? '' );

		if ( '' !== $ref ) {
			$item_data[] = array(
				'key'   => __( 'Booking Ref', 'tour-booking' ),
				'value' => $ref,
			);
		}
		if ( '' !== $date ) {
			$item_data[] = array(
				'key'   => __( 'Departure (UTC)', 'tour-booking' ),
				'value' => $date,
			);
		}
		$item_data[] = array(
			'key'   => __( 'Seats', 'tour-booking' ),
			'value' => (string) $seats,
		);
		if ( '' !== $expires ) {
			$item_data[] = array(
				'key'   => __( 'Hold Expires (UTC)', 'tour-booking' ),
				'value' => $expires,
			);
		}

		return $item_data;
	}

	/**
	 * Lock classic cart quantity column to 1 for booking items.
	 */
	public static function filter_cart_item_quantity( string $product_quantity, string $cart_item_key, array $cart_item ): string {
		if ( empty( $cart_item['tb_booking_id'] ) ) {
			return $product_quantity;
		}
		return sprintf(
			'1 <input type="hidden" name="cart[%s][qty]" value="1" />',
			esc_attr( $cart_item_key )
		);
	}

	/**
	 * Reject classic cart quantity changes for tour booking items.
	 */
	public static function validate_cart_update_quantity( bool $passed, string $cart_item_key, array $values, $quantity ): bool {
		if ( ! empty( $values['tb_booking_id'] ) && 1 !== (int) $quantity ) {
			wc_add_notice( __( 'Tour booking item quantity cannot be modified in the cart.', 'tour-booking' ), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * Reject Store API cart item quantity changes for tour booking items.
	 *
	 * @param true|WP_Error $valid     Current validation result.
	 * @param mixed         $quantity  Requested quantity.
	 * @param WC_Product    $product   Product instance.
	 * @param array         $cart_item Cart item array.
	 * @return true|WP_Error
	 */
	public static function validate_store_api_quantity( $valid, $quantity, $product, array $cart_item ) {
		if ( ! empty( $cart_item['tb_booking_id'] ) && 1 !== (int) $quantity ) {
			return new WP_Error(
				'tb_quantity_locked',
				__( 'Tour booking quantity cannot be changed in the cart.', 'tour-booking' ),
				array( 'status' => 400 )
			);
		}
		return $valid;
	}

	/**
	 * Disable quantity editing in WooCommerce Cart Block for booking items.
	 */
	public static function filter_store_api_quantity_editable( bool $editable, $product, array $cart_item ): bool {
		if ( ! empty( $cart_item['tb_booking_id'] ) ) {
			return false;
		}
		return $editable;
	}

	/**
	 * Cap Store API max quantity at 1 for booking items.
	 */
	public static function filter_store_api_quantity_max( $max, $product, array $cart_item ) {
		if ( ! empty( $cart_item['tb_booking_id'] ) ) {
			return 1;
		}
		return $max;
	}

	/**
	 * Validate all tour booking holds currently in the WooCommerce cart.
	 *
	 * @return WP_Error[]
	 */
	public static function collect_cart_hold_errors(): array {
		if ( ! self::is_woocommerce_active() || ! WC()->cart ) {
			return array();
		}

		$errors  = array();
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item['tb_booking_id'] ) ) {
				continue;
			}

			$booking_id = (int) $cart_item['tb_booking_id'];
			$booking    = TB_Booking_Service::get_booking( $booking_id );
			if ( ! $booking ) {
				$errors[] = new WP_Error( 'tb_booking_missing', __( 'Your tour booking could not be found. Please start a new reservation.', 'tour-booking' ) );
				continue;
			}

			if ( 'pending_payment' === $booking['status'] && ! empty( $booking['hold_expires_at'] ) && $booking['hold_expires_at'] <= $now_utc ) {
				TB_Booking_Service::expire_hold_by_id( $booking_id );
				$booking = TB_Booking_Service::get_booking( $booking_id );
			}

			if ( ! $booking || 'pending_payment' !== $booking['status'] ) {
				$ref      = $booking ? $booking['booking_ref'] : (string) ( $cart_item['tb_booking_ref'] ?? '' );
				$errors[] = new WP_Error(
					'tb_hold_expired',
					sprintf(
						/* translators: %s: booking reference */
						__( 'Your reservation hold (%s) has expired or is no longer active. Please select your tour dates again.', 'tour-booking' ),
						$ref
					)
				);
				continue;
			}

			$current_uid = get_current_user_id();
			if ( $current_uid > 0 && (int) $booking['user_id'] > 0 && (int) $booking['user_id'] !== $current_uid ) {
				$errors[] = new WP_Error( 'tb_booking_owner_mismatch', __( 'This reservation belongs to a different user account.', 'tour-booking' ) );
			}
		}

		return $errors;
	}

	/**
	 * Add WC error notices during classic cart/checkout validation when a hold is invalid/expired.
	 */
	public static function validate_classic_cart_holds(): void {
		foreach ( self::collect_cart_hold_errors() as $err ) {
			if ( function_exists( 'wc_add_notice' ) && ! wc_has_notice( $err->get_error_message(), 'error' ) ) {
				wc_add_notice( $err->get_error_message(), 'error' );
			}
		}
	}

	/**
	 * Block Store API cart & checkout when a hold is invalid/expired.
	 */
	public static function validate_store_api_cart_holds( WP_Error $errors, $cart ): void {
		foreach ( self::collect_cart_hold_errors() as $err ) {
			$errors->add( $err->get_error_code(), $err->get_error_message() );
		}
	}

	/**
	 * Block classic checkout form submission when a hold has expired.
	 */
	public static function validate_classic_checkout_holds(): void {
		foreach ( self::collect_cart_hold_errors() as $err ) {
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( $err->get_error_message(), 'error' );
			}
		}
	}

	/**
	 * Persist booking metadata on WooCommerce order line items (HPOS-safe).
	 */
	public static function add_order_line_item_meta( $item, string $cart_item_key, array $values, $order ): void {
		if ( empty( $values['tb_booking_id'] ) || ! is_object( $item ) || ! method_exists( $item, 'add_meta_data' ) ) {
			return;
		}

		$item->add_meta_data( '_tb_booking_id', (int) $values['tb_booking_id'], true );
		$item->add_meta_data( '_tb_booking_ref', sanitize_text_field( (string) ( $values['tb_booking_ref'] ?? '' ) ), true );
		$item->add_meta_data( '_tb_departure_id', absint( $values['tb_departure_id'] ?? 0 ), true );
		$item->add_meta_data( '_tb_seats', absint( $values['tb_seats'] ?? 1 ), true );

		if ( ! empty( $values['tb_booking_ref'] ) ) {
			$item->add_meta_data( __( 'Booking Ref', 'tour-booking' ), sanitize_text_field( (string) $values['tb_booking_ref'] ), true );
		}
		if ( ! empty( $values['tb_departure_date'] ) ) {
			$item->add_meta_data( __( 'Departure (UTC)', 'tour-booking' ), sanitize_text_field( (string) $values['tb_departure_date'] ), true );
		}
	}

	/**
	 * Extract linked booking IDs from an order's meta, line items, and tb_bookings table.
	 *
	 * @return int[]
	 */
	public static function extract_booking_ids_from_order( WC_Order $order ): array {
		$ids = array();

		$meta_ids = $order->get_meta( '_tb_booking_ids' );
		if ( is_array( $meta_ids ) ) {
			foreach ( $meta_ids as $bid ) {
				$bid = absint( $bid );
				if ( $bid > 0 ) {
					$ids[] = $bid;
				}
			}
		}

		foreach ( $order->get_items() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_meta' ) ) {
				$bid = absint( $item->get_meta( '_tb_booking_id' ) );
				if ( $bid > 0 ) {
					$ids[] = $bid;
				}
			}
		}

		$order_id = (int) $order->get_id();
		if ( $order_id > 0 ) {
			foreach ( TB_Booking_Service::get_bookings_by_order( $order_id ) as $bk ) {
				$ids[] = (int) $bk['id'];
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Sync `_tb_booking_ids` onto `$order` during classic checkout creation (HPOS-safe).
	 */
	public static function sync_order_booking_meta( $order, $data = array() ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$ids = self::extract_booking_ids_from_order( $order );
		if ( ! empty( $ids ) ) {
			$order->update_meta_data( '_tb_booking_ids', $ids );
		}
	}

	/**
	 * Sync `_tb_booking_ids` onto `$order` during Store API checkout meta update (HPOS-safe).
	 */
	public static function sync_store_api_order_meta( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$ids = self::extract_booking_ids_from_order( $order );
		if ( ! empty( $ids ) ) {
			$order->update_meta_data( '_tb_booking_ids', $ids );
		}
	}

	/**
	 * Link bookings to order immediately after classic checkout creates the order ID.
	 */
	public static function handle_classic_checkout_order_processed( int $order_id, array $posted_data, $order ): void {
		$wc_order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $wc_order ) {
			return;
		}
		self::attach_order_bookings( $wc_order );
	}

	/**
	 * Validate hold validity and link bookings on Store API checkout placement.
	 *
	 * @throws \Exception When a hold has already expired or is invalid.
	 */
	public static function handle_store_api_checkout_order_processed( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$booking_ids = self::extract_booking_ids_from_order( $order );
		if ( empty( $booking_ids ) ) {
			return;
		}

		$now_utc = gmdate( 'Y-m-d H:i:s' );
		foreach ( $booking_ids as $bid ) {
			$booking = TB_Booking_Service::get_booking( $bid );
			if ( $booking && 'pending_payment' === $booking['status'] && ! empty( $booking['hold_expires_at'] ) && $booking['hold_expires_at'] <= $now_utc ) {
				TB_Booking_Service::expire_hold_by_id( $bid );
				$booking = TB_Booking_Service::get_booking( $bid );
			}
			if ( ! $booking || 'pending_payment' !== $booking['status'] ) {
				$message = __( 'Your reservation hold has expired or is no longer available. Please start a new booking.', 'tour-booking' );
				if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
					throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'tb_hold_expired', esc_html( $message ), 409 );
				}
				throw new \Exception( esc_html( $message ) );
			}
		}

		self::attach_order_bookings( $order );
	}

	/**
	 * Persist `_tb_booking_ids` meta on order and update `wc_order_id` on linked booking rows.
	 */
	private static function attach_order_bookings( WC_Order $order ): void {
		$booking_ids = self::extract_booking_ids_from_order( $order );
		if ( empty( $booking_ids ) ) {
			return;
		}

		$order->update_meta_data( '_tb_booking_ids', $booking_ids );
		$order->save();

		foreach ( $booking_ids as $bid ) {
			TB_Booking_Service::attach_wc_order( $bid, (int) $order->get_id() );
		}
	}

	/**
	 * Hook callbacks for payment completion & paid order transitions.
	 */
	public static function handle_payment_complete( int $order_id ): void {
		self::handle_order_paid( $order_id );
	}

	public static function handle_order_processing( int $order_id, $order = null ): void {
		self::handle_order_paid( $order_id, $order );
	}

	public static function handle_order_completed( int $order_id, $order = null ): void {
		self::handle_order_paid( $order_id, $order );
	}

	/**
	 * Idempotently confirm tour bookings linked to a paid WooCommerce order.
	 */
	public static function handle_order_paid( int $order_id, $order = null ): void {
		$wc_order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $wc_order ) {
			return;
		}

		if (
			'yes' === $wc_order->get_meta( '_tb_bookings_confirmed' )
			|| 'yes' === $wc_order->get_meta( '_tb_sync_conflict' )
		) {
			return;
		}

		$booking_ids = self::extract_booking_ids_from_order( $wc_order );
		if ( empty( $booking_ids ) ) {
			return;
		}

		$confirmed_refs = array();
		$has_error      = false;
		$has_conflict   = false;
		$conflict_notes = array();

		foreach ( $booking_ids as $bid ) {
			$res = TB_Booking_Service::confirm_booking_from_wc_order( $bid, (int) $wc_order->get_id() );
			if ( is_wp_error( $res ) ) {
				$has_error = true;
				if ( 'sync_conflict' === $res->get_error_code() ) {
					$has_conflict     = true;
					$conflict_notes[] = sprintf(
						/* translators: 1: booking ID, 2: error reason */
						__( 'Supplier sync conflict on booking #%1$d (%2$s). Booking marked sync_conflict and requires refund.', 'tour-booking' ),
						$bid,
						$res->get_error_message()
					);
				} else {
					$wc_order->update_meta_data( '_tb_refund_required', 'yes' );
					$wc_order->add_order_note(
						sprintf(
							/* translators: 1: booking ID, 2: error reason */
							__( 'Tour booking #%1$d could not be confirmed (%2$s). Status marked refund_required.', 'tour-booking' ),
							$bid,
							$res->get_error_message()
						)
					);
				}
			} else {
				$confirmed_refs[] = $res['booking_ref'];
			}
		}

		$wc_order->update_meta_data( '_tb_booking_ids', $booking_ids );

		if ( $has_conflict ) {
			$wc_order->update_meta_data( '_tb_sync_conflict', 'yes' );
			$wc_order->update_meta_data( '_tb_refund_required', 'yes' );
			$wc_order->update_meta_data( '_tb_bookings_released', 'yes' );
			$wc_order->save();

			$refund_status = 'manual_refund_required';
			$remaining     = (float) $wc_order->get_remaining_refund_amount();
			if ( $remaining > 0 && function_exists( 'wc_create_refund' ) ) {
				$refund = wc_create_refund(
					array(
						'amount'         => $remaining,
						'reason'         => __( 'Supplier inventory sync conflict (last seat sold by external agency).', 'tour-booking' ),
						'order_id'       => (int) $wc_order->get_id(),
						'refund_payment' => true,
						'restock_items'  => false,
					)
				);
				if ( is_wp_error( $refund ) ) {
					$refund_status    = 'manual_refund_required';
					$conflict_notes[] = sprintf(
						/* translators: %s: refund error message */
						__( 'Automatic refund unavailable (%s); _tb_refund_status set to manual_refund_required.', 'tour-booking' ),
						$refund->get_error_message()
					);
				} else {
					$refund_status    = 'refunded';
					$conflict_notes[] = sprintf(
						/* translators: %d: WooCommerce refund ID */
						__( 'Automatic WooCommerce refund #%d created for sync conflict.', 'tour-booking' ),
						$refund->get_id()
					);
				}
			}

			$wc_order->update_meta_data( '_tb_refund_status', $refund_status );
			$wc_order->add_order_note( implode( ' ', $conflict_notes ) );
		} elseif ( ! $has_error ) {
			$wc_order->update_meta_data( '_tb_bookings_confirmed', 'yes' );
			if ( ! empty( $confirmed_refs ) ) {
				$wc_order->add_order_note(
					sprintf(
						/* translators: %s: comma-separated booking refs */
						__( 'Confirmed tour booking(s): %s.', 'tour-booking' ),
						implode( ', ', $confirmed_refs )
					)
				);
			}
		}
		$wc_order->save();
	}

	/**
	 * Hook callbacks for cancelled/failed/refunded order statuses.
	 */
	public static function handle_order_cancelled( int $order_id, $order = null ): void {
		self::handle_order_released( $order_id, 'cancelled', $order );
	}

	public static function handle_order_failed( int $order_id, $order = null ): void {
		self::handle_order_released( $order_id, 'cancelled', $order );
	}

	public static function handle_order_refunded( int $order_id, $order = null ): void {
		self::handle_order_released( $order_id, 'refunded', $order );
	}

	/**
	 * Idempotently release seats for bookings linked to a cancelled/failed/refunded order.
	 */
	public static function handle_order_released( int $order_id, string $target_status, $order = null ): void {
		$wc_order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $wc_order ) {
			return;
		}

		if ( 'yes' === $wc_order->get_meta( '_tb_bookings_released' ) ) {
			return;
		}

		$booking_ids = self::extract_booking_ids_from_order( $wc_order );
		if ( empty( $booking_ids ) ) {
			return;
		}

		foreach ( $booking_ids as $bid ) {
			$booking = TB_Booking_Service::get_booking( $bid );
			if ( ! $booking ) {
				continue;
			}
			// Preserve existing released statuses (e.g., customer-cancelled stays `cancelled` even if order later transitions to `refunded`).
			if ( in_array( $booking['status'], TB_Booking_Service::HOLDING_STATUSES, true ) ) {
				TB_Booking_Service::update_status( $bid, $target_status );
			}
		}

		$wc_order->update_meta_data( '_tb_bookings_released', 'yes' );
		$wc_order->save();
	}

	/**
	 * Attempt refund or record refund note on the linked WooCommerce order after customer cancellation.
	 *
	 * @return array{order_id: int, status: string, refund_status: string, note: string}|null
	 */
	public static function process_customer_cancellation_order( array $booking ): ?array {
		$order_id = absint( $booking['wc_order_id'] ?? 0 );
		if ( $order_id <= 0 || ! self::is_woocommerce_active() ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$order_status  = $order->get_status();
		$refund_status = 'none';
		$note          = '';

		// Prevent order status hooks from re-running seat release since booking is already cancelled.
		$order->update_meta_data( '_tb_bookings_released', 'yes' );

		if ( in_array( $order_status, array( 'pending', 'on-hold', 'checkout-draft' ), true ) ) {
			$note = sprintf(
				/* translators: %s: booking reference */
				__( 'Customer cancelled tour booking %s prior to payment capture.', 'tour-booking' ),
				$booking['booking_ref']
			);
			$order->save();
			$order->update_status( 'cancelled', $note );
			$refund_status = 'order_cancelled';
		} elseif ( in_array( $order_status, array( 'processing', 'completed' ), true ) ) {
			$remaining = (float) $order->get_remaining_refund_amount();
			if ( $remaining > 0 && function_exists( 'wc_create_refund' ) ) {
				$refund = wc_create_refund(
					array(
						'amount'         => $remaining,
						'reason'         => sprintf(
							/* translators: %s: booking reference */
							__( 'Customer cancelled tour booking %s', 'tour-booking' ),
							$booking['booking_ref']
						),
						'order_id'       => $order_id,
						'refund_payment' => true,
						'restock_items'  => false,
					)
				);

				if ( is_wp_error( $refund ) ) {
					$refund_status = 'manual_refund_required';
					$note          = sprintf(
						/* translators: 1: booking reference, 2: gateway error, 3: formatted amount */
						__( 'Customer cancelled tour booking %1$s. Automatic gateway refund unavailable (%2$s); refund status: manual_refund_required (%3$s).', 'tour-booking' ),
						$booking['booking_ref'],
						$refund->get_error_message(),
						html_entity_decode( wp_strip_all_tags( wc_price( $remaining ) ), ENT_QUOTES, 'UTF-8' )
					);
					$order->update_meta_data( '_tb_refund_status', $refund_status );
					$order->add_order_note( $note );
					$order->save();
				} else {
					$refund_status = 'refunded';
					$note          = sprintf(
						/* translators: 1: booking reference, 2: refund ID */
						__( 'Customer cancelled tour booking %1$s. Automatic WooCommerce refund #%2$d created.', 'tour-booking' ),
						$booking['booking_ref'],
						$refund->get_id()
					);
					$order->update_meta_data( '_tb_refund_status', $refund_status );
					$order->add_order_note( $note );
					$order->save();
				}
			} else {
				$refund_status = 'already_refunded';
				$note          = sprintf(
					/* translators: %s: booking reference */
					__( 'Customer cancelled tour booking %s (no remaining refundable balance).', 'tour-booking' ),
					$booking['booking_ref']
				);
				$order->add_order_note( $note );
				$order->save();
			}
		} else {
			$note = sprintf(
				/* translators: %s: booking reference */
				__( 'Customer cancelled tour booking %s.', 'tour-booking' ),
				$booking['booking_ref']
			);
			$order->add_order_note( $note );
			$order->save();
		}

		return array(
			'order_id'      => $order_id,
			'status'        => $order->get_status(),
			'refund_status' => $refund_status,
			'note'          => $note,
		);
	}

	/**
	 * Handle non-JS "Reserve & Pay via WooCommerce" form submission via admin-post.php.
	 */
	public static function handle_checkout_hold_post(): void {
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

		$result = self::start_checkout_hold( $departure_id, $seats, $customer_data, get_current_user_id() );
		if ( ! is_wp_error( $result ) && ! empty( $result['checkout_url'] ) ) {
			wp_safe_redirect( $result['checkout_url'] );
			exit;
		}

		$err_msg = is_wp_error( $result ) ? $result->get_error_message() : __( 'Could not initiate WooCommerce checkout.', 'tour-booking' );
		TB_Frontend::redirect_with_flash_error( $tour_id, $err_msg );
	}

	/**
	 * Reject unauthenticated callers hitting customer cancellation admin-post.php action with HTTP 401.
	 */
	public static function handle_nopriv_unauthorized(): void {
		wp_die(
			esc_html__( 'Authentication is required for this action.', 'tour-booking' ),
			esc_html__( 'Unauthorized', 'tour-booking' ),
			array( 'response' => 401 )
		);
	}

	/**
	 * Handle customer self-cancellation form POST from My Account via admin-post.php.
	 */
	public static function handle_customer_cancel_post(): void {
		if ( ! is_user_logged_in() ) {
			self::handle_nopriv_unauthorized();
		}

		$booking_id = isset( $_POST['booking_id'] ) ? absint( wp_unslash( $_POST['booking_id'] ) ) : 0;
		$nonce      = isset( $_POST['tb_cancel_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['tb_cancel_nonce'] ) ) : '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'tb_customer_cancel_booking_' . $booking_id ) ) {
			wp_die(
				esc_html__( 'Security verification failed.', 'tour-booking' ),
				esc_html__( 'Forbidden', 'tour-booking' ),
				array( 'response' => 403 )
			);
		}

		$user_id = get_current_user_id();
		$result  = TB_Booking_Service::customer_cancel_booking( $booking_id, $user_id );

		if ( is_wp_error( $result ) ) {
			$err_data = $result->get_error_data();
			$status   = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 400;
			if ( 403 === $status ) {
				wp_die(
					esc_html( $result->get_error_message() ),
					esc_html__( 'Forbidden', 'tour-booking' ),
					array( 'response' => 403 )
				);
			}
			self::redirect_my_account_with_notice( $user_id, 'error', $result->get_error_message() );
		}

		self::process_customer_cancellation_order( $result );
		self::redirect_my_account_with_notice(
			$user_id,
			'success',
			sprintf(
				/* translators: %s: booking reference */
				__( 'Booking %s has been cancelled and your seats were released.', 'tour-booking' ),
				$result['booking_ref']
			)
		);
	}

	/**
	 * Store a user-scoped one-time flash notice and redirect back to My Account Tour Bookings.
	 */
	private static function redirect_my_account_with_notice( int $user_id, string $type, string $message ): void {
		try {
			$token = bin2hex( random_bytes( 12 ) );
		} catch ( Exception $e ) {
			$token = substr( wp_hash( wp_rand() . microtime() ), 0, 24 );
		}

		set_transient(
			'tb_my_notice_' . $user_id . '_' . $token,
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);

		$base_url = function_exists( 'wc_get_account_endpoint_url' )
			? wc_get_account_endpoint_url( self::MY_ACCOUNT_ENDPOINT )
			: home_url( '/my-account/' . self::MY_ACCOUNT_ENDPOINT . '/' );

		wp_safe_redirect( add_query_arg( 'tb_my_notice', $token, $base_url ) );
		exit;
	}

	/**
	 * Read and delete one-time My Account flash notice transient.
	 */
	private static function consume_my_account_notice( int $user_id ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['tb_my_notice'] ) || $user_id <= 0 ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = preg_replace( '/[^a-f0-9]/i', '', (string) wp_unslash( $_GET['tb_my_notice'] ) );
		if ( '' === $token ) {
			return null;
		}
		$key  = 'tb_my_notice_' . $user_id . '_' . $token;
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return null;
		}
		delete_transient( $key );
		return $data;
	}

	/**
	 * Render the My Account -> Tour Bookings tab (`/my-account/tour-bookings/`).
	 */
	public static function render_my_account_bookings(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		TB_Frontend::ensure_assets_enqueued();

		$user_id  = get_current_user_id();
		$bookings = TB_Booking_Service::get_bookings_for_user( $user_id );
		$notice   = self::consume_my_account_notice( $user_id );
		$now_utc  = gmdate( 'Y-m-d H:i:s' );

		$upcoming = array();
		$past     = array();
		foreach ( $bookings as $booking ) {
			$dep_date = (string) ( $booking['departure_date'] ?? '' );
			if ( '' !== $dep_date && $dep_date > $now_utc ) {
				$upcoming[] = $booking;
			} else {
				$past[] = $booking;
			}
		}

		// Sort upcoming soonest-first.
		usort(
			$upcoming,
			static fn( array $a, array $b ): int => strcmp( (string) ( $a['departure_date'] ?? '' ), (string) ( $b['departure_date'] ?? '' ) )
		);

		TB_Templates::output(
			'myaccount/tour-bookings.php',
			array(
				'window_hours'  => TB_Booking_Service::get_cancellation_window_hours(),
				'notice'        => $notice,
				'upcoming_html' => self::render_my_bookings_table_html( $upcoming, true ),
				'past_html'     => self::render_my_bookings_table_html( $past, false ),
			),
			true
		);
	}

	/**
	 * Render a bookings table for My Account (shared between upcoming and past lists).
	 *
	 * @param array[] $rows        Formatted booking arrays.
	 * @param bool    $is_upcoming Whether these are upcoming departures.
	 */
	private static function render_my_bookings_table_html( array $rows, bool $is_upcoming ): string {
		$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '';
		$view_rows    = array();

		foreach ( $rows as $booking ) {
			$order_id    = (int) ( $booking['wc_order_id'] ?? 0 );
			$order       = ( $order_id > 0 && self::is_woocommerce_active() ) ? wc_get_order( $order_id ) : false;
			$is_pending  = ( 'pending_payment' === $booking['status'] );
			$hold_expiry = (string) ( $booking['hold_expires_at'] ?? '' );

			$hold_label = '';
			if ( $is_pending && '' !== $hold_expiry ) {
				$remaining_sec = max( 0, (int) strtotime( $hold_expiry . ' UTC' ) - time() );
				$mins          = (int) floor( $remaining_sec / 60 );
				$secs          = $remaining_sec % 60;
				$hold_label    = $remaining_sec > 0
					? sprintf( __( 'Hold: %1$dm %2$02ds left', 'tour-booking' ), $mins, $secs )
					: __( 'Hold expired', 'tour-booking' );
			}

			$view_rows[] = array_merge(
				$booking,
				array(
					'tour_url'             => (string) get_permalink( (int) $booking['tour_id'] ),
					'can_cancel'           => ( true === TB_Booking_Service::can_customer_cancel( $booking ) ),
					'is_holding'           => in_array( $booking['status'], TB_Booking_Service::HOLDING_STATUSES, true ),
					'is_pending'           => $is_pending,
					'hold_expiry'          => $hold_expiry,
					'hold_countdown_label' => $hold_label,
					'order_view_url'       => ( $order instanceof WC_Order ) ? $order->get_view_order_url() : '',
					'order_number'         => ( $order instanceof WC_Order ) ? $order->get_order_number() : '',
					'order_status_label'   => ( $order instanceof WC_Order ) ? wc_get_order_status_name( $order->get_status() ) : '',
				)
			);
		}

		return TB_Templates::render(
			'myaccount/bookings-table.php',
			array(
				'rows'         => $view_rows,
				'is_upcoming'  => $is_upcoming,
				'checkout_url' => $checkout_url,
			),
			true
		);
	}
}
