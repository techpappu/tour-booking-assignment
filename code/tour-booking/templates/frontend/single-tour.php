<?php
/**
 * Frontend template: Single tour editorial facts, highlights, and booking widget.
 *
 * @var array|null $flash
 * @var array      $destinations
 * @var array      $meta
 * @var string     $booking_form_html
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="tb-single-tour-panel" aria-label="<?php esc_attr_e( 'Tour Details and Booking', 'tour-booking' ); ?>">
	<?php if ( $flash ) : ?>
		<div class="tb-alert <?php echo esc_attr( 'success' === $flash['type'] ? 'tb-alert-success' : 'tb-alert-error' ); ?>" role="status">
			<?php if ( 'success' === $flash['type'] ) : ?>
				<strong><?php esc_html_e( 'Booking confirmed!', 'tour-booking' ); ?></strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: booking reference, 2: seats, 3: total price */
						__( 'Reference: %1$s — %2$d seat(s) — Total: %3$s', 'tour-booking' ),
						$flash['booking_ref'],
						(int) $flash['seats'],
						$flash['total_formatted']
					)
				);
				?>
			<?php else : ?>
				<?php echo esc_html( $flash['message'] ); ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="tb-tour-facts">
		<?php if ( ! empty( $destinations ) ) : ?>
			<div class="tb-fact-item">
				<span class="tb-fact-label"><?php esc_html_e( 'Destination', 'tour-booking' ); ?></span>
				<span class="tb-fact-value">
					<?php foreach ( $destinations as $idx => $dest ) : ?>
						<?php if ( $idx > 0 ) : ?>
							<?php echo esc_html( ', ' ); ?>
						<?php endif; ?>
						<a href="<?php echo esc_url( $dest['url'] ); ?>"><?php echo esc_html( $dest['name'] ); ?></a>
					<?php endforeach; ?>
				</span>
			</div>
		<?php endif; ?>
		<div class="tb-fact-item">
			<span class="tb-fact-label"><?php esc_html_e( 'Duration', 'tour-booking' ); ?></span>
			<span class="tb-fact-value">
				<?php echo esc_html( sprintf( _n( '%d Day', '%d Days', $meta['duration_days'], 'tour-booking' ), $meta['duration_days'] ) ); ?>
			</span>
		</div>
		<?php if ( '' !== $meta['meeting_point'] ) : ?>
			<div class="tb-fact-item">
				<span class="tb-fact-label"><?php esc_html_e( 'Meeting Point', 'tour-booking' ); ?></span>
				<span class="tb-fact-value"><?php echo esc_html( $meta['meeting_point'] ); ?></span>
			</div>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $meta['highlights'] ) ) : ?>
		<div class="tb-tour-highlights">
			<h3><?php esc_html_e( 'Tour Highlights', 'tour-booking' ); ?></h3>
			<ul>
				<?php foreach ( $meta['highlights'] as $item ) : ?>
					<li><?php echo esc_html( $item ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<?php
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo $booking_form_html;
	?>
</section>
