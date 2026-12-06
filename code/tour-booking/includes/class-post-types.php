<?php
/**
 * Custom post types, taxonomies, and editorial post meta registration.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Post_Types {

	const POST_TYPE         = 'tour';
	const TAXONOMY_DEST     = 'tour_destination';
	const META_DURATION     = '_tb_duration_days';
	const META_MEETING      = '_tb_meeting_point';
	const META_HIGHLIGHTS   = '_tb_highlights';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register CPT, taxonomy, and editorial post meta.
	 */
	public static function register(): void {
		self::register_post_type();
		self::register_taxonomy();
		self::register_meta();
	}

	/**
	 * Register `tour` custom post type.
	 */
	private static function register_post_type(): void {
		$labels = array(
			'name'                  => __( 'Tours', 'tour-booking' ),
			'singular_name'         => __( 'Tour', 'tour-booking' ),
			'menu_name'             => __( 'Tours', 'tour-booking' ),
			'add_new'               => __( 'Add New Tour', 'tour-booking' ),
			'add_new_item'          => __( 'Add New Tour', 'tour-booking' ),
			'edit_item'             => __( 'Edit Tour', 'tour-booking' ),
			'new_item'              => __( 'New Tour', 'tour-booking' ),
			'view_item'             => __( 'View Tour', 'tour-booking' ),
			'view_items'            => __( 'View Tours', 'tour-booking' ),
			'search_items'          => __( 'Search Tours', 'tour-booking' ),
			'not_found'             => __( 'No tours found.', 'tour-booking' ),
			'not_found_in_trash'    => __( 'No tours found in Trash.', 'tour-booking' ),
			'all_items'             => __( 'All Tours', 'tour-booking' ),
			'archives'              => __( 'Tour Archives', 'tour-booking' ),
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => $labels,
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'query_var'          => true,
				'rewrite'            => array(
					'slug'       => 'tours',
					'with_front' => false,
				),
				'capability_type'    => 'post',
				'has_archive'        => true,
				'hierarchical'       => false,
				'menu_position'      => 25,
				'menu_icon'          => 'dashicons-location-alt',
				'show_in_rest'       => true,
				'supports'           => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
			)
		);
	}

	/**
	 * Register hierarchical `tour_destination` taxonomy.
	 */
	private static function register_taxonomy(): void {
		$labels = array(
			'name'              => __( 'Destinations', 'tour-booking' ),
			'singular_name'     => __( 'Destination', 'tour-booking' ),
			'search_items'      => __( 'Search Destinations', 'tour-booking' ),
			'all_items'         => __( 'All Destinations', 'tour-booking' ),
			'parent_item'       => __( 'Parent Destination', 'tour-booking' ),
			'parent_item_colon' => __( 'Parent Destination:', 'tour-booking' ),
			'edit_item'         => __( 'Edit Destination', 'tour-booking' ),
			'update_item'       => __( 'Update Destination', 'tour-booking' ),
			'add_new_item'      => __( 'Add New Destination', 'tour-booking' ),
			'new_item_name'     => __( 'New Destination Name', 'tour-booking' ),
			'menu_name'         => __( 'Destinations', 'tour-booking' ),
		);

		register_taxonomy(
			self::TAXONOMY_DEST,
			array( self::POST_TYPE ),
			array(
				'labels'            => $labels,
				'hierarchical'      => true,
				'public'            => true,
				'show_ui'           => true,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array(
					'slug'       => 'destination',
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Register editorial post meta fields for tours.
	 * Prices, capacities, and bookings are intentionally excluded from postmeta.
	 */
	private static function register_meta(): void {
		$auth_callback = static function ( $allowed, $meta_key, $post_id ): bool {
			return current_user_can( 'edit_post', $post_id );
		};

		register_post_meta(
			self::POST_TYPE,
			self::META_DURATION,
			array(
				'type'              => 'integer',
				'description'       => __( 'Tour duration in days.', 'tour-booking' ),
				'single'            => true,
				'default'           => 1,
				'show_in_rest'      => true,
				'sanitize_callback' => 'absint',
				'auth_callback'     => $auth_callback,
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_MEETING,
			array(
				'type'              => 'string',
				'description'       => __( 'Tour meeting point address or landmark.', 'tour-booking' ),
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $auth_callback,
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_HIGHLIGHTS,
			array(
				'type'              => 'string',
				'description'       => __( 'Newline-delimited editorial tour highlights.', 'tour-booking' ),
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_textarea_field',
				'auth_callback'     => $auth_callback,
			)
		);
	}

	/**
	 * Get normalized editorial meta for a tour.
	 */
	public static function get_editorial_meta( int $tour_id ): array {
		$duration = absint( get_post_meta( $tour_id, self::META_DURATION, true ) );
		if ( $duration < 1 ) {
			$duration = 1;
		}
		$meeting_point  = (string) get_post_meta( $tour_id, self::META_MEETING, true );
		$raw_highlights = get_post_meta( $tour_id, self::META_HIGHLIGHTS, true );

		$highlights = array();
		if ( is_array( $raw_highlights ) ) {
			foreach ( $raw_highlights as $line ) {
				$clean = trim( (string) $line );
				if ( '' !== $clean ) {
					$highlights[] = $clean;
				}
			}
		} elseif ( is_string( $raw_highlights ) && '' !== trim( $raw_highlights ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', $raw_highlights );
			if ( is_array( $lines ) ) {
				foreach ( $lines as $line ) {
					$clean = trim( $line );
					if ( '' !== $clean ) {
						$highlights[] = $clean;
					}
				}
			}
		}

		return array(
			'duration_days'  => $duration,
			'meeting_point'  => $meeting_point,
			'highlights'     => $highlights,
			'highlights_raw' => is_string( $raw_highlights ) ? $raw_highlights : implode( "\n", $highlights ),
		);
	}

	/**
	 * Get destinations attached to a tour.
	 */
	public static function get_destinations( int $tour_id ): array {
		$terms = get_the_terms( $tour_id, self::TAXONOMY_DEST );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return array();
		}

		$result = array();
		foreach ( $terms as $term ) {
			$link     = get_term_link( $term );
			$result[] = array(
				'id'   => (int) $term->term_id,
				'name' => $term->name,
				'slug' => $term->slug,
				'url'  => is_wp_error( $link ) ? '' : $link,
			);
		}
		return $result;
	}
}

