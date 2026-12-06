<?php
/**
 * Idempotent fixture seeder for Tour Booking plugin.
 *
 * Executed automatically on clean boot via Docker entrypoint.
 *
 * @package TourBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'tb_run_fixture_seed' ) ) {
	/**
	 * Seed destinations, tours, departures, sample booking, and catalog page idempotently.
	 */
	function tb_run_fixture_seed(): void {
		global $wpdb, $wp_rewrite;

		if ( ! class_exists( 'TB_Database' ) || ! class_exists( 'TB_Post_Types' ) || ! class_exists( 'TB_Booking_Service' ) ) {
			return;
		}

		TB_Database::maybe_upgrade();
		TB_Post_Types::register();

		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			if ( $wp_rewrite instanceof WP_Rewrite ) {
				$wp_rewrite->set_permalink_structure( '/%postname%/' );
			} else {
				update_option( 'permalink_structure', '/%postname%/' );
			}
			flush_rewrite_rules( false );
		}

		$counts          = wp_count_posts( TB_Post_Types::POST_TYPE );
		$needs_base_seed = ! ( get_option( 'tb_seeded_v1' ) && isset( $counts->publish ) && (int) $counts->publish >= 14 );

		if ( $needs_base_seed ) {
			$data_file = __DIR__ . '/tours-data.json';
			if ( file_exists( $data_file ) ) {
				$raw  = file_get_contents( $data_file );
				$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
				if ( is_array( $data ) ) {
					$destinations = is_array( $data['destinations'] ?? null ) ? $data['destinations'] : array();
					foreach ( $destinations as $dest ) {
						$slug = sanitize_title( (string) ( $dest['slug'] ?? '' ) );
						$name = sanitize_text_field( (string) ( $dest['name'] ?? '' ) );
						$desc = sanitize_textarea_field( (string) ( $dest['description'] ?? '' ) );
						if ( '' === $slug || '' === $name ) {
							continue;
						}
						if ( ! term_exists( $slug, TB_Post_Types::TAXONOMY_DEST ) ) {
							wp_insert_term(
								$name,
								TB_Post_Types::TAXONOMY_DEST,
								array(
									'slug'        => $slug,
									'description' => $desc,
								)
							);
						}
					}

					$tours_data       = is_array( $data['tours'] ?? null ) ? $data['tours'] : array();
					$departures_table = TB_Database::departures_table();
					$bookings_table   = TB_Database::bookings_table();
					$now              = gmdate( 'Y-m-d H:i:s' );
					$sample_created   = false;

					foreach ( $tours_data as $tour ) {
						$slug  = sanitize_title( (string) ( $tour['slug'] ?? '' ) );
						$title = sanitize_text_field( (string) ( $tour['title'] ?? '' ) );
						if ( '' === $slug || '' === $title ) {
							continue;
						}

						$existing_post = get_page_by_path( $slug, OBJECT, TB_Post_Types::POST_TYPE );
						if ( $existing_post instanceof WP_Post ) {
							$tour_id = (int) $existing_post->ID;
						} else {
							$inserted_id = wp_insert_post(
								array(
									'post_type'    => TB_Post_Types::POST_TYPE,
									'post_status'  => 'publish',
									'post_name'    => $slug,
									'post_title'   => $title,
									'post_excerpt' => sanitize_textarea_field( (string) ( $tour['excerpt'] ?? '' ) ),
									'post_content' => wp_kses_post( (string) ( $tour['description'] ?? '' ) ),
								),
								true
							);
							if ( is_wp_error( $inserted_id ) || $inserted_id <= 0 ) {
								continue;
							}
							$tour_id = (int) $inserted_id;
						}

						$dest_slug = sanitize_title( (string) ( $tour['destination'] ?? '' ) );
						if ( '' !== $dest_slug ) {
							wp_set_object_terms( $tour_id, array( $dest_slug ), TB_Post_Types::TAXONOMY_DEST, false );
						}

						update_post_meta( $tour_id, TB_Post_Types::META_DURATION, max( 1, absint( $tour['duration_days'] ?? 1 ) ) );
						update_post_meta( $tour_id, TB_Post_Types::META_MEETING, sanitize_text_field( (string) ( $tour['meeting_point'] ?? '' ) ) );

						$highlights = is_array( $tour['highlights'] ?? null ) ? $tour['highlights'] : array();
						$clean_hl   = array_map( static fn( $line ): string => sanitize_text_field( (string) $line ), $highlights );
						update_post_meta( $tour_id, TB_Post_Types::META_HIGHLIGHTS, implode( "\n", array_filter( $clean_hl ) ) );

						$existing_dep_count = (int) $wpdb->get_var(
							$wpdb->prepare( "SELECT COUNT(*) FROM {$departures_table} WHERE tour_id = %d", $tour_id )
						);

						if ( 0 === $existing_dep_count && is_array( $tour['departures'] ?? null ) ) {
							foreach ( $tour['departures'] as $dep ) {
								$offset_days  = (int) ( $dep['offset_days'] ?? 7 );
								$hour_utc     = max( 0, min( 23, (int) ( $dep['hour_utc'] ?? 9 ) ) );
								$price_cents  = max( 0, (int) ( $dep['price_cents'] ?? 10000 ) );
								$capacity     = max( 1, (int) ( $dep['capacity'] ?? 10 ) );
								$booked_seats = max( 0, min( $capacity, (int) ( $dep['booked_seats'] ?? 0 ) ) );
								$status       = sanitize_key( (string) ( $dep['status'] ?? 'active' ) );

								$target_day = gmdate( 'Y-m-d', time() + ( $offset_days * DAY_IN_SECONDS ) );
								$dep_date   = sprintf( '%s %02d:00:00', $target_day, $hour_utc );

								$created_dep = TB_Booking_Service::create_departure(
									$tour_id,
									array(
										'departure_date' => $dep_date,
										'price_cents'    => $price_cents,
										'capacity'       => $capacity,
										'booked_seats'   => $booked_seats,
										'status'         => $status,
									)
								);

								// Seed one representative confirmed booking record matching pre-booked fixture seats.
								if ( ! $sample_created && ! is_wp_error( $created_dep ) && $booked_seats > 0 ) {
									$sample_created = true;
									$wpdb->insert(
										$bookings_table,
										array(
											'booking_ref'      => 'TB-SEED-0001',
											'departure_id'     => (int) $created_dep['id'],
											'tour_id'          => $tour_id,
											'user_id'          => 0,
											'customer_name'    => 'Tariq Hasan',
											'customer_email'   => 'tariq.hasan@example.com',
											'customer_phone'   => '+880-1711-000142',
											'seats'            => $booked_seats,
											'unit_price_cents' => $price_cents,
											'total_cents'      => $price_cents * $booked_seats,
											'status'           => 'confirmed',
											'notes'            => 'Seeded sample booking.',
											'created_at'       => $now,
											'updated_at'       => $now,
										),
										array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
									);
								}
							}
						}
					}
				}
			}

			// Ensure a dedicated Browse Tours page exists with [tour_booking_list].
			$browse_page = get_page_by_path( 'browse-tours', OBJECT, 'page' );
			if ( ! ( $browse_page instanceof WP_Post ) ) {
				wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_name'    => 'browse-tours',
						'post_title'   => 'Browse Tours',
						'post_content' => '[tour_booking_list]',
					)
				);
			}

			flush_rewrite_rules( false );
			update_option( 'tb_seeded_v1', 1 );
		}

		// Idempotently ensure the Featured Sylhet Tours block page exists (Task 1).
		if ( ! get_option( 'tb_seeded_block_v1' ) ) {
			$featured_page = get_page_by_path( 'featured-sylhet-tours', OBJECT, 'page' );
			if ( ! ( $featured_page instanceof WP_Post ) ) {
				$had_kses = function_exists( 'kses_remove_filters' ) && has_filter( 'content_save_pre', 'wp_filter_post_kses' );
				if ( $had_kses ) {
					kses_remove_filters();
				}
				wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_name'    => 'featured-sylhet-tours',
						'post_title'   => 'Featured Sylhet Tours',
						'post_content' => '<!-- wp:tour-booking/tours-grid {"destination":"sylhet","layout":"list","postsToShow":6} /-->',
					)
				);
				if ( $had_kses && function_exists( 'kses_init_filters' ) ) {
					kses_init_filters();
				}
			}
			flush_rewrite_rules( false );
			update_option( 'tb_seeded_block_v1', 1 );
		}
	}
}

tb_run_fixture_seed();
