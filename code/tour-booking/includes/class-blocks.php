<?php
/**
 * Gutenberg block registration and dynamic server-side rendering.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Blocks {

	/**
	 * Register block hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'enqueue_block_styles' ) );
	}

	/**
	 * Register native dynamic blocks from compiled build directory.
	 */
	public static function register_blocks(): void {
		$block_dir = TB_PLUGIN_DIR . 'build/tours-grid';
		if ( file_exists( $block_dir . '/block.json' ) ) {
			register_block_type( $block_dir );
		}
	}

	/**
	 * Ensure shared frontend styles are available inside the Block Editor canvas and block pages.
	 */
	public static function enqueue_block_styles(): void {
		if ( is_admin() || ( function_exists( 'has_block' ) && is_singular() && has_block( 'tour-booking/tours-grid' ) ) ) {
			if ( ! wp_style_is( 'tb-tour-booking', 'registered' ) ) {
				wp_register_style(
					'tb-tour-booking',
					TB_PLUGIN_URL . 'assets/css/tour-booking.css',
					array(),
					TB_VERSION
				);
			}
			wp_enqueue_style( 'tb-tour-booking' );
		}
	}

	/**
	 * Render callback used by `build/tours-grid/render.php`.
	 *
	 * @param array         $attributes Block attributes.
	 * @param string        $content    Block inner content.
	 * @param WP_Block|null $block      Block instance.
	 * @return string
	 */
	public static function render_tours_grid( array $attributes, string $content = '', $block = null ): string {
		$layout = isset( $attributes['layout'] ) && in_array( $attributes['layout'], array( 'grid', 'list' ), true )
			? (string) $attributes['layout']
			: 'grid';

		$columns = isset( $attributes['columns'] ) ? max( 1, min( 4, absint( $attributes['columns'] ) ) ) : 3;
		if ( $columns < 1 ) {
			$columns = 3;
		}

		$posts_to_show = isset( $attributes['postsToShow'] ) ? max( 1, min( 50, absint( $attributes['postsToShow'] ) ) ) : 6;
		if ( $posts_to_show < 1 ) {
			$posts_to_show = 6;
		}

		$show_filters = isset( $attributes['showFilters'] )
			? filter_var( $attributes['showFilters'], FILTER_VALIDATE_BOOLEAN )
			: false;

		$destination = isset( $attributes['destination'] ) ? sanitize_text_field( (string) $attributes['destination'] ) : '';
		$date_from   = isset( $attributes['dateFrom'] ) ? sanitize_text_field( (string) $attributes['dateFrom'] ) : '';
		$date_to     = isset( $attributes['dateTo'] ) ? sanitize_text_field( (string) $attributes['dateTo'] ) : '';
		$min_price   = ( isset( $attributes['minPrice'] ) && '' !== trim( (string) $attributes['minPrice'] ) )
			? trim( sanitize_text_field( (string) $attributes['minPrice'] ) )
			: '';
		$max_price   = ( isset( $attributes['maxPrice'] ) && '' !== trim( (string) $attributes['maxPrice'] ) )
			? trim( sanitize_text_field( (string) $attributes['maxPrice'] ) )
			: '';
		$sort_by     = isset( $attributes['sortBy'] ) ? sanitize_key( (string) $attributes['sortBy'] ) : TB_Search_Service::DEFAULT_SORT;

		$layout_class = 'tb-layout-' . $layout;
		$extra_class  = 'tb-tours-grid-block ' . $layout_class . ' tb-cols-' . $columns;

		if (
			function_exists( 'get_block_wrapper_attributes' )
			&& class_exists( 'WP_Block_Supports' )
			&& ! empty( WP_Block_Supports::$block_to_render )
		) {
			$wrapper_attributes = get_block_wrapper_attributes( array( 'class' => $extra_class ) );
		} else {
			$wrapper_attributes = 'class="wp-block-tour-booking-tours-grid ' . esc_attr( $extra_class ) . '"';
		}

		return TB_Frontend::render_tour_catalog(
			array(
				'destination'        => $destination,
				'date_from'          => $date_from,
				'date_to'            => $date_to,
				'min_price'          => $min_price,
				'max_price'          => $max_price,
				'sort'               => $sort_by,
				'per_page'           => $posts_to_show,
				'layout'             => $layout,
				'columns'            => $columns,
				'show_filters'       => $show_filters,
				'use_query_params'   => $show_filters,
				'wrapper_attributes' => $wrapper_attributes,
			)
		);
	}
}
