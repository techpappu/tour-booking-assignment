<?php
/**
 * Admin metabox template: Tour departures schedule.
 *
 * @var array $departures
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p class="description">
	<?php esc_html_e( 'Departures, prices, and capacities are stored relationally in the custom departures table (never in post meta). Times are in UTC.', 'tour-booking' ); ?>
</p>
<table class="widefat striped">
	<thead>
		<tr>
			<th><?php esc_html_e( 'ID', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Departure Date (UTC)', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Price ($ USD)', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Booked', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Remaining', 'tour-booking' ); ?></th>
			<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php if ( empty( $departures ) ) : ?>
			<tr>
				<td colspan="7"><?php esc_html_e( 'No departures configured yet.', 'tour-booking' ); ?></td>
			</tr>
		<?php else : ?>
			<?php foreach ( $departures as $dep ) : ?>
				<?php
				$dep_id      = (int) $dep['id'];
				$price_usd   = number_format( ( (int) $dep['price_cents'] ) / 100, 2, '.', '' );
				$name_prefix = 'tb_departures[' . $dep_id . ']';
				?>
				<tr>
					<td><?php echo esc_html( (string) $dep_id ); ?></td>
					<td>
						<input type="text" name="<?php echo esc_attr( $name_prefix . '[departure_date]' ); ?>" value="<?php echo esc_attr( $dep['departure_date'] ); ?>" class="regular-text" placeholder="YYYY-MM-DD HH:MM:SS" />
					</td>
					<td>
						<input type="number" step="0.01" min="0" name="<?php echo esc_attr( $name_prefix . '[price_usd]' ); ?>" value="<?php echo esc_attr( $price_usd ); ?>" class="small-text" />
					</td>
					<td>
						<input type="number" min="<?php echo esc_attr( (string) max( 1, (int) $dep['booked_seats'] ) ); ?>" name="<?php echo esc_attr( $name_prefix . '[capacity]' ); ?>" value="<?php echo esc_attr( (string) $dep['capacity'] ); ?>" class="small-text" />
					</td>
					<td><?php echo esc_html( (string) $dep['booked_seats'] ); ?></td>
					<td><?php echo esc_html( (string) $dep['remaining_seats'] ); ?></td>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[status]' ); ?>">
							<option value="active" <?php selected( $dep['status'], 'active' ); ?>><?php esc_html_e( 'Active', 'tour-booking' ); ?></option>
							<option value="inactive" <?php selected( $dep['status'], 'inactive' ); ?>><?php esc_html_e( 'Inactive', 'tour-booking' ); ?></option>
							<option value="cancelled" <?php selected( $dep['status'], 'cancelled' ); ?>><?php esc_html_e( 'Cancelled', 'tour-booking' ); ?></option>
						</select>
					</td>
				</tr>
			<?php endforeach; ?>
		<?php endif; ?>
	</tbody>
</table>

<h4 style="margin-top:16px;"><?php esc_html_e( 'Add New Departure', 'tour-booking' ); ?></h4>
<table class="form-table" role="presentation">
	<tbody>
		<tr>
			<th scope="row"><label for="tb_new_dep_date"><?php esc_html_e( 'Departure Date (UTC)', 'tour-booking' ); ?></label></th>
			<td><input type="text" id="tb_new_dep_date" name="tb_new_departure[departure_date]" value="" placeholder="2026-08-15 09:00:00" class="regular-text" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="tb_new_dep_price"><?php esc_html_e( 'Price ($ USD)', 'tour-booking' ); ?></label></th>
			<td><input type="number" step="0.01" min="0" id="tb_new_dep_price" name="tb_new_departure[price_usd]" value="" placeholder="199.00" class="small-text" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="tb_new_dep_cap"><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></label></th>
			<td><input type="number" min="1" id="tb_new_dep_cap" name="tb_new_departure[capacity]" value="" placeholder="12" class="small-text" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="tb_new_dep_status"><?php esc_html_e( 'Status', 'tour-booking' ); ?></label></th>
			<td>
				<select id="tb_new_dep_status" name="tb_new_departure[status]">
					<option value="active"><?php esc_html_e( 'Active', 'tour-booking' ); ?></option>
					<option value="inactive"><?php esc_html_e( 'Inactive', 'tour-booking' ); ?></option>
				</select>
			</td>
		</tr>
	</tbody>
</table>
