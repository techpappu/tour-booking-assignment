<?php
/**
 * Frontend template: Filterable tour catalog grid (shortcode and Gutenberg block SSR).
 *
 * @var array  $opts
 * @var string $layout
 * @var int    $columns
 * @var int    $per_page
 * @var bool   $show_filters
 * @var string $instance_id
 * @var string $reset_url
 * @var array  $destinations
 * @var string $selected_dest_slug
 * @var string $destination
 * @var string $date_from
 * @var string $date_to
 * @var string $min_price
 * @var string $max_price
 * @var string $search
 * @var string $sort
 * @var array  $sort_labels
 * @var string $validation_error
 * @var array  $tours
 * @var int    $total
 * @var int    $total_pages
 * @var int    $page
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( '' !== $opts['wrapper_attributes'] ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo '<div ' . $opts['wrapper_attributes'] . '>';
}
?>
<div
	class="tb-catalog-wrap <?php echo esc_attr( 'tb-layout-' . $layout ); ?>"
	data-tb-catalog="1"
	data-per-page="<?php echo esc_attr( (string) $per_page ); ?>"
	data-layout="<?php echo esc_attr( $layout ); ?>"
	data-columns="<?php echo esc_attr( (string) $columns ); ?>"
	data-default-destination="<?php echo esc_attr( (string) $opts['destination'] ); ?>"
	data-default-date-from="<?php echo esc_attr( (string) $opts['date_from'] ); ?>"
	data-default-date-to="<?php echo esc_attr( (string) $opts['date_to'] ); ?>"
	data-default-min-price="<?php echo esc_attr( (string) $opts['min_price'] ); ?>"
	data-default-max-price="<?php echo esc_attr( (string) $opts['max_price'] ); ?>"
	data-default-sort="<?php echo esc_attr( (string) $opts['sort'] ); ?>"
	data-ajax-enabled="<?php echo $show_filters ? '1' : '0'; ?>"
>
	<?php if ( $show_filters ) : ?>
		<form method="get" action="<?php echo esc_url( $reset_url ); ?>" class="tb-catalog-filters" aria-label="<?php esc_attr_e( 'Filter Tours', 'tour-booking' ); ?>">
			<div class="tb-filter-field">
				<label for="<?php echo esc_attr( $instance_id . '-dest' ); ?>"><?php esc_html_e( 'Destination', 'tour-booking' ); ?></label>
				<select id="<?php echo esc_attr( $instance_id . '-dest' ); ?>" name="tb_dest">
					<option value=""><?php esc_html_e( 'All Destinations', 'tour-booking' ); ?></option>
					<?php foreach ( $destinations as $term ) : ?>
						<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $selected_dest_slug, $term->slug ); ?>>
							<?php echo esc_html( $term->name ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="tb-filter-field">
				<label for="<?php echo esc_attr( $instance_id . '-date-from' ); ?>"><?php esc_html_e( 'Date From', 'tour-booking' ); ?></label>
				<input
					type="date"
					id="<?php echo esc_attr( $instance_id . '-date-from' ); ?>"
					name="tb_date_from"
					value="<?php echo esc_attr( $date_from ); ?>"
				/>
			</div>

			<div class="tb-filter-field">
				<label for="<?php echo esc_attr( $instance_id . '-date-to' ); ?>"><?php esc_html_e( 'Date To', 'tour-booking' ); ?></label>
				<input
					type="date"
					id="<?php echo esc_attr( $instance_id . '-date-to' ); ?>"
					name="tb_date_to"
					value="<?php echo esc_attr( $date_to ); ?>"
				/>
			</div>

			<div class="tb-filter-field tb-filter-price">
				<label for="<?php echo esc_attr( $instance_id . '-min-price' ); ?>"><?php esc_html_e( 'Min Price ($)', 'tour-booking' ); ?></label>
				<input
					type="number"
					id="<?php echo esc_attr( $instance_id . '-min-price' ); ?>"
					name="tb_min_price"
					min="0"
					step="1"
					placeholder="0"
					value="<?php echo esc_attr( $min_price ); ?>"
				/>
			</div>

			<div class="tb-filter-field tb-filter-price">
				<label for="<?php echo esc_attr( $instance_id . '-max-price' ); ?>"><?php esc_html_e( 'Max Price ($)', 'tour-booking' ); ?></label>
				<input
					type="number"
					id="<?php echo esc_attr( $instance_id . '-max-price' ); ?>"
					name="tb_max_price"
					min="0"
					step="1"
					placeholder="2000"
					value="<?php echo esc_attr( $max_price ); ?>"
				/>
			</div>

			<div class="tb-filter-field tb-filter-search">
				<label for="<?php echo esc_attr( $instance_id . '-q' ); ?>"><?php esc_html_e( 'Keyword', 'tour-booking' ); ?></label>
				<input
					type="search"
					id="<?php echo esc_attr( $instance_id . '-q' ); ?>"
					name="tb_q"
					placeholder="<?php esc_attr_e( 'Search tours...', 'tour-booking' ); ?>"
					value="<?php echo esc_attr( $search ); ?>"
				/>
			</div>

			<div class="tb-filter-field">
				<label for="<?php echo esc_attr( $instance_id . '-sort' ); ?>"><?php esc_html_e( 'Sort By', 'tour-booking' ); ?></label>
				<select id="<?php echo esc_attr( $instance_id . '-sort' ); ?>" name="tb_sort">
					<?php foreach ( $sort_labels as $sort_key => $sort_label ) : ?>
						<option value="<?php echo esc_attr( $sort_key ); ?>" <?php selected( $sort, $sort_key ); ?>>
							<?php echo esc_html( $sort_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="tb-filter-actions">
				<button type="submit" class="tb-btn tb-btn-primary"><?php esc_html_e( 'Search Tours', 'tour-booking' ); ?></button>
				<a href="<?php echo esc_url( $reset_url ); ?>" class="tb-btn tb-filter-reset"><?php esc_html_e( 'Reset', 'tour-booking' ); ?></a>
			</div>
		</form>
	<?php endif; ?>

	<div class="tb-search-feedback" aria-live="polite">
		<?php if ( '' !== $validation_error ) : ?>
			<div class="tb-alert tb-alert-error" role="alert"><?php echo esc_html( $validation_error ); ?></div>
		<?php endif; ?>
	</div>

	<div class="tb-results-meta">
		<p class="tb-results-count">
			<?php
			if ( '' === $validation_error ) {
				echo esc_html(
					sprintf(
						/* translators: 1: shown count, 2: total count */
						__( 'Showing %1$d of %2$d bookable tours', 'tour-booking' ),
						count( $tours ),
						$total
					)
				);
			}
			?>
		</p>
	</div>

	<div class="tb-tour-results">
		<?php if ( empty( $tours ) ) : ?>
			<?php if ( '' === $validation_error ) : ?>
				<p class="tb-empty-state"><?php esc_html_e( 'No bookable tours match your filters.', 'tour-booking' ); ?></p>
			<?php endif; ?>
		<?php else : ?>
			<div class="tb-tour-grid <?php echo esc_attr( 'tb-layout-' . $layout . ' tb-cols-' . $columns ); ?>">
				<?php foreach ( $tours as $tour ) : ?>
					<?php
					$dest_list  = is_array( $tour['destinations'] ?? null ) ? $tour['destinations'] : array();
					$duration   = (int) ( $tour['duration_days'] ?? 1 );
					$open_count = (int) ( $tour['open_departures_count'] ?? count( $tour['departures'] ?? array() ) );
					$min_fmt    = $tour['min_price_formatted'] ?? null;
					$next_date  = (string) ( $tour['next_departure_date'] ?? '' );
					?>
					<article class="tb-tour-card">
						<div class="tb-card-body">
							<div class="tb-card-tags">
								<?php foreach ( $dest_list as $dest ) : ?>
									<span class="tb-badge"><?php echo esc_html( $dest['name'] ); ?></span>
								<?php endforeach; ?>
								<span class="tb-badge">
									<?php echo esc_html( sprintf( _n( '%d Day', '%d Days', $duration, 'tour-booking' ), $duration ) ); ?>
								</span>
							</div>
							<h3 class="tb-card-title">
								<a href="<?php echo esc_url( $tour['permalink'] ); ?>"><?php echo esc_html( $tour['title'] ); ?></a>
							</h3>
							<p class="tb-card-excerpt"><?php echo esc_html( $tour['excerpt'] ); ?></p>
						</div>
						<div class="tb-card-footer">
							<div class="tb-card-pricing">
								<?php if ( null !== $min_fmt ) : ?>
									<span class="tb-price-from"><?php echo esc_html( sprintf( __( 'From %s', 'tour-booking' ), $min_fmt ) ); ?></span>
								<?php else : ?>
									<span class="tb-price-from"><?php esc_html_e( 'Schedule pending', 'tour-booking' ); ?></span>
								<?php endif; ?>
								<span class="tb-open-deps">
									<?php
									$dep_text = sprintf( _n( '%d open departure', '%d open departures', $open_count, 'tour-booking' ), $open_count );
									if ( '' !== $next_date ) {
										$dep_text .= ' · ' . sprintf( __( 'Next: %s', 'tour-booking' ), substr( $next_date, 0, 10 ) );
									}
									echo esc_html( $dep_text );
									?>
								</span>
							</div>
							<a class="tb-btn tb-btn-primary" href="<?php echo esc_url( $tour['permalink'] ); ?>"><?php esc_html_e( 'Book Tour', 'tour-booking' ); ?></a>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>

	<nav class="tb-pagination" aria-label="<?php esc_attr_e( 'Tour results pagination', 'tour-booking' ); ?>">
		<?php if ( $total_pages > 1 ) : ?>
			<?php for ( $p = 1; $p <= $total_pages; $p++ ) : ?>
				<?php
				$page_url = add_query_arg(
					array_filter(
						array(
							'tb_dest'      => $destination,
							'tb_date_from' => $date_from,
							'tb_date_to'   => $date_to,
							'tb_min_price' => $min_price,
							'tb_max_price' => $max_price,
							'tb_q'         => $search,
							'tb_sort'      => $sort,
							'tb_page'      => $p,
						),
						static fn( $val ): bool => '' !== (string) $val
					),
					$reset_url
				);
				?>
				<a
					href="<?php echo esc_url( $page_url ); ?>"
					class="tb-page-link <?php echo ( $p === $page ) ? 'is-active' : ''; ?>"
					data-page="<?php echo esc_attr( (string) $p ); ?>"
					<?php echo ( $p === $page ) ? 'aria-current="page"' : ''; ?>
				>
					<?php echo esc_html( (string) $p ); ?>
				</a>
			<?php endfor; ?>
		<?php endif; ?>
	</nav>
</div>
<?php
if ( '' !== $opts['wrapper_attributes'] ) {
	echo '</div>';
}
