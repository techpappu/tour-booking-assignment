<?php
/**
 * My Account template: Customer Tour Bookings tab (`/my-account/tour-bookings/`).
 *
 * @var int        $window_hours
 * @var array|null $notice
 * @var string     $upcoming_html
 * @var string     $past_html
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="tb-my-bookings" data-cancellation-window-hours="<?php echo esc_attr( (string) $window_hours ); ?>">
	<h2><?php esc_html_e( 'My Tour Bookings', 'tour-booking' ); ?></h2>

	<?php if ( $notice ) : ?>
		<div class="tb-alert <?php echo esc_attr( 'success' === $notice['type'] ? 'tb-alert-success' : 'tb-alert-error' ); ?>" role="status">
			<?php echo esc_html( $notice['message'] ); ?>
		</div>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Upcoming Bookings', 'tour-booking' ); ?></h3>
	<?php
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo $upcoming_html;
	?>

	<h3 style="margin-top:2rem;"><?php esc_html_e( 'Past Bookings', 'tour-booking' ); ?></h3>
	<?php
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo $past_html;
	?>
</div>
