<?php
/**
 * Admin page template: Bookings management table.
 *
 * @var array  $bookings
 * @var int    $total
 * @var string $status_filter
 * @var string $search
 * @var string $notice
 * @var string $csv_url
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Tour Bookings', 'tour-booking' ); ?></h1>
	<a href="<?php echo esc_url( $csv_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export CSV', 'tour-booking' ); ?></a>
	<hr class="wp-header-end" />

	<?php if ( 'updated' === $notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Booking status updated.', 'tour-booking' ); ?></p></div>
	<?php elseif ( 'error' === $notice ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Unable to update booking status.', 'tour-booking' ); ?></p></div>
	<?php endif; ?>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="margin: 12px 0; display:flex; gap:8px; align-items:center;">
		<input type="hidden" name="page" value="tour-bookings" />
		<label for="tb-status-filter"><?php esc_html_e( 'Status:', 'tour-booking' ); ?></label>
		<select id="tb-status-filter" name="status">
			<option value="all" <?php selected( $status_filter, 'all' ); ?>><?php esc_html_e( 'All', 'tour-booking' ); ?></option>
			<option value="confirmed" <?php selected( $status_filter, 'confirmed' ); ?>><?php esc_html_e( 'Confirmed', 'tour-booking' ); ?></option>
			<option value="pending_payment" <?php selected( $status_filter, 'pending_payment' ); ?>><?php esc_html_e( 'Pending Payment', 'tour-booking' ); ?></option>
			<option value="cancelled" <?php selected( $status_filter, 'cancelled' ); ?>><?php esc_html_e( 'Cancelled', 'tour-booking' ); ?></option>
			<option value="refunded" <?php selected( $status_filter, 'refunded' ); ?>><?php esc_html_e( 'Refunded', 'tour-booking' ); ?></option>
			<option value="expired" <?php selected( $status_filter, 'expired' ); ?>><?php esc_html_e( 'Expired', 'tour-booking' ); ?></option>
			<option value="sync_conflict" <?php selected( $status_filter, 'sync_conflict' ); ?>><?php esc_html_e( 'Sync Conflict', 'tour-booking' ); ?></option>
			<option value="refund_required" <?php selected( $status_filter, 'refund_required' ); ?>><?php esc_html_e( 'Refund Required', 'tour-booking' ); ?></option>
		</select>
		<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Ref, name, or email...', 'tour-booking' ); ?>" />
		<button type="submit" class="button"><?php esc_html_e( 'Filter', 'tour-booking' ); ?></button>
	</form>

	<p><?php echo esc_html( sprintf( __( 'Total matching bookings: %d', 'tour-booking' ), $total ) ); ?></p>

	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Ref', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Tour', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Departure (UTC)', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Customer', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Email', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Seats', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Total', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'WC Order', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'tour-booking' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $bookings ) ) : ?>
				<tr>
					<td colspan="10"><?php esc_html_e( 'No bookings found.', 'tour-booking' ); ?></td>
				</tr>
			<?php else : ?>
				<?php foreach ( $bookings as $booking ) : ?>
					<?php
					$bid         = (int) $booking['id'];
					$wc_order_id = (int) ( $booking['wc_order_id'] ?? 0 );
					$wc_order    = ( $wc_order_id > 0 && function_exists( 'wc_get_order' ) ) ? wc_get_order( $wc_order_id ) : false;
					?>
					<tr>
						<td><strong><?php echo esc_html( $booking['booking_ref'] ); ?></strong></td>
						<td><?php echo esc_html( $booking['tour_title'] ); ?></td>
						<td><?php echo esc_html( (string) ( $booking['departure_date'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( $booking['customer_name'] ); ?></td>
						<td><?php echo esc_html( $booking['customer_email'] ); ?></td>
						<td><?php echo esc_html( (string) $booking['seats'] ); ?></td>
						<td><?php echo esc_html( $booking['total_formatted'] ); ?></td>
						<td>
							<code><?php echo esc_html( $booking['status'] ); ?></code>
							<?php if ( ! empty( $booking['sync_status'] ) && 'local' !== $booking['sync_status'] ) : ?>
								<br /><small><?php echo esc_html( 'sync: ' . $booking['sync_status'] ); ?></small>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $wc_order instanceof WC_Order ) : ?>
								<a href="<?php echo esc_url( $wc_order->get_edit_order_url() ); ?>">#<?php echo esc_html( $wc_order->get_order_number() ); ?></a>
								(<?php echo esc_html( $wc_order->get_status() ); ?>)
							<?php elseif ( $wc_order_id > 0 ) : ?>
								#<?php echo esc_html( (string) $wc_order_id ); ?>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<input type="hidden" name="action" value="tb_admin_booking_action" />
								<input type="hidden" name="booking_id" value="<?php echo esc_attr( (string) $bid ); ?>" />
								<?php wp_nonce_field( 'tb_admin_booking_action_' . $bid, 'tb_nonce' ); ?>
								<?php if ( 'cancelled' !== $booking['status'] ) : ?>
									<button type="submit" name="booking_action" value="cancel" class="button button-small"><?php esc_html_e( 'Cancel', 'tour-booking' ); ?></button>
								<?php endif; ?>
								<?php if ( 'confirmed' !== $booking['status'] ) : ?>
									<button type="submit" name="booking_action" value="confirm" class="button button-small button-primary"><?php esc_html_e( 'Confirm', 'tour-booking' ); ?></button>
								<?php endif; ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</div>
