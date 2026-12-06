<?php
/**
 * Admin page template: Supplier Inventory Sync status, conflicts, and logs.
 *
 * @var string $sync_msg
 * @var int    $checked_count
 * @var int    $reconciled_count
 * @var array  $health
 * @var array  $conflicts
 * @var array  $logs
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Supplier Inventory Sync', 'tour-booking' ); ?></h1>

	<?php if ( 'ok' === $sync_msg ) : ?>
		<div class="notice notice-success is-dismissible">
			<p><?php echo esc_html( sprintf( __( 'Reconciliation pull completed: checked %1$d departure(s), updated %2$d.', 'tour-booking' ), $checked_count, $reconciled_count ) ); ?></p>
		</div>
	<?php elseif ( 'error' === $sync_msg ) : ?>
		<div class="notice notice-error is-dismissible">
			<p><?php esc_html_e( 'Supplier reconciliation pull failed. Check sync logs below.', 'tour-booking' ); ?></p>
		</div>
	<?php endif; ?>

	<div style="background:#fff; border:1px solid #ccd0d4; padding:16px; margin:16px 0; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
		<div>
			<h2 style="margin-top:0;"><?php esc_html_e( 'Supplier Connection & Health', 'tour-booking' ); ?></h2>
			<p style="margin:4px 0;">
				<strong><?php esc_html_e( 'Endpoint:', 'tour-booking' ); ?></strong>
				<code><?php echo esc_html( $health['url'] ?: __( 'Not configured', 'tour-booking' ) ); ?></code>
			</p>
			<p style="margin:4px 0;">
				<strong><?php esc_html_e( 'Health Status:', 'tour-booking' ); ?></strong>
				<?php if ( ! empty( $health['reachable'] ) ) : ?>
					<span style="color:#007017; font-weight:600;"><?php esc_html_e( 'Connected (HTTP 200)', 'tour-booking' ); ?></span>
					<?php if ( is_array( $health['data'] ?? null ) ) : ?>
						— <?php echo esc_html( sprintf( __( 'Departures: %1$d, Version Sum: %2$d', 'tour-booking' ), (int) ( $health['data']['departures_count'] ?? 0 ), (int) ( $health['data']['version_sum'] ?? 0 ) ) ); ?>
					<?php endif; ?>
				<?php else : ?>
					<span style="color:#b32d2e; font-weight:600;"><?php echo esc_html( $health['error'] ?: __( 'Offline / Unreachable', 'tour-booking' ) ); ?></span>
				<?php endif; ?>
			</p>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tb_admin_sync_now" />
			<?php wp_nonce_field( 'tb_admin_sync_now', 'tb_nonce' ); ?>
			<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Sync Now', 'tour-booking' ); ?></button>
		</form>
	</div>

	<h2><?php esc_html_e( 'Unresolved Sync Conflicts & Refund Required', 'tour-booking' ); ?></h2>
	<table class="wp-list-table widefat fixed striped" style="margin-bottom:24px;">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Booking Ref', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Tour', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Customer', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Seats', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Total', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'WC Order', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Created (UTC)', 'tour-booking' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $conflicts ) ) : ?>
				<tr><td colspan="8"><?php esc_html_e( 'No unresolved sync conflicts.', 'tour-booking' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $conflicts as $cb ) : ?>
					<?php
					$wc_oid = (int) ( $cb['wc_order_id'] ?? 0 );
					$wc_ord = ( $wc_oid > 0 && function_exists( 'wc_get_order' ) ) ? wc_get_order( $wc_oid ) : false;
					?>
					<tr>
						<td><strong><?php echo esc_html( $cb['booking_ref'] ); ?></strong></td>
						<td><?php echo esc_html( $cb['tour_title'] ); ?></td>
						<td><?php echo esc_html( $cb['customer_name'] . ' (' . $cb['customer_email'] . ')' ); ?></td>
						<td><?php echo esc_html( (string) $cb['seats'] ); ?></td>
						<td><?php echo esc_html( $cb['total_formatted'] ); ?></td>
						<td><code><?php echo esc_html( $cb['status'] ); ?></code></td>
						<td>
							<?php if ( $wc_ord instanceof WC_Order ) : ?>
								<a href="<?php echo esc_url( $wc_ord->get_edit_order_url() ); ?>">#<?php echo esc_html( $wc_ord->get_order_number() ); ?></a>
								(<?php echo esc_html( (string) $wc_ord->get_meta( '_tb_refund_status' ) ?: $wc_ord->get_status() ); ?>)
							<?php elseif ( $wc_oid > 0 ) : ?>
								#<?php echo esc_html( (string) $wc_oid ); ?>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $cb['created_at'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<h2><?php esc_html_e( 'Recent Sync Logs', 'tour-booking' ); ?></h2>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th style="width:60px;"><?php esc_html_e( 'ID', 'tour-booking' ); ?></th>
				<th style="width:90px;"><?php esc_html_e( 'Direction', 'tour-booking' ); ?></th>
				<th style="width:130px;"><?php esc_html_e( 'Action', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Supplier Departure', 'tour-booking' ); ?></th>
				<th style="width:80px;"><?php esc_html_e( 'Booking', 'tour-booking' ); ?></th>
				<th style="width:70px;"><?php esc_html_e( 'HTTP', 'tour-booking' ); ?></th>
				<th style="width:110px;"><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Message', 'tour-booking' ); ?></th>
				<th style="width:150px;"><?php esc_html_e( 'Time (UTC)', 'tour-booking' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $logs ) ) : ?>
				<tr><td colspan="9"><?php esc_html_e( 'No sync log entries recorded yet.', 'tour-booking' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $logs as $log ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $log['id'] ); ?></td>
						<td><code><?php echo esc_html( $log['direction'] ); ?></code></td>
						<td><?php echo esc_html( $log['action'] ); ?></td>
						<td><code><?php echo esc_html( $log['supplier_departure_id'] ?: '—' ); ?></code></td>
						<td><?php echo $log['booking_id'] > 0 ? esc_html( '#' . (string) $log['booking_id'] ) : '—'; ?></td>
						<td><?php echo $log['http_status'] > 0 ? esc_html( (string) $log['http_status'] ) : '—'; ?></td>
						<td><code><?php echo esc_html( $log['status'] ); ?></code></td>
						<td><?php echo esc_html( $log['message'] ); ?></td>
						<td><?php echo esc_html( $log['created_at'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</div>
