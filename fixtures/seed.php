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
	 * Seed destinations, tours, departures, sample bookings, and catalog page idempotently.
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
							foreach ( $tour['departures'] as $dep_index => $dep ) {
								$offset_days     = (int) ( $dep['offset_days'] ?? 7 );
								$hour_utc        = max( 0, min( 23, (int) ( $dep['hour_utc'] ?? 9 ) ) );
								$price_cents     = max( 0, (int) ( $dep['price_cents'] ?? 10000 ) );
								$capacity        = max( 1, (int) ( $dep['capacity'] ?? 10 ) );
								$booked_seats    = max( 0, min( $capacity, (int) ( $dep['booked_seats'] ?? 0 ) ) );
								$status          = sanitize_key( (string) ( $dep['status'] ?? 'active' ) );
								$supplier_dep_id = 'sup-' . $slug . '-' . (int) $dep_index;

								$target_day = gmdate( 'Y-m-d', time() + ( $offset_days * DAY_IN_SECONDS ) );
								$dep_date   = sprintf( '%s %02d:00:00', $target_day, $hour_utc );

								$created_dep = TB_Booking_Service::create_departure(
									$tour_id,
									array(
										'departure_date'        => $dep_date,
										'price_cents'           => $price_cents,
										'capacity'              => $capacity,
										'booked_seats'          => $booked_seats,
										'status'                => $status,
										'supplier_departure_id' => $supplier_dep_id,
										'supplier_version'      => 1,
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

		// Idempotently ensure WooCommerce pages, gateways, booking product, test customers, and customer orders (Task 2).
		if ( ! get_option( 'tb_seeded_wc_v2' ) && class_exists( 'WooCommerce' ) && class_exists( 'TB_WooCommerce' ) ) {
			if ( class_exists( 'WC_Install' ) ) {
				WC_Install::create_pages();
			}

			// Ensure HPOS custom_order_tables is enabled cleanly before seeding orders.
			if (
				function_exists( 'wc_get_container' )
				&& class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer' )
				&& class_exists( '\Automattic\WooCommerce\Internal\Features\FeaturesController' )
				&& class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
				&& ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
			) {
				try {
					$existing_orders = function_exists( 'wc_get_orders' )
						? wc_get_orders( array( 'limit' => 1, 'return' => 'ids' ) )
						: array();
					if ( empty( $existing_orders ) ) {
						$data_sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
						$data_sync->create_database_tables();
						$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
						$features->change_feature_enable( 'custom_order_tables', true );
					}
				} catch ( \Throwable $e ) {
					// Keep going if container cannot initialize feature flags in this context.
				}
			}

			update_option( 'woocommerce_currency', 'USD' );
			update_option( 'woocommerce_enable_guest_checkout', 'yes' );
			update_option( 'woocommerce_task_list_hidden', 'yes' );
			update_option( 'woocommerce_extended_task_list_hidden', 'yes' );
			update_option( 'woocommerce_coming_soon', 'no' );

			foreach ( array( 'woocommerce_bacs_settings', 'woocommerce_cod_settings' ) as $gw_opt ) {
				$gw_settings = get_option( $gw_opt, array() );
				if ( ! is_array( $gw_settings ) ) {
					$gw_settings = array();
				}
				$gw_settings['enabled'] = 'yes';
				update_option( $gw_opt, $gw_settings );
			}

			$product_id = TB_WooCommerce::ensure_booking_product();

			$seed_customer = static function ( string $username, string $email, string $password, string $first_name, string $last_name ): int {
				$user = get_user_by( 'login', $username );
				if ( ! $user ) {
					$user = get_user_by( 'email', $email );
				}
				if ( $user instanceof WP_User ) {
					wp_update_user(
						array(
							'ID'           => $user->ID,
							'first_name'   => $first_name,
							'last_name'    => $last_name,
							'display_name' => trim( $first_name . ' ' . $last_name ),
						)
					);
					wp_set_password( $password, $user->ID );
					$user->set_role( 'customer' );
					return (int) $user->ID;
				}
				$uid = wp_insert_user(
					array(
						'user_login'   => $username,
						'user_email'   => $email,
						'user_pass'    => $password,
						'first_name'   => $first_name,
						'last_name'    => $last_name,
						'display_name' => trim( $first_name . ' ' . $last_name ),
						'role'         => 'customer',
					)
				);
				return is_wp_error( $uid ) ? 0 : (int) $uid;
			};

			$alice_id = $seed_customer( 'alice', 'alice@example.com', 'password123', 'Alice', 'Morgan' );
			$bob_id   = $seed_customer( 'bob', 'bob@example.com', 'password123', 'Bob', 'Bennett' );

			$create_linked_wc_order = static function ( array $booking, int $customer_id, string $order_status ) use ( $product_id ): int {
				if ( ! function_exists( 'wc_create_order' ) || $product_id <= 0 ) {
					return 0;
				}
				$order = wc_create_order(
					array(
						'customer_id' => $customer_id,
						'status'      => 'pending',
					)
				);
				if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
					return 0;
				}

				$product = wc_get_product( $product_id );
				if ( $product ) {
					$total_float = ( (int) $booking['total_cents'] ) / 100;
					$item        = new WC_Order_Item_Product();
					$item->set_product( $product );
					$item->set_name( sprintf( '%s (%s)', $booking['tour_title'], $booking['booking_ref'] ) );
					$item->set_quantity( 1 );
					$item->set_subtotal( (string) $total_float );
					$item->set_total( (string) $total_float );
					$item->add_meta_data( '_tb_booking_id', (int) $booking['id'], true );
					$item->add_meta_data( '_tb_booking_ref', $booking['booking_ref'], true );
					$item->add_meta_data( '_tb_departure_id', (int) $booking['departure_id'], true );
					$item->add_meta_data( '_tb_seats', (int) $booking['seats'], true );
					$order->add_item( $item );
				}

				$name_parts = preg_split( '/\s+/', trim( (string) $booking['customer_name'] ), 2 );
				$order->set_billing_first_name( $name_parts[0] ?? 'Guest' );
				$order->set_billing_last_name( $name_parts[1] ?? '' );
				$order->set_billing_email( $booking['customer_email'] );
				$order->set_billing_phone( $booking['customer_phone'] ?? '' );
				$order->set_billing_country( 'BD' );
				$order->set_payment_method( 'cod' );
				$order->set_payment_method_title( 'Cash on delivery' );
				$order->update_meta_data( '_tb_booking_ids', array( (int) $booking['id'] ) );
				$order->update_meta_data( '_tb_bookings_confirmed', 'yes' );
				$order->calculate_totals();
				$order->set_status( $order_status );
				$order->save();

				return (int) $order->get_id();
			};

			$bookings_table   = TB_Database::bookings_table();
			$departures_table = TB_Database::departures_table();
			$now              = gmdate( 'Y-m-d H:i:s' );

			// 1) Alice upcoming >24h cancellable confirmed booking.
			if ( $alice_id > 0 && ! TB_Booking_Service::get_booking_by_ref( 'TB-SEED-ALICE-0001' ) ) {
				$sylhet_tour = get_page_by_path( 'sylhet-srimangal-lawachara-tea-estate-tour', OBJECT, TB_Post_Types::POST_TYPE );
				if ( $sylhet_tour instanceof WP_Post ) {
					$sylhet_deps = TB_Booking_Service::get_departures_for_tour( (int) $sylhet_tour->ID, false );
					$target_dep  = ! empty( $sylhet_deps ) ? end( $sylhet_deps ) : null;
					if ( is_array( $target_dep ) && (int) $target_dep['remaining_seats'] >= 2 ) {
						$alice_bk = TB_Booking_Service::create_booking(
							(int) $target_dep['id'],
							2,
							array(
								'customer_name'  => 'Alice Morgan',
								'customer_email' => 'alice@example.com',
								'customer_phone' => '+880-1711-000201',
								'notes'          => 'Seeded upcoming booking for Alice.',
							),
							array(
								'user_id'     => $alice_id,
								'status'      => 'confirmed',
								'booking_ref' => 'TB-SEED-ALICE-0001',
							)
						);
						if ( is_wp_error( $alice_bk ) && 'supplier_sync_failed' === $alice_bk->get_error_code() ) {
							$alice_bk = TB_Booking_Service::create_booking(
								(int) $target_dep['id'],
								2,
								array(
									'customer_name'  => 'Alice Morgan',
									'customer_email' => 'alice@example.com',
									'customer_phone' => '+880-1711-000201',
									'notes'          => 'Seeded upcoming booking for Alice.',
								),
								array(
									'user_id'            => $alice_id,
									'status'             => 'confirmed',
									'booking_ref'        => 'TB-SEED-ALICE-0001',
									'skip_supplier_sync' => true,
								)
							);
						}
						if ( ! is_wp_error( $alice_bk ) ) {
							$alice_bk = TB_Booking_Service::get_booking( (int) $alice_bk['id'] );
							$order_id = $create_linked_wc_order( $alice_bk, $alice_id, 'processing' );
							if ( $order_id > 0 ) {
								TB_Booking_Service::attach_wc_order( (int) $alice_bk['id'], $order_id );
							}
						}
					}
				}
			}

			// 2) Alice past completed booking.
			if ( $alice_id > 0 && ! TB_Booking_Service::get_booking_by_ref( 'TB-SEED-ALICE-PAST' ) ) {
				$past_dep = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT d.*, p.post_title AS tour_title
						 FROM {$departures_table} d
						 INNER JOIN {$wpdb->posts} p ON p.ID = d.tour_id
						 WHERE d.departure_date < %s
						 ORDER BY d.departure_date DESC
						 LIMIT 1",
						$now
					)
				);
				if ( $past_dep ) {
					$past_seats = 2;
					$unit_price = (int) $past_dep->price_cents;
					$wpdb->insert(
						$bookings_table,
						array(
							'booking_ref'      => 'TB-SEED-ALICE-PAST',
							'departure_id'     => (int) $past_dep->id,
							'tour_id'          => (int) $past_dep->tour_id,
							'user_id'          => $alice_id,
							'customer_name'    => 'Alice Morgan',
							'customer_email'   => 'alice@example.com',
							'customer_phone'   => '+880-1711-000201',
							'seats'            => $past_seats,
							'unit_price_cents' => $unit_price,
							'total_cents'      => $unit_price * $past_seats,
							'status'           => 'confirmed',
							'notes'            => 'Seeded past completed booking for Alice.',
							'wc_order_id'      => 0,
							'created_at'       => $past_dep->departure_date,
							'updated_at'       => $past_dep->departure_date,
						),
						array( '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
					);
					$past_bk_id = (int) $wpdb->insert_id;
					if ( $past_bk_id > 0 ) {
						$past_bk  = TB_Booking_Service::get_booking( $past_bk_id );
						$order_id = $create_linked_wc_order( $past_bk, $alice_id, 'completed' );
						if ( $order_id > 0 ) {
							TB_Booking_Service::attach_wc_order( $past_bk_id, $order_id );
						}
					}
				}
			}

			// 3) Bob upcoming confirmed booking.
			if ( $bob_id > 0 && ! TB_Booking_Service::get_booking_by_ref( 'TB-SEED-BOB-0001' ) ) {
				$dhaka_tour = get_page_by_path( 'dhaka-sonargaon-panam-nagar-jamdani-trail', OBJECT, TB_Post_Types::POST_TYPE );
				if ( $dhaka_tour instanceof WP_Post ) {
					$dhaka_deps = TB_Booking_Service::get_departures_for_tour( (int) $dhaka_tour->ID, false );
					$target_dep = ! empty( $dhaka_deps ) ? end( $dhaka_deps ) : null;
					if ( is_array( $target_dep ) && (int) $target_dep['remaining_seats'] >= 1 ) {
						$bob_bk = TB_Booking_Service::create_booking(
							(int) $target_dep['id'],
							1,
							array(
								'customer_name'  => 'Bob Bennett',
								'customer_email' => 'bob@example.com',
								'customer_phone' => '+880-1711-000301',
								'notes'          => 'Seeded upcoming booking for Bob.',
							),
							array(
								'user_id'     => $bob_id,
								'status'      => 'confirmed',
								'booking_ref' => 'TB-SEED-BOB-0001',
							)
						);
						if ( is_wp_error( $bob_bk ) && 'supplier_sync_failed' === $bob_bk->get_error_code() ) {
							$bob_bk = TB_Booking_Service::create_booking(
								(int) $target_dep['id'],
								1,
								array(
									'customer_name'  => 'Bob Bennett',
									'customer_email' => 'bob@example.com',
									'customer_phone' => '+880-1711-000301',
									'notes'          => 'Seeded upcoming booking for Bob.',
								),
								array(
									'user_id'            => $bob_id,
									'status'             => 'confirmed',
									'booking_ref'        => 'TB-SEED-BOB-0001',
									'skip_supplier_sync' => true,
								)
							);
						}
						if ( ! is_wp_error( $bob_bk ) ) {
							$bob_bk   = TB_Booking_Service::get_booking( (int) $bob_bk['id'] );
							$order_id = $create_linked_wc_order( $bob_bk, $bob_id, 'processing' );
							if ( $order_id > 0 ) {
								TB_Booking_Service::attach_wc_order( (int) $bob_bk['id'], $order_id );
							}
						}
					}
				}
			}

			TB_WooCommerce::add_my_account_endpoint();
			flush_rewrite_rules( false );
			update_option( 'tb_seeded_wc_v2', 1 );
		}

		// Idempotent supplier mapping upgrade pass for pre-Task-3 databases (Task 3).
		if ( ! get_option( 'tb_seeded_supplier_v1' ) ) {
			$data_file = __DIR__ . '/tours-data.json';
			if ( file_exists( $data_file ) ) {
				$raw  = file_get_contents( $data_file );
				$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
				if ( is_array( $data ) && is_array( $data['tours'] ?? null ) ) {
					$departures_table = TB_Database::departures_table();
					$now              = gmdate( 'Y-m-d H:i:s' );
					foreach ( $data['tours'] as $tour ) {
						$slug = sanitize_title( (string) ( $tour['slug'] ?? '' ) );
						if ( '' === $slug ) {
							continue;
						}
						$post = get_page_by_path( $slug, OBJECT, TB_Post_Types::POST_TYPE );
						if ( ! ( $post instanceof WP_Post ) ) {
							continue;
						}
						$rows = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT id, supplier_departure_id, supplier_version FROM {$departures_table} WHERE tour_id = %d ORDER BY id ASC",
								(int) $post->ID
							)
						);
						if ( ! is_array( $rows ) ) {
							continue;
						}
						$fixture_deps = is_array( $tour['departures'] ?? null ) ? $tour['departures'] : array();
						foreach ( $rows as $idx => $row ) {
							if ( ! isset( $fixture_deps[ $idx ] ) ) {
								continue;
							}
							if ( '' === trim( (string) $row->supplier_departure_id ) ) {
								$sup_id = 'sup-' . $slug . '-' . (int) $idx;
								$wpdb->update(
									$departures_table,
									array(
										'supplier_departure_id' => $sup_id,
										'supplier_version'      => max( 1, (int) $row->supplier_version ),
										'last_synced_at'        => $now,
									),
									array( 'id' => (int) $row->id ),
									array( '%s', '%d', '%s' ),
									array( '%d' )
								);
							}
						}
					}
				}
			}
			update_option( 'tb_seeded_supplier_v1', 1 );
		}
	}
}

tb_run_fixture_seed();
