<?php
/**
 * Frontend partial template: Tour archive card metadata.
 *
 * @var int      $tour_id
 * @var array    $meta
 * @var array    $destinations
 * @var int|null $min_price
 * @var string   $permalink
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="tb-archive-meta">
	<?php if ( ! empty( $destinations ) ) : ?>
		<span class="tb-badge"><?php echo esc_html( $destinations[0]['name'] ); ?></span>
	<?php endif; ?>
	<span class="tb-badge">
		<?php echo esc_html( sprintf( _n( '%d day', '%d days', $meta['duration_days'], 'tour-booking' ), $meta['duration_days'] ) ); ?>
	</span>
	<?php if ( null !== $min_price ) : ?>
		<span class="tb-badge tb-badge-price">
			<?php echo esc_html( sprintf( __( 'From %s', 'tour-booking' ), TB_Booking_Service::format_price_cents( $min_price ) ) ); ?>
		</span>
	<?php endif; ?>
	<a class="tb-btn tb-btn-small" href="<?php echo esc_url( $permalink ); ?>"><?php esc_html_e( 'View Dates & Book', 'tour-booking' ); ?></a>
</div>
