<?php
/**
 * My Account partial template: Bookings table (upcoming and past).
 *
 * @var array  $rows
 * @var bool   $is_upcoming
 * @var string $checkout_url
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $rows ) ) :
	?>
	<p class="tb-empty-state">
		<?php
		echo $is_upcoming
			? esc_html__( 'You have no upcoming tour bookings.', 'tour-booking' )
			: esc_html__( 'You have no past tour bookings.', 'tour-booking' );
		?>
	</p>
	<?php
	return;
endif;
?>
<div class="tb-departures-table-wrap">
	<table class="tb-departures-table tb-my-bookings-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Ref', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Tour', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Departure (UTC)', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Seats', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Total', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'WC Order', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'tour-booking' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $booking ) : ?>
				<?php $bid = (int) $booking['id']; ?>
				<tr data-booking-id="<?php echo esc_attr( (string) $bid ); ?>" data-booking-ref="<?php echo esc_attr( $booking['booking_ref'] ); ?>">
					<td><strong><?php echo esc_html( $booking['booking_ref'] ); ?></strong></td>
					<td>
						<?php if ( ! empty( $booking['tour_url'] ) ) : ?>
							<a href="<?php echo esc_url( $booking['tour_url'] ); ?>"><?php echo esc_html( $booking['tour_title'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $booking['tour_title'] ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( (string) ( $booking['departure_date'] ?? '' ) ); ?></td>
					<td><?php echo esc_html( (string) $booking['seats'] ); ?></td>
					<td><?php echo esc_html( $booking['total_formatted'] ); ?></td>
					<td>
						<span class="tb-booking-status tb-status-<?php echo esc_attr( sanitize_html_class( $booking['status'] ) ); ?>">
							<?php echo esc_html( $booking['status'] ); ?>
						</span>
						<?php if ( ! empty( $booking['is_pending'] ) && '' !== (string) ( $booking['hold_expiry'] ?? '' ) ) : ?>
							<div class="tb-hold-countdown" data-hold-expires-at="<?php echo esc_attr( $booking['hold_expiry'] ); ?>">
								<?php echo esc_html( $booking['hold_countdown_label'] ); ?>
							</div>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( ! empty( $booking['order_view_url'] ) ) : ?>
							<a href="<?php echo esc_url( $booking['order_view_url'] ); ?>">
								#<?php echo esc_html( $booking['order_number'] ); ?>
							</a>
							(<?php echo esc_html( $booking['order_status_label'] ); ?>)
						<?php elseif ( (int) ( $booking['wc_order_id'] ?? 0 ) > 0 ) : ?>
							#<?php echo esc_html( (string) $booking['wc_order_id'] ); ?>
						<?php else : ?>
							<span class="tb-muted">—</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( ! empty( $booking['is_pending'] ) && '' !== $checkout_url ) : ?>
							<a class="tb-btn tb-btn-small tb-btn-primary" href="<?php echo esc_url( $checkout_url ); ?>"><?php esc_html_e( 'Pay Now', 'tour-booking' ); ?></a>
						<?php endif; ?>

						<?php if ( ! empty( $booking['can_cancel'] ) ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tb-cancel-booking-form" style="display:inline;">
								<input type="hidden" name="action" value="tb_customer_cancel_booking" />
								<input type="hidden" name="booking_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<?php wp_nonce_field( 'tb_customer_cancel_booking_' . $bid, 'tb_cancel_nonce' ); ?>
								<button type="submit" class="tb-btn tb-btn-small tb-btn-danger"><?php esc_html_e( 'Cancel', 'tour-booking' ); ?></button>
							</form>
						<?php elseif ( $is_upcoming && ! empty( $booking['is_holding'] ) ) : ?>
							<span class="tb-muted"><?php esc_html_e( 'Cancellation closed (<24h)', 'tour-booking' ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
