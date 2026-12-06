<?php
/**
 * WordPress Admin UI: Tour metaboxes, Bookings management, Departures overview, and CSV export.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Admin {

	/**
	 * Register admin hooks.
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
		add_action( 'save_post_' . TB_Post_Types::POST_TYPE, array( __CLASS__, 'save_tour_meta' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ) );

		// Admin-post handlers (authenticated + explicit nopriv rejection).
		add_action( 'admin_post_tb_admin_booking_action', array( __CLASS__, 'handle_booking_action' ) );
		add_action( 'admin_post_nopriv_tb_admin_booking_action', array( __CLASS__, 'handle_nopriv_unauthorized' ) );

		add_action( 'admin_post_tb_export_bookings_csv', array( __CLASS__, 'handle_export_csv' ) );
		add_action( 'admin_post_nopriv_tb_export_bookings_csv', array( __CLASS__, 'handle_nopriv_unauthorized' ) );

		add_action( 'admin_post_tb_admin_departure_action', array( __CLASS__, 'handle_departure_action' ) );
		add_action( 'admin_post_nopriv_tb_admin_departure_action', array( __CLASS__, 'handle_nopriv_unauthorized' ) );

		add_action( 'admin_post_tb_admin_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_action( 'admin_post_nopriv_tb_admin_sync_now', array( __CLASS__, 'handle_nopriv_unauthorized' ) );

		add_action( 'admin_notices', array( __CLASS__, 'render_conflict_admin_notice' ) );
	}

	/**
	 * Reject unauthenticated callers hitting admin-post.php admin actions with HTTP 401.
	 */
	public static function handle_nopriv_unauthorized(): void {
		wp_die(
			esc_html__( 'Authentication is required for this action.', 'tour-booking' ),
			esc_html__( 'Unauthorized', 'tour-booking' ),
			array( 'response' => 401 )
		);
	}

	/**
	 * Verify admin capability and login state.
	 */
	private static function require_manage_options(): void {
		if ( ! is_user_logged_in() ) {
			self::handle_nopriv_unauthorized();
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'tour-booking' ),
				esc_html__( 'Forbidden', 'tour-booking' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Register Tour editor metaboxes.
	 */
	public static function register_meta_boxes(): void {
		add_meta_box(
			'tb-tour-details',
			__( 'Tour Details (Editorial)', 'tour-booking' ),
			array( __CLASS__, 'render_details_metabox' ),
			TB_Post_Types::POST_TYPE,
			'normal',
			'high'
		);

		add_meta_box(
			'tb-tour-departures',
			__( 'Tour Departures & Inventory', 'tour-booking' ),
			array( __CLASS__, 'render_departures_metabox' ),
			TB_Post_Types::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Render editorial details metabox.
	 */
	public static function render_details_metabox( WP_Post $post ): void {
		TB_Templates::output(
			'admin/tour-details-metabox.php',
			array(
				'meta' => TB_Post_Types::get_editorial_meta( $post->ID ),
			)
		);
	}

	/**
	 * Render departures metabox for a tour.
	 */
	public static function render_departures_metabox( WP_Post $post ): void {
		TB_Templates::output(
			'admin/tour-departures-metabox.php',
			array(
				'departures' => TB_Booking_Service::get_departures_for_tour( $post->ID, true ),
			)
		);
	}

	/**
	 * Save editorial metadata and departures when a Tour post is saved.
	 */
	public static function save_tour_meta( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['tb_tour_meta_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['tb_tour_meta_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'tb_save_tour_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['tb_duration_days'] ) ) {
			$duration = max( 1, absint( wp_unslash( $_POST['tb_duration_days'] ) ) );
			update_post_meta( $post_id, TB_Post_Types::META_DURATION, $duration );
		}
		if ( isset( $_POST['tb_meeting_point'] ) ) {
			$meeting = sanitize_text_field( wp_unslash( $_POST['tb_meeting_point'] ) );
			update_post_meta( $post_id, TB_Post_Types::META_MEETING, $meeting );
		}
		if ( isset( $_POST['tb_highlights'] ) ) {
			$highlights = sanitize_textarea_field( wp_unslash( $_POST['tb_highlights'] ) );
			update_post_meta( $post_id, TB_Post_Types::META_HIGHLIGHTS, $highlights );
		}

		// Update existing departures scoped to this tour.
		if ( isset( $_POST['tb_departures'] ) && is_array( $_POST['tb_departures'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_deps = wp_unslash( $_POST['tb_departures'] );
			foreach ( $raw_deps as $dep_id => $fields ) {
				$dep_id = absint( $dep_id );
				if ( $dep_id <= 0 || ! is_array( $fields ) ) {
					continue;
				}
				$existing = TB_Booking_Service::get_departure( $dep_id );
				if ( ! $existing || (int) $existing['tour_id'] !== $post_id ) {
					continue;
				}
				$update_payload = array();
				if ( isset( $fields['departure_date'] ) ) {
					$update_payload['departure_date'] = sanitize_text_field( (string) $fields['departure_date'] );
				}
				if ( isset( $fields['price_usd'] ) && '' !== trim( (string) $fields['price_usd'] ) ) {
					$update_payload['price_cents'] = (int) round( floatval( $fields['price_usd'] ) * 100 );
				}
				if ( isset( $fields['capacity'] ) ) {
					$update_payload['capacity'] = absint( $fields['capacity'] );
				}
				if ( isset( $fields['status'] ) ) {
					$update_payload['status'] = sanitize_key( (string) $fields['status'] );
				}
				TB_Booking_Service::update_departure( $dep_id, $update_payload );
			}
		}

		// Create optional new departure.
		if ( isset( $_POST['tb_new_departure'] ) && is_array( $_POST['tb_new_departure'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$new_dep  = wp_unslash( $_POST['tb_new_departure'] );
			$dep_date = trim( sanitize_text_field( (string) ( $new_dep['departure_date'] ?? '' ) ) );
			if ( '' !== $dep_date ) {
				$price_cents = (int) round( floatval( $new_dep['price_usd'] ?? 0 ) * 100 );
				$capacity    = absint( $new_dep['capacity'] ?? 0 );
				$status      = sanitize_key( (string) ( $new_dep['status'] ?? 'active' ) );
				if ( $capacity >= 1 && $price_cents >= 0 ) {
					TB_Booking_Service::create_departure(
						$post_id,
						array(
							'departure_date' => $dep_date,
							'price_cents'    => $price_cents,
							'capacity'       => $capacity,
							'status'         => $status,
						)
					);
				}
			}
		}
	}

	/**
	 * Register Tour Bookings admin menu and Departures submenu.
	 */
	public static function register_menus(): void {
		add_menu_page(
			__( 'Tour Bookings', 'tour-booking' ),
			__( 'Tour Bookings', 'tour-booking' ),
			'manage_options',
			'tour-bookings',
			array( __CLASS__, 'render_bookings_page' ),
			'dashicons-tickets-alt',
			26
		);

		add_submenu_page(
			'tour-bookings',
			__( 'All Bookings', 'tour-booking' ),
			__( 'Bookings', 'tour-booking' ),
			'manage_options',
			'tour-bookings',
			array( __CLASS__, 'render_bookings_page' )
		);

		add_submenu_page(
			'tour-bookings',
			__( 'Departures Overview', 'tour-booking' ),
			__( 'Departures', 'tour-booking' ),
			'manage_options',
			'tour-bookings-departures',
			array( __CLASS__, 'render_departures_page' )
		);

		add_submenu_page(
			'tour-bookings',
			__( 'Supplier Sync', 'tour-booking' ),
			__( 'Supplier Sync', 'tour-booking' ),
			'manage_options',
			'tour-bookings-sync',
			array( __CLASS__, 'render_sync_page' )
		);
	}

	/**
	 * Render admin Bookings list page.
	 */
	public static function render_bookings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'tour-booking' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['tb_msg'] ) ? sanitize_key( wp_unslash( $_GET['tb_msg'] ) ) : '';

		$result   = TB_Booking_Service::get_bookings(
			array(
				'status'   => $status_filter,
				'search'   => $search,
				'page'     => $paged,
				'per_page' => 25,
			)
		);
		$bookings = $result['items'];
		$total    = (int) $result['total'];

		$csv_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'tb_export_bookings_csv',
					'status' => $status_filter,
					's'      => $search,
				),
				admin_url( 'admin-post.php' )
			),
			'tb_export_bookings_csv',
			'tb_nonce'
		);

		TB_Templates::output(
			'admin/bookings-page.php',
			array(
				'bookings'      => $bookings,
				'total'         => $total,
				'status_filter' => $status_filter,
				'search'        => $search,
				'notice'        => $notice,
				'csv_url'       => $csv_url,
			)
		);
	}

	/**
	 * Render admin Departures overview page.
	 */
	public static function render_departures_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'tour-booking' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice     = isset( $_GET['tb_msg'] ) ? sanitize_key( wp_unslash( $_GET['tb_msg'] ) ) : '';
		$departures = TB_Booking_Service::list_departures( array( 'per_page' => 200 ) );
		$tours      = get_posts(
			array(
				'post_type'      => TB_Post_Types::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		TB_Templates::output(
			'admin/departures-page.php',
			array(
				'notice'     => $notice,
				'departures' => $departures,
				'tours'      => $tours,
			)
		);
	}

	/**
	 * Handle admin cancel/confirm booking action via admin-post.php.
	 */
	public static function handle_booking_action(): void {
		self::require_manage_options();

		$booking_id = isset( $_POST['booking_id'] ) ? absint( wp_unslash( $_POST['booking_id'] ) ) : 0;
		check_admin_referer( 'tb_admin_booking_action_' . $booking_id, 'tb_nonce' );

		$action = isset( $_POST['booking_action'] ) ? sanitize_key( wp_unslash( $_POST['booking_action'] ) ) : '';
		$result = null;

		if ( 'cancel' === $action ) {
			$result = TB_Booking_Service::cancel_booking( $booking_id );
		} elseif ( 'confirm' === $action ) {
			$result = TB_Booking_Service::update_status( $booking_id, 'confirmed' );
		}

		$msg = ( $result && ! is_wp_error( $result ) ) ? 'updated' : 'error';
		wp_safe_redirect( add_query_arg( array( 'page' => 'tour-bookings', 'tb_msg' => $msg ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle admin departure create/toggle action via admin-post.php.
	 */
	public static function handle_departure_action(): void {
		self::require_manage_options();
		check_admin_referer( 'tb_admin_departure_action', 'tb_nonce' );

		$op  = isset( $_POST['departure_op'] ) ? sanitize_key( wp_unslash( $_POST['departure_op'] ) ) : '';
		$res = null;

		if ( 'create' === $op ) {
			$tour_id     = isset( $_POST['tour_id'] ) ? absint( wp_unslash( $_POST['tour_id'] ) ) : 0;
			$dep_date    = isset( $_POST['departure_date'] ) ? sanitize_text_field( wp_unslash( $_POST['departure_date'] ) ) : '';
			$price_cents = isset( $_POST['price_usd'] ) ? (int) round( floatval( wp_unslash( $_POST['price_usd'] ) ) * 100 ) : 0;
			$capacity    = isset( $_POST['capacity'] ) ? absint( wp_unslash( $_POST['capacity'] ) ) : 0;
			$res         = TB_Booking_Service::create_departure(
				$tour_id,
				array(
					'departure_date' => $dep_date,
					'price_cents'    => $price_cents,
					'capacity'       => $capacity,
					'status'         => 'active',
				)
			);
		} elseif ( 'toggle_status' === $op ) {
			$dep_id     = isset( $_POST['departure_id'] ) ? absint( wp_unslash( $_POST['departure_id'] ) ) : 0;
			$new_status = isset( $_POST['new_status'] ) ? sanitize_key( wp_unslash( $_POST['new_status'] ) ) : 'inactive';
			$res        = TB_Booking_Service::update_departure( $dep_id, array( 'status' => $new_status ) );
		}

		$msg = ( $res && ! is_wp_error( $res ) ) ? 'saved' : 'error';
		wp_safe_redirect( add_query_arg( array( 'page' => 'tour-bookings-departures', 'tb_msg' => $msg ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Display admin notice when supplier sync conflicts exist.
	 */
	public static function render_conflict_admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'TB_Supplier_Sync' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'tour-bookings-sync' === $current_page ) {
			return;
		}

		$conflicts = TB_Booking_Service::get_bookings(
			array(
				'status'   => 'sync_conflict',
				'per_page' => 1,
			)
		);
		$total     = (int) ( $conflicts['total'] ?? 0 );
		if ( $total <= 0 ) {
			return;
		}
		$sync_url = admin_url( 'admin.php?page=tour-bookings-sync' );
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: conflict count, 2: Supplier Sync admin URL */
						__( '<strong>Tour Booking Supplier Sync:</strong> %1$d booking(s) have unresolved inventory sync conflicts requiring review or refund. <a href="%2$s">Review Supplier Sync</a>', 'tour-booking' ),
						$total,
						esc_url( $sync_url )
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render admin Supplier Sync page (`admin.php?page=tour-bookings-sync`).
	 */
	public static function render_sync_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'tour-booking' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sync_msg = isset( $_GET['tb_sync'] ) ? sanitize_key( wp_unslash( $_GET['tb_sync'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$checked_count = isset( $_GET['checked'] ) ? absint( wp_unslash( $_GET['checked'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reconciled_count = isset( $_GET['reconciled'] ) ? absint( wp_unslash( $_GET['reconciled'] ) ) : 0;

		$health       = class_exists( 'TB_Supplier_Sync' ) ? TB_Supplier_Sync::get_supplier_health() : array( 'configured' => false, 'reachable' => false, 'url' => '' );
		$conflict_res = TB_Booking_Service::get_bookings( array( 'status' => 'sync_conflict', 'per_page' => 50 ) );
		$refund_res   = TB_Booking_Service::get_bookings( array( 'status' => 'refund_required', 'per_page' => 50 ) );
		$conflicts    = array_merge( $conflict_res['items'] ?? array(), $refund_res['items'] ?? array() );
		$logs_res     = class_exists( 'TB_Supplier_Sync' ) ? TB_Supplier_Sync::get_sync_logs( array( 'per_page' => 50 ) ) : array( 'items' => array(), 'total' => 0 );
		$logs         = $logs_res['items'] ?? array();

		TB_Templates::output(
			'admin/supplier-sync-page.php',
			array(
				'sync_msg'         => $sync_msg,
				'checked_count'    => $checked_count,
				'reconciled_count' => $reconciled_count,
				'health'           => $health,
				'conflicts'        => $conflicts,
				'logs'             => $logs,
			)
		);
	}

	/**
	 * Handle manual admin "Sync Now" reconciliation trigger via admin-post.php.
	 */
	public static function handle_sync_now(): void {
		self::require_manage_options();
		check_admin_referer( 'tb_admin_sync_now', 'tb_nonce' );

		$res = class_exists( 'TB_Supplier_Sync' )
			? TB_Supplier_Sync::reconcile_all()
			: new WP_Error( 'sync_unavailable', 'Sync unavailable' );

		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'tour-bookings-sync', 'tb_sync' => 'error' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'tour-bookings-sync',
					'tb_sync'    => 'ok',
					'checked'    => (int) ( $res['checked'] ?? 0 ),
					'reconciled' => (int) ( $res['reconciled'] ?? 0 ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Mitigate CSV formula injection (Excel / Sheets / LibreOffice Calc).
	 */
	public static function sanitize_csv_cell( $value ): string {
		$str = (string) $value;
		if ( '' !== $str && preg_match( '/^[\s]*[=+\-@\t\r]/', $str ) ) {
			return "'" . $str;
		}
		return $str;
	}

	/**
	 * Handle admin CSV export of bookings via admin-post.php.
	 */
	public static function handle_export_csv(): void {
		self::require_manage_options();
		check_admin_referer( 'tb_export_bookings_csv', 'tb_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';

		$result = TB_Booking_Service::get_bookings(
			array(
				'status'   => $status,
				'search'   => $search,
				'page'     => 1,
				'per_page' => 500,
			)
		);

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tour-bookings-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			exit;
		}

		fputcsv(
			$output,
			array(
				'booking_ref',
				'tour_title',
				'departure_date',
				'customer_name',
				'customer_email',
				'customer_phone',
				'seats',
				'unit_price_cents',
				'total_cents',
				'status',
				'created_at',
			)
		);

		foreach ( $result['items'] as $row ) {
			fputcsv(
				$output,
				array(
					self::sanitize_csv_cell( $row['booking_ref'] ),
					self::sanitize_csv_cell( $row['tour_title'] ),
					self::sanitize_csv_cell( $row['departure_date'] ?? '' ),
					self::sanitize_csv_cell( $row['customer_name'] ),
					self::sanitize_csv_cell( $row['customer_email'] ),
					self::sanitize_csv_cell( $row['customer_phone'] ),
					(string) $row['seats'],
					(string) $row['unit_price_cents'],
					(string) $row['total_cents'],
					self::sanitize_csv_cell( $row['status'] ),
					self::sanitize_csv_cell( $row['created_at'] ),
				)
			);
		}

		fclose( $output );
		exit;
	}
}

