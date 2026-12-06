<?php
/**
 * Admin metabox template: Tour editorial details.
 *
 * @var array $meta
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wp_nonce_field( 'tb_save_tour_meta', 'tb_tour_meta_nonce' );
?>
<table class="form-table" role="presentation">
	<tbody>
		<tr>
			<th scope="row">
				<label for="tb_duration_days"><?php esc_html_e( 'Duration (Days)', 'tour-booking' ); ?></label>
			</th>
			<td>
				<input type="number" id="tb_duration_days" name="tb_duration_days" min="1" max="90" value="<?php echo esc_attr( (string) $meta['duration_days'] ); ?>" class="small-text" />
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="tb_meeting_point"><?php esc_html_e( 'Meeting Point', 'tour-booking' ); ?></label>
			</th>
			<td>
				<input type="text" id="tb_meeting_point" name="tb_meeting_point" value="<?php echo esc_attr( $meta['meeting_point'] ); ?>" class="large-text" />
			</td>
		</tr>
		<tr>
			<th scope="row">
				<label for="tb_highlights"><?php esc_html_e( 'Highlights (one per line)', 'tour-booking' ); ?></label>
			</th>
			<td>
				<textarea id="tb_highlights" name="tb_highlights" rows="4" class="large-text"><?php echo esc_textarea( $meta['highlights_raw'] ); ?></textarea>
			</td>
		</tr>
	</tbody>
</table>
