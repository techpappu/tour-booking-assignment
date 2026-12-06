<?php
/**
 * Isolated PHP template loader separating presentation markup from service/controller logic.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TB_Templates {

	/**
	 * Locate a plugin template file, with optional child/parent theme override for public views.
	 */
	public static function locate( string $template, bool $allow_theme_override = false ): string {
		$relative = ltrim( str_replace( '\\', '/', $template ), '/' );
		if ( false !== strpos( $relative, '..' ) ) {
			return '';
		}

		if ( $allow_theme_override && function_exists( 'locate_template' ) ) {
			$theme_file = locate_template( array( 'tour-booking/' . $relative ) );
			if ( is_string( $theme_file ) && '' !== $theme_file && file_exists( $theme_file ) ) {
				return $theme_file;
			}
		}

		$plugin_file = TB_PLUGIN_DIR . 'templates/' . $relative;
		return file_exists( $plugin_file ) ? $plugin_file : '';
	}

	/**
	 * Render a template into a string with isolated variable scope.
	 */
	public static function render( string $template, array $args = array(), bool $allow_theme_override = false ): string {
		$file = self::locate( $template, $allow_theme_override );
		if ( '' === $file ) {
			return '';
		}

		$renderer = static function ( string $__tb_template_file, array $__tb_args ): string {
			extract( $__tb_args, EXTR_SKIP );
			ob_start();
			include $__tb_template_file;
			return (string) ob_get_clean();
		};

		return $renderer( $file, $args );
	}

	/**
	 * Output a rendered template directly.
	 */
	public static function output( string $template, array $args = array(), bool $allow_theme_override = false ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::render( $template, $args, $allow_theme_override );
	}
}
