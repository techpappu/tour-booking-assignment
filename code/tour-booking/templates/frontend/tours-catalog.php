<?php
/**
 * Frontend template: Filterable tour catalog grid.
 *
 * @var array  $destinations
 * @var string $selected_dest
 * @var array  $cards
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="tb-catalog-wrap">
	<?php if ( ! empty( $destinations ) && ! is_wp_error( $destinations ) ) : ?>
		<form method="get" class="tb-catalog-filters">
			<label for="tb-dest-select"><?php esc_html_e( 'Destination:', 'tour-booking' ); ?></label>
			<select id="tb-dest-select" name="tb_dest">
				<option value=""><?php esc_html_e( 'All Destinations', 'tour-booking' ); ?></option>
				<?php foreach ( $destinations as $term ) : ?>
					<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $selected_dest, $term->slug ); ?>>
						<?php echo esc_html( $term->name ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="tb-btn"><?php esc_html_e( 'Filter', 'tour-booking' ); ?></button>
		</form>
	<?php endif; ?>

	<?php if ( empty( $cards ) ) : ?>
		<p class="tb-empty-state"><?php esc_html_e( 'No tours match your filter.', 'tour-booking' ); ?></p>
	<?php else : ?>
		<div class="tb-tour-grid">
			<?php foreach ( $cards as $card ) : ?>
				<article class="tb-tour-card">
					<div class="tb-card-body">
						<div class="tb-card-tags">
							<?php foreach ( $card['destinations'] as $dest ) : ?>
								<span class="tb-badge"><?php echo esc_html( $dest['name'] ); ?></span>
							<?php endforeach; ?>
							<span class="tb-badge">
								<?php echo esc_html( sprintf( _n( '%d Day', '%d Days', $card['duration_days'], 'tour-booking' ), $card['duration_days'] ) ); ?>
							</span>
						</div>
						<h3 class="tb-card-title">
							<a href="<?php echo esc_url( $card['permalink'] ); ?>"><?php echo esc_html( $card['title'] ); ?></a>
						</h3>
						<p class="tb-card-excerpt"><?php echo esc_html( $card['excerpt'] ); ?></p>
					</div>
					<div class="tb-card-footer">
						<div class="tb-card-pricing">
							<?php if ( null !== $card['min_price'] ) : ?>
								<span class="tb-price-from"><?php echo esc_html( sprintf( __( 'From %s', 'tour-booking' ), TB_Booking_Service::format_price_cents( $card['min_price'] ) ) ); ?></span>
							<?php else : ?>
								<span class="tb-price-from"><?php esc_html_e( 'Schedule pending', 'tour-booking' ); ?></span>
							<?php endif; ?>
							<span class="tb-open-deps">
								<?php echo esc_html( sprintf( _n( '%d open departure', '%d open departures', $card['open_count'], 'tour-booking' ), $card['open_count'] ) ); ?>
							</span>
						</div>
						<a class="tb-btn tb-btn-primary" href="<?php echo esc_url( $card['permalink'] ); ?>"><?php esc_html_e( 'Book Tour', 'tour-booking' ); ?></a>
					</div>
				</article>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
