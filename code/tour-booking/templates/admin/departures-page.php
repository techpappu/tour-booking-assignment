<?php
/**
 * Admin page template: Departures overview and creation.
 *
 * @var string $notice
 * @var array  $departures
 * @var array  $tours
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Tour Departures', 'tour-booking' ); ?></h1>

	<?php if ( 'saved' === $notice ) : ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Departure saved.', 'tour-booking' ); ?></p></div>
	<?php elseif ( 'error' === $notice ) : ?>
		<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Could not update departure.', 'tour-booking' ); ?></p></div>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Add Departure', 'tour-booking' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="background:#fff; padding:12px 16px; border:1px solid #ccd0d4; margin-bottom:20px; display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;">
		<input type="hidden" name="action" value="tb_admin_departure_action" />
		<input type="hidden" name="departure_op" value="create" />
		<?php wp_nonce_field( 'tb_admin_departure_action', 'tb_nonce' ); ?>

		<div>
			<label for="tb_dep_tour"><?php esc_html_e( 'Tour', 'tour-booking' ); ?></label><br />
			<select id="tb_dep_tour" name="tour_id" required>
				<?php foreach ( $tours as $t ) : ?>
					<option value="<?php echo esc_attr( (string) $t->ID ); ?>"><?php echo esc_html( $t->post_title ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div>
			<label for="tb_dep_date"><?php esc_html_e( 'Departure Date (UTC)', 'tour-booking' ); ?></label><br />
			<input type="text" id="tb_dep_date" name="departure_date" placeholder="2026-09-01 09:00:00" required />
		</div>
		<div>
			<label for="tb_dep_price"><?php esc_html_e( 'Price ($ USD)', 'tour-booking' ); ?></label><br />
			<input type="number" step="0.01" min="0" id="tb_dep_price" name="price_usd" value="199.00" required />
		</div>
		<div>
			<label for="tb_dep_cap"><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></label><br />
			<input type="number" min="1" id="tb_dep_cap" name="capacity" value="12" required />
		</div>
		<div>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Create Departure', 'tour-booking' ); ?></button>
		</div>
	</form>

	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'ID', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Tour', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Departure Date (UTC)', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Price', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Booked', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Remaining', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Supplier ID / Ver', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Action', 'tour-booking' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $departures ) ) : ?>
				<tr><td colspan="10"><?php esc_html_e( 'No departures found.', 'tour-booking' ); ?></td></tr>
			<?php else : ?>
				<?php foreach ( $departures as $dep ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $dep['id'] ); ?></td>
						<td><?php echo esc_html( $dep['tour_title'] ); ?></td>
						<td><?php echo esc_html( $dep['departure_date'] ); ?></td>
						<td><?php echo esc_html( $dep['price_formatted'] ); ?></td>
						<td><?php echo esc_html( (string) $dep['capacity'] ); ?></td>
						<td><?php echo esc_html( (string) $dep['booked_seats'] ); ?></td>
						<td><?php echo esc_html( (string) $dep['remaining_seats'] ); ?></td>
						<td>
							<?php if ( '' !== (string) ( $dep['supplier_departure_id'] ?? '' ) ) : ?>
								<code><?php echo esc_html( $dep['supplier_departure_id'] ); ?></code>
								(v<?php echo esc_html( (string) ( $dep['supplier_version'] ?? 0 ) ); ?>)
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td><code><?php echo esc_html( $dep['status'] ); ?></code></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<input type="hidden" name="action" value="tb_admin_departure_action" />
								<input type="hidden" name="departure_op" value="toggle_status" />
								<input type="hidden" name="departure_id" value="<?php echo esc_attr( (string) $dep['id'] ); ?>" />
								<?php wp_nonce_field( 'tb_admin_departure_action', 'tb_nonce' ); ?>
								<?php if ( 'active' === $dep['status'] ) : ?>
									<input type="hidden" name="new_status" value="inactive" />
									<button type="submit" class="button button-small"><?php esc_html_e( 'Deactivate', 'tour-booking' ); ?></button>
								<?php else : ?>
									<input type="hidden" name="new_status" value="active" />
									<button type="submit" class="button button-small"><?php esc_html_e( 'Activate', 'tour-booking' ); ?></button>
								<?php endif; ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
</div>
