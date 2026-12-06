<?php
/**
 * Frontend template: Departures table and booking form.
 *
 * @var int        $tour_id
 * @var array      $departures
 * @var array      $available_deps
 * @var array|null $first_available
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="tb-booking-widget" data-tour-id="<?php echo esc_attr( (string) $tour_id ); ?>">
	<h3><?php esc_html_e( 'Upcoming Departures', 'tour-booking' ); ?></h3>
	<?php if ( empty( $departures ) ) : ?>
		<p class="tb-empty-state"><?php esc_html_e( 'There are currently no upcoming departures scheduled for this tour.', 'tour-booking' ); ?></p>
	<?php else : ?>
		<div class="tb-departures-table-wrap">
			<table class="tb-departures-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date (UTC)', 'tour-booking' ); ?></th>
						<th><?php esc_html_e( 'Price / Person', 'tour-booking' ); ?></th>
						<th><?php esc_html_e( 'Availability', 'tour-booking' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $departures as $dep ) : ?>
						<tr data-departure-row="<?php echo esc_attr( (string) $dep['id'] ); ?>">
							<td><?php echo esc_html( $dep['departure_date'] ); ?></td>
							<td><?php echo esc_html( $dep['price_formatted'] ); ?></td>
							<td class="tb-dep-availability">
								<?php if ( $dep['is_sold_out'] ) : ?>
									<span class="tb-status-soldout"><?php esc_html_e( 'Sold Out', 'tour-booking' ); ?></span>
								<?php else : ?>
									<span class="tb-status-open">
										<?php echo esc_html( sprintf( __( '%1$d of %2$d seats left', 'tour-booking' ), $dep['remaining_seats'], $dep['capacity'] ) ); ?>
									</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if ( ! empty( $available_deps ) ) : ?>
			<form class="tb-booking-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tb_public_create_booking" />
				<input type="hidden" name="tour_id" value="<?php echo esc_attr( (string) $tour_id ); ?>" />
				<?php wp_nonce_field( 'tb_public_booking', 'tb_booking_nonce' ); ?>

				<div class="tb-form-grid">
					<div class="tb-field tb-field-full">
						<label for="tb-departure-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Select Departure', 'tour-booking' ); ?></label>
						<select id="tb-departure-<?php echo esc_attr( (string) $tour_id ); ?>" name="departure_id" class="tb-departure-select" required>
							<?php foreach ( $departures as $dep ) : ?>
								<option
									value="<?php echo esc_attr( (string) $dep['id'] ); ?>"
									data-price-cents="<?php echo esc_attr( (string) $dep['price_cents'] ); ?>"
									data-remaining="<?php echo esc_attr( (string) $dep['remaining_seats'] ); ?>"
									data-capacity="<?php echo esc_attr( (string) $dep['capacity'] ); ?>"
									<?php disabled( $dep['is_sold_out'] ); ?>
									<?php selected( $first_available && (int) $first_available['id'] === (int) $dep['id'] ); ?>
								>
									<?php
									$label = $dep['departure_date'] . ' — ' . $dep['price_formatted'];
									if ( $dep['is_sold_out'] ) {
										$label .= ' (' . __( 'Sold Out', 'tour-booking' ) . ')';
									} else {
										$label .= ' (' . sprintf( __( '%d seats left', 'tour-booking' ), $dep['remaining_seats'] ) . ')';
									}
									echo esc_html( $label );
									?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="tb-field">
						<label for="tb-seats-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Seats', 'tour-booking' ); ?></label>
						<input
							type="number"
							id="tb-seats-<?php echo esc_attr( (string) $tour_id ); ?>"
							name="seats"
							class="tb-seats-input"
							min="1"
							max="<?php echo esc_attr( (string) min( 50, (int) ( $first_available['remaining_seats'] ?? 50 ) ) ); ?>"
							value="1"
							required
						/>
					</div>

					<div class="tb-field">
						<label><?php esc_html_e( 'Estimated Total', 'tour-booking' ); ?></label>
						<div class="tb-price-preview" aria-live="polite">
							<?php echo esc_html( $first_available ? $first_available['price_formatted'] : '$0.00' ); ?>
						</div>
					</div>

					<div class="tb-field">
						<label for="tb-name-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Full Name', 'tour-booking' ); ?></label>
						<input type="text" id="tb-name-<?php echo esc_attr( (string) $tour_id ); ?>" name="customer_name" required maxlength="190" />
					</div>

					<div class="tb-field">
						<label for="tb-email-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Email Address', 'tour-booking' ); ?></label>
						<input type="email" id="tb-email-<?php echo esc_attr( (string) $tour_id ); ?>" name="customer_email" required maxlength="190" />
					</div>

					<div class="tb-field">
						<label for="tb-phone-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Phone (Optional)', 'tour-booking' ); ?></label>
						<input type="text" id="tb-phone-<?php echo esc_attr( (string) $tour_id ); ?>" name="customer_phone" maxlength="64" />
					</div>

					<div class="tb-field tb-field-full">
						<label for="tb-notes-<?php echo esc_attr( (string) $tour_id ); ?>"><?php esc_html_e( 'Special Requests / Notes', 'tour-booking' ); ?></label>
						<textarea id="tb-notes-<?php echo esc_attr( (string) $tour_id ); ?>" name="notes" rows="2"></textarea>
					</div>
				</div>

				<div class="tb-form-actions">
					<button type="submit" name="tb_checkout_mode" value="direct" class="tb-btn tb-btn-primary tb-submit-btn"><?php esc_html_e( 'Complete Booking', 'tour-booking' ); ?></button>
					<?php if ( ! empty( $woo_enabled ) ) : ?>
						<button type="submit" name="tb_checkout_mode" value="woocommerce" class="tb-btn tb-btn-woo tb-wc-checkout-btn"><?php esc_html_e( 'Reserve & Pay via WooCommerce', 'tour-booking' ); ?></button>
					<?php endif; ?>
				</div>

				<div class="tb-form-feedback" aria-live="polite"></div>
			</form>
		<?php else : ?>
			<p class="tb-empty-state"><?php esc_html_e( 'All upcoming departures for this tour are currently sold out.', 'tour-booking' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
</div>
